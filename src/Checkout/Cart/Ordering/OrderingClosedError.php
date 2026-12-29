<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use Shopware\Core\Checkout\Cart\Error\Error;

/**
 * Blocks the order while the restaurant takes no orders, or none for the wished moment. The key is
 * one of OrderingWindow::PAUSED, ::HOLIDAY, ::CLOSED, ::WISH_* and serves as id and message key.
 * It holds nothing the client sent.
 */
final class OrderingClosedError extends Error
{
    public function __construct(private readonly string $key)
    {
        parent::__construct(match ($key) {
            OrderingWindow::PAUSED => 'Ordering is paused.',
            OrderingWindow::HOLIDAY => 'The restaurant is closed today.',
            OrderingWindow::WISH_UNREADABLE => 'The wished time cannot be read.',
            OrderingWindow::WISH_PAST => 'The wished time is in the past.',
            OrderingWindow::WISH_TOO_SOON => 'The order cannot be ready at the wished time.',
            OrderingWindow::WISH_TOO_FAR => 'The restaurant takes no orders for the wished day yet.',
            OrderingWindow::WISH_HOLIDAY => 'The restaurant is closed on the wished day.',
            OrderingWindow::WISH_CLOSED => 'The restaurant is closed at the wished time.',
            default => 'The restaurant takes no more orders today.',
        });
    }

    #[\Override]
    public function getId(): string
    {
        return $this->key;
    }

    #[\Override]
    public function getMessageKey(): string
    {
        return $this->key;
    }

    #[\Override]
    public function getLevel(): int
    {
        return self::LEVEL_ERROR;
    }

    #[\Override]
    public function blockOrder(): bool
    {
        return true;
    }

    /**
     * Checked again on every calculation, never stored with the cart.
     */
    #[\Override]
    public function isPersistent(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getParameters(): array
    {
        return [];
    }
}
