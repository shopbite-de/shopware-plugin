<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Holds back the events of the state machine until the transaction is committed: Shopware
 * dispatches them inside transition(), and whatever listens (a mail, a flow, a webhook) must
 * neither run while other requests wait for the book nor hear of a change that is rolled back.
 * Only the state machine of the reservation book gets this dispatcher (services.xml).
 */
final class DeferredEvents implements EventDispatcherInterface
{
    /** @var list<array{object, ?string}> */
    private array $events = [];

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
    }

    #[\Override]
    public function dispatch(object $event, ?string $eventName = null): object
    {
        $this->events[] = [$event, $eventName];

        return $event;
    }

    public function release(): void
    {
        $events = $this->events;
        $this->events = [];
        foreach ($events as [$event, $eventName]) {
            $this->dispatcher->dispatch($event, $eventName);
        }
    }

    public function drop(): void
    {
        $this->events = [];
    }
}
