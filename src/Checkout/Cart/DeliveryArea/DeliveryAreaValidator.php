<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\DeliveryArea;

use ShopBite\Checkout\Cart\Ordering\OrderingWindowValidator;
use ShopBite\DeliveryArea\DeliveryAreas;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartValidatorInterface;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Blocks deliveries outside every delivery area and below the minimum order value of the area.
 * Only once the context has a delivery address: without one the area is unknown, and no order can
 * be placed without a customer and thus an address. Cart errors never keep anybody from changing
 * the cart. Orders entered in the administration are not checked, as in OrderingWindowValidator.
 *
 * @psalm-api
 */
final readonly class DeliveryAreaValidator implements CartValidatorInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private DeliveryAreas $deliveryAreas)
    {
    }

    #[\Override]
    public function validate(Cart $cart, ErrorCollection $errors, SalesChannelContext $context): void
    {
        $delivery = $cart->getDeliveries()->first();
        if ($delivery === null
            || !$context->getContext()->getSource() instanceof SalesChannelApiSource
            || $context->hasPermission(OrderingWindowValidator::ADMIN_ORDER_PERMISSION)
        ) {
            return;
        }
        $destination = $this->deliveryAreas->destination($delivery, $cart->getData(), $context);
        if ($destination === null) {
            return;
        }
        $error = $destination->area === null
            ? DeliveryAreaError::outside($destination, $context)
            : DeliveryAreaError::belowMinimum($destination, self::goodsValue($cart), $context);
        if ($error !== null) {
            $errors->add($error);
        }
    }

    /**
     * The goods after discounts and without shipping, gross also for customers with net prices,
     * because the restaurant enters the minimum gross.
     */
    private static function goodsValue(Cart $cart): float
    {
        $price = $cart->getPrice();

        return $price->getPositionPrice() + ($price->getTaxStatus() === CartPrice::TAX_STATE_NET
            ? $cart->getLineItems()->getPrices()->getCalculatedTaxes()->getAmount()
            : 0.0);
    }
}
