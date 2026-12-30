<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Login;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Login\EndedLoginContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Walks the table in the class. The same against a real database with parallel requests:
 * tests/EndToEnd/ended-login.mjs.
 */
#[CoversClass(EndedLoginContextPersister::class)]
final class EndedLoginContextPersisterTest extends TestCase
{
    private const string TOKEN = 'token-of-the-browser';
    private const string CHANNEL = '0193a0000000700080000000000000aa';
    private const string CUSTOMER = '0193a0000000700080000000000000c1';
    private const string OTHER = '0193a0000000700080000000000000c2';
    private const array CHANGE = ['shippingMethodId' => 'pickup', 'shippingAddressId' => 'address', 'billingAddressId' => 'address'];
    private const array CHANGE_WITHOUT_LOGIN = ['shippingMethodId' => 'pickup'];

    /** @var list<array<mixed>> what reached Shopware's persister */
    private array $saved = [];

    /** @var list<string> */
    private array $statements = [];

    /**
     * @param array{customer_id: string|null, payload: string}|false $row
     * @param list<array<mixed>> $saved
     */
    #[DataProvider('rows')]
    public function testChangeOfALoginSavesTheCustomerOnlyWhileTheRowHasHim(array|false $row, array $saved): void
    {
        $this->persister($row)->save(self::TOKEN, self::CHANGE, self::CHANNEL, self::CUSTOMER);

        self::assertSame($saved, $this->saved);
        self::assertSame([
            'BEGIN',
            'lock token',
            ...($row === false ? ['lock customer_id'] : []),
            ...($saved === [] ? [] : ['save']),
            'COMMIT',
        ], $this->statements);
    }

    /**
     * @param array<string, mixed> $login
     * @param list<array<mixed>> $saved
     */
    #[DataProvider('otherTokens')]
    public function testTokenWithoutARowKeepsTheLoginOnlyWhenTheCustomersOwnRowIsExpired(array $login, array $saved): void
    {
        $this->persister(false, login: $login)->save(self::TOKEN, self::CHANGE, self::CHANNEL, self::CUSTOMER);

        self::assertSame($saved, $this->saved);
        self::assertSame(['BEGIN', 'lock token', 'lock customer_id', 'save', 'COMMIT'], $this->statements);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array<mixed>>}>
     */
    public static function otherTokens(): iterable
    {
        yield 'expired: the request came with that token' => [['token' => 'expired-token', 'expired' => true], [[self::TOKEN, self::CHANGE, self::CHANNEL, self::CUSTOMER]]];
        yield 'not expired: logged out, or logged in again' => [['token' => 'new-token', 'expired' => false], [[self::TOKEN, self::CHANGE_WITHOUT_LOGIN, self::CHANNEL, null]]];
    }

    /**
     * @return iterable<string, array{array{customer_id: string|null, payload: string}|false, list<array<mixed>>}>
     */
    public static function rows(): iterable
    {
        $asBefore = [[self::TOKEN, self::CHANGE, self::CHANNEL, self::CUSTOMER]];
        $withoutLogin = [[self::TOKEN, self::CHANGE_WITHOUT_LOGIN, self::CHANNEL, null]];

        yield 'the same customer' => [['customer_id' => self::bytes(self::CUSTOMER), 'payload' => '{}'], $asBefore];
        yield 'the same customer, only in the payload' => [['customer_id' => null, 'payload' => '{"customerId":"' . self::CUSTOMER . '"}'], $asBefore];
        yield 'no row: logged out or deleted' => [false, $withoutLogin];
        yield 'no customer: password changed or reset' => [['customer_id' => null, 'payload' => '{"customerId":null,"billingAddressId":null,"shippingAddressId":null}'], $withoutLogin];
        yield 'no customer: empty payload' => [['customer_id' => null, 'payload' => '[]'], $withoutLogin];
        yield 'another customer' => [['customer_id' => self::bytes(self::OTHER), 'payload' => '{}'], []];
    }

    public function testVisitorsAndNewLoginsAreSavedWithoutALook(): void
    {
        $persister = $this->persister(false);

        $persister->save(self::TOKEN, self::CHANGE_WITHOUT_LOGIN, self::CHANNEL);
        $persister->save(self::TOKEN, ['customerId' => self::CUSTOMER], self::CHANNEL, self::CUSTOMER);

        self::assertSame([
            [self::TOKEN, self::CHANGE_WITHOUT_LOGIN, self::CHANNEL, null],
            [self::TOKEN, ['customerId' => self::CUSTOMER], self::CHANNEL, self::CUSTOMER],
        ], $this->saved);
        self::assertSame(['save', 'save'], $this->statements);
    }

    public function testADeadlockIsTriedAgain(): void
    {
        $this->persister(false, self::deadlock())->save(self::TOKEN, self::CHANGE, self::CHANNEL, self::CUSTOMER);

        self::assertSame([[self::TOKEN, self::CHANGE_WITHOUT_LOGIN, self::CHANNEL, null]], $this->saved);
    }

    /** Before Shopware 6.7.14.0 a changed password can meet a deadlock with a save; without another try the login stayed. */
    public function testRevokingTheLoginsIsTriedAgainAfterADeadlock(): void
    {
        $calls = [];
        $inner = self::createStub(SalesChannelContextPersister::class);
        $inner->method('revokeAllCustomerTokens')->willReturnCallback(static function (string ...$tokens) use (&$calls): void {
            $calls[] = $tokens;
            if (\count($calls) < 3) {
                throw self::deadlock();
            }
        });

        new EndedLoginContextPersister($inner, self::createStub(Connection::class))->revokeAllCustomerTokens(self::CUSTOMER, 'kept');

        self::assertSame(array_fill(0, 3, [self::CUSTOMER, 'kept']), $calls);
    }

    /** The request then fails: it must not say that the password is changed while the old login lives on. */
    public function testRevokingTheLoginsFailsWhenEveryTryMeetsADeadlock(): void
    {
        $inner = self::createStub(SalesChannelContextPersister::class);
        $inner->method('revokeAllCustomerTokens')->willThrowException(self::deadlock());

        $this->expectException(DeadlockException::class);

        new EndedLoginContextPersister($inner, self::createStub(Connection::class))->revokeAllCustomerTokens(self::CUSTOMER);
    }

    public function testEverythingElseIsPassedOn(): void
    {
        $context = self::createStub(SalesChannelContext::class);
        $inner = $this->createMock(SalesChannelContextPersister::class);
        $inner->expects($this->once())->method('delete')->with(self::TOKEN, self::CHANNEL, self::CUSTOMER);
        $inner->expects($this->once())->method('replace')->with(self::TOKEN, $context)->willReturn('new');
        $inner->expects($this->once())->method('load')->with(self::TOKEN, self::CHANNEL, self::CUSTOMER)->willReturn(['token' => self::TOKEN]);
        $inner->expects($this->once())->method('revokeAllCustomerTokens')->with(self::CUSTOMER, 'kept', 'kept too');
        $persister = new EndedLoginContextPersister($inner, self::createStub(Connection::class));

        $persister->delete(self::TOKEN, self::CHANNEL, self::CUSTOMER);
        self::assertSame('new', $persister->replace(self::TOKEN, $context));
        self::assertSame(['token' => self::TOKEN], $persister->load(self::TOKEN, self::CHANNEL, self::CUSTOMER));
        $persister->revokeAllCustomerTokens(self::CUSTOMER, 'kept', 'kept too');
    }

    /** A public method that is not passed on would run on this object, which lacks what Shopware's constructor sets. */
    public function testNoPublicMethodOfShopwareIsMissing(): void
    {
        foreach (new \ReflectionClass(SalesChannelContextPersister::class)->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            self::assertSame(
                EndedLoginContextPersister::class,
                new \ReflectionMethod(EndedLoginContextPersister::class, $method->getName())->getDeclaringClass()->getName(),
                $method->getName() . '() is not passed on',
            );
        }
    }

    /**
     * @param array{customer_id: string|null, payload: string}|false $row the row of the token
     * @param array<string, mixed>|null $login the customer's row with another token, as Shopware loads it
     */
    private function persister(array|false $row, ?\Throwable $firstError = null, ?array $login = null): EndedLoginContextPersister
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(function (\Closure $work) use ($connection): mixed {
            $this->statements[] = 'BEGIN';
            $result = $work($connection);
            $this->statements[] = 'COMMIT';

            return $result;
        });
        $connection->method('fetchAssociative')->willReturnCallback(function (string $sql, array $parameters) use ($row, $login, &$firstError): array|false {
            self::assertStringEndsWith(' = :value FOR UPDATE', $sql);
            $byToken = str_contains($sql, 'AND token = ');
            self::assertSame(['salesChannelId' => self::bytes(self::CHANNEL), 'value' => $byToken ? self::TOKEN : self::bytes(self::CUSTOMER)], $parameters);
            $this->statements[] = $byToken ? 'lock token' : 'lock customer_id';
            if ($firstError !== null) {
                [$error, $firstError] = [$firstError, null];

                throw $error;
            }

            if ($byToken) {
                return $row;
            }

            return $login === null ? false : ['customer_id' => self::bytes(self::CUSTOMER), 'payload' => '{}'];
        });

        $inner = self::createStub(SalesChannelContextPersister::class);
        $inner->method('load')->willReturn($login ?? []);
        $inner->method('save')->willReturnCallback(function (string $token, array $parameters, string $channel, ?string $customer = null): void {
            $this->statements[] = 'save';
            $this->saved[] = [$token, $parameters, $channel, $customer];
        });

        return new EndedLoginContextPersister($inner, $connection);
    }

    private static function deadlock(): DeadlockException
    {
        return new DeadlockException(new class ('deadlock') extends \Exception implements DriverException {
            #[\Override]
            public function getSQLState(): string
            {
                return '40001';
            }
        }, null);
    }

    private static function bytes(string $id): string
    {
        return (string) hex2bin($id);
    }
}
