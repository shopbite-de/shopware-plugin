<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\BookWork;
use ShopBite\Reservation\DeferredEvents;
use ShopBite\Reservation\Expiry\RequestExpiry;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationStore;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(RequestExpiry::class)]
#[UsesNamespace('ShopBite\Reservation')]
class RequestExpiryTest extends TestCase
{
    private const string A = '0190000000007000800000000000b001';
    private const string B = '0190000000007000800000000000b002';

    public function testOnlyTheStateIsWrittenAndABusyRestaurantKeepsNoOther(): void
    {
        $connection = new FakeConnection(static function (string $sql, array $parameters): ?array {
            if (str_contains($sql, 'FOR UPDATE') && $parameters['channel'] === hex2bin(self::A)) {
                throw new LockWaitTimeoutException(new class ('', null, 1205) extends AbstractException {}, null);
            }

            return match (true) {
                str_contains($sql, 'hold_until <= :now') => ['one', 'two'],
                str_contains($sql, 'FROM shopbite_reservation_settings') && !str_contains($sql, 'FOR UPDATE') => [self::A, self::B],
                default => null,
            };
        });
        $done = [];
        $stateMachine = $this->createStub(StateMachineRegistry::class);
        $stateMachine->method('transition')->willReturnCallback(static function (Transition $transition) use (&$done): StateMachineStateCollection {
            $done[] = $transition->getTransitionName() . ' ' . $transition->getEntityId();

            return new StateMachineStateCollection();
        });
        $store = new ReservationStore($connection);

        try {
            new RequestExpiry($store, new BookWork($store, $stateMachine, new DeferredEvents(new EventDispatcher())), new MockClock())->run();
            self::fail('The task has to fail, so that Shopware shows it.');
        } catch (ReservationRefused $refused) {
            self::assertSame(ReservationRefused::BUSY, $refused->errorCode);
        }
        self::assertSame(['expire one', 'expire two'], $done);
        // No revision: the staff's answer that is on its way still counts.
        self::assertNull($connection->position('UPDATE shopbite'));
    }
}
