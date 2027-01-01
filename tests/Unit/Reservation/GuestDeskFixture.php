<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Reservation\BookWork;
use ShopBite\Reservation\DeferredEvents;
use ShopBite\Reservation\Guest\GuestCode;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\Push\GuestDevices;
use ShopBite\Reservation\Push\GuestMessages;
use ShopBite\Reservation\Push\PushKeys;
use ShopBite\Reservation\Push\PushStore;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

trait GuestDeskFixture
{
    /**
     * The desk with everything behind it but the database. Without anything it is that of a shop
     * that has never switched the feature on.
     */
    private function guestDesk(?Connection $connection = null, ?BusinessHourCollection $hours = null, ?RateLimiter $limiter = null, ?StateMachineRegistry $stateMachine = null, ClockInterface $clock = new NativeClock()): GuestDesk
    {
        $connection ??= new FakeConnection(static fn (): null => null);
        $store = new ReservationStore($connection);
        $found = function (BusinessHourCollection|HolidayCollection $collection): EntityRepository {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('search')->willReturn(new EntitySearchResult($collection->first()?->getApiAlias() ?? 'entity', 0, $collection, null, new Criteria(), Context::createDefaultContext()));

            return $repository;
        };

        return new GuestDesk(
            $store,
            new RestaurantCalendar($connection, $found($hours ?? new BusinessHourCollection()), $found(new HolidayCollection())),
            new BookWork($store, $stateMachine ?? $this->createStub(StateMachineRegistry::class), new DeferredEvents(new EventDispatcher())),
            new GuestCode('secret'),
            new GuestLimits($limiter ?? $this->createStub(RateLimiter::class)),
            $clock,
        );
    }

    /**
     * What the guests subscribe with, next to a desk on the same database.
     */
    private function guestDevices(?GuestDesk $desk = null, ?Connection $connection = null, ?RateLimiter $limiter = null, ClockInterface $clock = new NativeClock()): GuestDevices
    {
        $connection ??= new FakeConnection(static fn (): null => null);
        $store = new PushStore($connection);

        return new GuestDevices(
            new ReservationStore($connection),
            new RestaurantCalendar($connection, $this->createStub(EntityRepository::class), $this->createStub(EntityRepository::class)),
            $desk ?? $this->guestDesk($connection),
            new GuestLimits($limiter ?? $this->createStub(RateLimiter::class)),
            $store,
            new PushKeys('secret'),
            new GuestMessages($store, $this->createStub(MessageBusInterface::class), new NullLogger()),
            $clock,
        );
    }
}
