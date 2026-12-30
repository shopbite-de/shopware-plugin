<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * ReservationStore::locked() with changes of the state: Shopware's state machine writes them inside,
 * and its events come after the commit.
 */
final readonly class BookWork
{
    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private ReservationStore $store, private StateMachineRegistry $stateMachine, private DeferredEvents $events)
    {
    }

    /**
     * @template T
     *
     * @param callable(ReservationSettings): T $work
     *
     * @return T
     */
    public function run(string $salesChannelId, callable $work, Context $context): mixed
    {
        try {
            $answer = $this->store->locked($salesChannelId, $work);
        } catch (\Throwable $exception) {
            $this->events->drop();

            throw $exception;
        }
        // In the scope in which Shopware dispatches them: whoever listens may write with it.
        $context->scope(Context::SYSTEM_SCOPE, function (): void {
            $this->events->release();
        });

        return $answer;
    }

    /**
     * Only inside run().
     */
    public function transition(string $id, string $action, Context $context): void
    {
        $this->stateMachine->transition(new Transition(ReservationDefinition::ENTITY_NAME, $id, $action, 'stateId'), $context);
    }
}
