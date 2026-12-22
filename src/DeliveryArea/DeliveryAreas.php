<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use function Psl\Type\bool;

use Psl\Type\Exception\CoercionException;
use ShopBite\Fulfillment\ShippingMethodFulfillment;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The delivery areas in effect for a sales channel. No active area means the feature has no
 * effect at all, whether the switch is off or no area was created yet: a restaurant that turns
 * the switch on first does not refuse every delivery until its first area is saved.
 */
final readonly class DeliveryAreas
{
    public const string ENABLED = 'ShopBitePlugin.config.deliveryAreasEnabled';

    private const string DATA_KEY = 'shopbite-delivery-areas';

    /**
     * @param EntityRepository<DeliveryAreaCollection> $deliveryAreaRepository
     *
     * @psalm-suppress PossiblyUnusedMethod Constructed by the container
     */
    public function __construct(
        private SystemConfigService $systemConfig,
        private EntityRepository $deliveryAreaRepository,
    ) {
    }

    /**
     * The active areas in the order of the Administration; empty while the switch is off. Areas
     * without a usable postal code are left out: they must not refuse every delivery.
     */
    public function active(SalesChannelContext $context): DeliveryAreaCollection
    {
        if (!$this->isEnabled($context->getSalesChannelId())) {
            return new DeliveryAreaCollection();
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addSorting(new FieldSorting('position'), new FieldSorting('name'), new FieldSorting('id'));

        return $this->deliveryAreaRepository->search($criteria, $context->getContext())->getEntities()
            ->filter(DeliveryAreaMatcher::isUsable(...));
    }

    /**
     * Areas belong to the country of the sales channel, so the same postal code abroad is outside.
     */
    public static function find(DeliveryAreaCollection $areas, string $postalCode, string $locality, string $countryId, SalesChannelContext $context): ?DeliveryAreaEntity
    {
        return $countryId === $context->getSalesChannel()->getCountryId()
            ? DeliveryAreaMatcher::match($areas, $postalCode, $locality)
            : null;
    }

    /**
     * Where a delivery of the cart goes. Null when the areas do not apply: not in effect, pickup,
     * or no address yet (a guest before the checkout).
     *
     * @param CartDataCollection $data keeps the areas for the whole calculation
     */
    public function destination(Delivery $delivery, CartDataCollection $data, SalesChannelContext $context): ?DeliveryDestination
    {
        $address = $delivery->getLocation()->getAddress();
        if ($address === null || ShippingMethodFulfillment::fulfillment($delivery->getShippingMethod()) !== ShippingMethodFulfillment::DELIVERY) {
            return null;
        }
        $areas = $data->get(self::DATA_KEY);
        if (!$areas instanceof DeliveryAreaCollection) {
            $areas = $this->active($context);
            $data->set(self::DATA_KEY, $areas);
        }
        if ($areas->count() === 0) {
            return null;
        }
        $postalCode = trim((string) $address->getZipcode());
        $locality = trim($address->getCity());

        return new DeliveryDestination(
            $postalCode,
            $locality,
            self::find($areas, $postalCode, $locality, $delivery->getLocation()->getCountry()->getId(), $context),
        );
    }

    /**
     * An area for the Store API, amounts gross in the currency of the context.
     *
     * @return array{id: string, name: string, postalCodes: list<array{postalCode: string, locality: string|null}>, minimumOrderValue: float, deliveryFee: float}
     */
    public static function present(DeliveryAreaEntity $area, SalesChannelContext $context): array
    {
        return [
            'id' => $area->getId(),
            'name' => $area->getName(),
            'postalCodes' => array_map(static fn (array $entry): array => [
                'postalCode' => $entry['postalCode'],
                'locality' => $entry['locality'] ?? null,
            ], $area->getPostalCodes()),
            'minimumOrderValue' => self::inCurrency($area->getMinimumOrderValue(), $context),
            'deliveryFee' => self::inCurrency($area->getDeliveryFee(), $context),
        ];
    }

    public static function inCurrency(float $amount, SalesChannelContext $context): float
    {
        return round($amount * $context->getContext()->getCurrencyFactor(), 2);
    }

    private function isEnabled(string $salesChannelId): bool
    {
        $value = $this->systemConfig->get(self::ENABLED, $salesChannelId);

        try {
            return $value !== null && bool()->coerce($value);
        } catch (CoercionException) {
            return false;
        }
    }
}
