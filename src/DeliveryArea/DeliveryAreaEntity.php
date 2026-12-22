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

    /** @var list<array{postalCode: string, locality?: string|null}> */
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
     * @return list<array{postalCode: string, locality?: string|null}>
     */
    public function getPostalCodes(): array
    {
        return $this->postalCodes;
    }

    /**
     * Never negative: FloatField cannot refuse one in every supported Shopware version (not in 6.7.5).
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
