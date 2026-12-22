<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\DeliveryArea;

use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\DeliveryArea\DeliveryDestination;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Blocks a delivery outside every delivery area (OUTSIDE) or below the area's minimum order
 * value (BELOW_MINIMUM). The key serves as id and message key, the parameters carry the values
 * for the storefront's own text; the message is German for German languages, else English.
 */
final class DeliveryAreaError extends Error
{
    public const string OUTSIDE = 'shopbite-delivery-area-outside';

    public const string BELOW_MINIMUM = 'shopbite-delivery-area-minimum';

    /**
     * @param array<string, string|float> $parameters
     */
    private function __construct(
        private readonly string $key,
        string $message,
        private readonly array $parameters,
    ) {
        parent::__construct($message);
    }

    public static function outside(DeliveryDestination $destination, SalesChannelContext $context): self
    {
        return new self(
            self::OUTSIDE,
            \sprintf(
                self::isGerman($context) ? 'Wir liefern leider nicht nach %s.' : 'We do not deliver to %s.',
                trim($destination->postalCode . ' ' . $destination->locality),
            ),
            ['postalCode' => $destination->postalCode, 'locality' => $destination->locality],
        );
    }

    /**
     * Null when the goods reach the minimum order value of the destination's area.
     *
     * @param float $goodsValue gross, in the currency of the context
     */
    public static function belowMinimum(DeliveryDestination $destination, float $goodsValue, SalesChannelContext $context): ?self
    {
        if ($destination->area === null) {
            return null;
        }
        $minimum = DeliveryAreas::inCurrency($destination->area->getMinimumOrderValue(), $context);
        $missing = round($minimum - $goodsValue, 2);
        if ($missing <= 0) {
            return null;
        }

        return new self(
            self::BELOW_MINIMUM,
            \sprintf(
                self::isGerman($context)
                    ? 'Für Lieferungen im Gebiet „%s“ gilt ein Mindestbestellwert von %s. Es fehlen noch %s.'
                    : 'Deliveries in the area "%s" have a minimum order value of %s. %s is still missing.',
                $destination->area->getName(),
                self::money($minimum, $context),
                self::money($missing, $context),
            ),
            [
                'areaId' => $destination->area->getId(),
                'areaName' => $destination->area->getName(),
                'postalCode' => $destination->postalCode,
                'locality' => $destination->locality,
                'minimumOrderValue' => $minimum,
                'goodsValue' => round($goodsValue, 2),
                'missingAmount' => $missing,
            ],
        );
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
     * @return array<string, string|float>
     */
    #[\Override]
    public function getParameters(): array
    {
        return $this->parameters;
    }

    private static function isGerman(SalesChannelContext $context): bool
    {
        return str_starts_with(strtolower($context->getLanguageInfo()->localeCode), 'de');
    }

    private static function money(float $amount, SalesChannelContext $context): string
    {
        return (string) new \NumberFormatter(self::isGerman($context) ? 'de_DE' : 'en_GB', \NumberFormatter::CURRENCY)
            ->formatCurrency($amount, $context->getCurrency()->getIsoCode());
    }
}
