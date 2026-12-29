<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\DeferredEvents;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(DeferredEvents::class)]
class DeferredEventsTest extends TestCase
{
    /** @var list<string> */
    private array $heard = [];

    private DeferredEvents $events;

    protected function setUp(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('first', function (): void {
            $this->heard[] = 'first';
        });
        $dispatcher->addListener(\stdClass::class, function (): void {
            $this->heard[] = 'by class';
        });
        $this->events = new DeferredEvents($dispatcher);
    }

    public function testEventsWaitForTheCommitAndComeOnceInOrder(): void
    {
        $this->events->dispatch(new \stdClass(), 'first');
        $this->events->dispatch(new \stdClass());
        self::assertSame([], $this->heard);

        $this->events->release();
        $this->events->release();
        self::assertSame(['first', 'by class'], $this->heard);
    }

    public function testNobodyHearsOfARolledBackChange(): void
    {
        $this->events->dispatch(new \stdClass(), 'first');
        $this->events->drop();
        $this->events->release();

        self::assertSame([], $this->heard);
    }
}
