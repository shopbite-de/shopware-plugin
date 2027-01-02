<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ShopBite\Reservation\Guest\GuestCode;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\Guest\SalesChannel\CustomerReservationRoute;
use ShopBite\Reservation\Guest\SalesChannel\GuestReservationRoute;
use ShopBite\Reservation\Push\GuestDevices;
use ShopBite\Reservation\Push\PushKeys;
use ShopBite\Reservation\Push\PushRoundsHandler;
use ShopBite\Reservation\Push\PushRoundsTask;
use ShopBite\Reservation\Step;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The table in GuestDevices, through both doors: with the code, and in the account of the customer.
 */
#[CoversClass(GuestDevices::class)]
#[CoversClass(GuestReservationRoute::class)]
#[CoversClass(CustomerReservationRoute::class)]
#[UsesNamespace('ShopBite')]
class GuestDevicesTest extends TestCase
{
    private const string STRANGER = '0190000000007000800000000000f002';

    private TableForOne $table;
    private string $key;

    protected function setUp(): void
    {
        $this->table = new TableForOne($this->createStub(...), isSubscribed: false);
        $this->key = new PushKeys('secret')->of(TableForOne::CHANNEL)->public;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnAndOff(bool $isCustomer): void
    {
        $reference = new PushKeys('secret')->reference(TableForOne::ID);
        foreach ([['push', false], ['subscribe', true], ['subscribe', true], ['push', true], ['unsubscribe', false], ['push', false], ['unsubscribe', false]] as [$route, $isSubscribed]) {
            $response = $this->call($route, $isCustomer);
            $answer = self::json($response);

            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
            self::assertSame(['subscribed', 'reference', 'reservation'], array_keys($answer));
            self::assertSame([$isSubscribed, $reference, 'requested'], [$answer['subscribed'], $answer['reference'], $answer['reservation']['state']], $route);
            // The same as from the routes that show it.
            self::assertSame($isCustomer, isset($answer['reservation']['id']));
        }
    }

    /**
     * @return iterable<string, array{\Closure(TableForOne): void, string, bool}> what has happened, the answer to subscribe, whether the other two answer
     */
    public static function refusals(): iterable
    {
        yield 'the reservations are off' => [static fn (TableForOne $table) => $table->set(['reservations' => 'off']), 'SHOPBITE__RESERVATIONS_OFF', false];
        yield 'the messages are off' => [static fn (TableForOne $table) => $table->set(['push' => false]), 'SHOPBITE__RESERVATION_PUSH_OFF', false];
        yield 'cancelled' => [static fn (TableForOne $table) => $table->cancelAsGuest(), 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE', true];
        yield 'declined' => [static fn (TableForOne $table) => $table->staff(Step::Decline), 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE', true];
        yield 'begun' => [static function (TableForOne $table): void {
            $table->staff(Step::Confirm);
            $table->clock->modify('2027-01-09 19:00');
        }, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE', true];
    }

    /**
     * @param \Closure(TableForOne): void $event
     */
    #[DataProvider('refusals')]
    public function testRefused(\Closure $event, string $code, bool $isAnswered): void
    {
        $event($this->table);
        foreach ([false, true] as $isCustomer) {
            self::assertSame($code, self::code($this->call('subscribe', $isCustomer)));
            foreach (['push', 'unsubscribe'] as $route) {
                self::assertSame($isAnswered ? null : $code, self::code($this->call($route, $isCustomer)));
            }
        }
        self::assertSame(0, $this->table->count('subscription'));
        self::assertArrayNotHasKey('shopbite_reservation_push', $this->table->limits);
    }

    public function testBackToTheBookWhoeverHasAskedStillGetsMessages(): void
    {
        $this->table->set(['reservations' => 'book']);

        self::assertTrue(self::json($this->call('subscribe'))['subscribed']);
        self::assertSame(['publicKey' => $this->key], $this->table->devices->form(TableForOne::CHANNEL));
    }

    public function testNobodyElseGetsNearIt(): void
    {
        foreach (['push', 'subscribe', 'unsubscribe'] as $route) {
            foreach ([
                $this->call($route, false, ['code' => str_repeat('A', 43)]),
                $this->call($route, false, ['code' => TableForOne::ID]),
                $this->call($route, false, ['code' => new PushKeys('secret')->reference(TableForOne::ID)]),
                $this->call($route, true, customer: self::STRANGER),
                $this->call($route, true, id: self::STRANGER),
                $this->call($route, true, id: 'x'),
            ] as $response) {
                self::assertSame([404, 'SHOPBITE__RESERVATION_NOT_FOUND'], [$response->getStatusCode(), self::code($response)]);
            }
        }
        self::assertSame(0, $this->table->count('subscription'));
    }

    public function testAnOldKeyIsAnsweredWithThePresentOne(): void
    {
        $response = $this->call('subscribe', false, ['publicKey' => 'old']);

        self::assertSame([409, 'SHOPBITE__RESERVATION_PUSH_KEY_CHANGED'], [$response->getStatusCode(), self::code($response)]);
        self::assertSame(['publicKey' => $this->key], self::json($response)['errors'][0]['meta']);
    }

    public function testTheFormIsThereOnlyWhileMessagesAreOn(): void
    {
        self::assertSame(['publicKey' => $this->key], $this->table->devices->form(TableForOne::CHANNEL));
        foreach ([['push' => false], ['push' => true, 'reservations' => 'off']] as $settings) {
            $this->table->set($settings);
            self::assertNull($this->table->devices->form(TableForOne::CHANNEL));
        }
    }

    /**
     * Shopware registers every task as active and leaves an inactive one alone.
     */
    public function testTheTaskRunsOnlyWhileARestaurantSendsMessages(): void
    {
        $task = fn (): mixed => $this->table->connection->fetchOne("SELECT status FROM scheduled_task WHERE name = 'shopbite.reservation.push_messages'");
        $this->table->set(['push' => false]);
        self::assertFalse($task(), 'Nothing is added while it is off.');

        // After an installation or an update.
        $this->table->connection->insert('scheduled_task', ['name' => 'shopbite.reservation.push_messages', 'status' => 'scheduled']);
        new PushRoundsHandler($this->createStub(EntityRepository::class), new NullLogger(), $this->table->rounds)(new PushRoundsTask());
        self::assertSame('inactive', $task());
        $this->table->set(['daysAhead' => 30]);
        self::assertSame('inactive', $task());

        $this->table->set(['push' => true]);
        self::assertSame('scheduled', $task());
        // After each run. Its next one stays where Shopware has put it, else it would run without a pause.
        $this->table->connection->executeStatement("UPDATE scheduled_task SET next_execution_time = '2027-01-05 11:05:00.000'");
        $this->table->clock->sleep(60);
        $this->table->rounds->rest();
        self::assertSame('scheduled', $task());
        self::assertSame('2027-01-05 11:05:00.000', $this->table->connection->fetchOne('SELECT next_execution_time FROM scheduled_task'));
        $this->table->set(['reservations' => 'off']);
        self::assertSame('inactive', $task());
        $this->table->set(['reservations' => 'book']);
        self::assertSame('scheduled', $task());

        // Another restaurant still sends.
        $this->table->connection->insert('shopbite_reservation_settings', ['sales_channel_id' => 'B', 'mode' => 'book', 'guest_push' => 1]);
        $this->table->set(['push' => false]);
        self::assertSame('scheduled', $task());

        // The row is missing.
        $this->table->connection->executeStatement('DELETE FROM scheduled_task');
        $this->table->set(['push' => true]);
        self::assertSame('scheduled', $task());
    }

    public function testSwitchingItOffDeletesEveryDevice(): void
    {
        foreach ([['push' => false], ['reservations' => 'off']] as $settings) {
            $this->table->set(['push' => true, 'reservations' => 'online']);
            $this->call('subscribe');
            self::assertSame(1, $this->table->count('subscription'));
            $this->table->set(['daysAhead' => 30]);
            self::assertSame(1, $this->table->count('subscription'));
            $this->table->set($settings);
            self::assertSame(0, $this->table->count('subscription'));
        }
    }

    public function testASubscriptionGoesWithItsReservation(): void
    {
        $this->call('subscribe');
        $this->table->staff(Step::Confirm);
        $this->table->connection->executeStatement('DELETE FROM shopbite_reservation');

        self::assertSame([0, 0], [$this->table->count('subscription'), $this->table->count('message')]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $route, bool $isCustomer = false, array $body = [], string $customer = TableForOne::CUSTOMER, string $id = TableForOne::ID): JsonResponse
    {
        $method = $route === 'push' ? 'pushStatus' : $route;
        $fields = $this->table->phone->body($this->key);
        $fields = [...($route === 'subscribe' ? $fields : ['endpoint' => $fields['endpoint']]), ...$body];
        $limiter = $this->createStub(RateLimiter::class);
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(TableForOne::CHANNEL);
        if ($isCustomer) {
            $entity = new CustomerEntity();
            $entity->setId($customer);

            return new CustomerReservationRoute($this->table->desk, new GuestLimits($limiter), $this->table->devices)->{$method}($id, new Request(request: $fields), $context, $entity);
        }

        return new GuestReservationRoute($this->table->desk, new GuestLimits($limiter), $this->table->devices)->{$method}(new Request(request: ['code' => new GuestCode('secret')->of(TableForOne::ID), ...$fields]), $context);
    }

    private static function code(JsonResponse $response): ?string
    {
        return self::json($response)['errors'][0]['code'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 16, \JSON_THROW_ON_ERROR);
    }
}
