<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;

/**
 * An area a sales channel delivers to. Both amounts are gross, in the system's default currency.
 *
 * @psalm-api Properties are hydrated by the DAL
 */
final class DeliveryAreaEntity extends Entity
{
    use EntityIdTrait;

    protected string $name;

    protected bool $active;

    protected int $position;

    /** @var array<array-key, mixed> as stored */
    protected array $postalCodes;

    protected float $minimumOrderValue;

    protected float $deliveryFee;

    protected string $salesChannelId;

    protected ?SalesChannelEntity $salesChannel = null;

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Only the entries an address can match, whatever is stored.
     *
     * @return list<array{postalCode: string, locality?: string|null}>
     */
    public function getPostalCodes(): array
    {
        return array_values(array_filter($this->postalCodes, DeliveryAreaMatcher::isUsableEntry(...)));
    }

    /**
     * Never negative, also for rows written past DeliveryAreaWriteValidator (SQL).
     */
    public function getMinimumOrderValue(): float
    {
        return max(0.0, $this->minimumOrderValue);
    }

    /**
     * @see getMinimumOrderValue()
     */
    public function getDeliveryFee(): float
    {
        return max(0.0, $this->deliveryFee);
    }
}
