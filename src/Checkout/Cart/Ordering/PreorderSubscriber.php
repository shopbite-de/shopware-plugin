<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Ordering;

use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Extension\CheckoutPlaceOrderExtension;
use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Orders for a later day, around the check in OrderingWindowValidator: takes `shopbiteWishedAt`
 * from the request before the cart is calculated for the order (every way to place one through
 * CartOrderRoute passes here), and writes the two custom fields and the delivery day when the check
 * accepted the moment. Nothing but that result is ever written: the fields from any other source
 * are removed from a new order.
 *
 * @psalm-api
 */
final readonly class PreorderSubscriber implements EventSubscriberInterface
{
    /** Parameter of the Store API request that places the order. */
    public const string PARAMETER = 'shopbiteWishedAt';

    public function __construct(private WishedMoments $wishes)
    {
    }

    /**
     * @return array<string, array{string, int}>
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // Before a listener that places the order itself.
            ExtensionDispatcher::pre(CheckoutPlaceOrderExtension::NAME) => ['remember', 10000],
            ExtensionDispatcher::post(CheckoutPlaceOrderExtension::NAME) => ['forget', -10000],
            ExtensionDispatcher::error(CheckoutPlaceOrderExtension::NAME) => ['forget', -10000],
            // After every other listener that writes custom fields.
            CartConvertedEvent::class => ['write', -10000],
        ];
    }

    /**
     * The cart was loaded and checked for now. Its errors reach the order once more through
     * Shopware's checkout gateway, so "closed now" has to go: the calculation that follows checks
     * everything again, for the wished moment.
     */
    public function remember(CheckoutPlaceOrderExtension $extension): void
    {
        $this->wishes->remember($extension->context, $extension->data->get(self::PARAMETER));

        if ($this->wishes->of($extension->context) !== null) {
            $cart = $extension->cart;
            $cart->setErrors($cart->getErrors()->filter(static fn (Error $error): bool => !$error instanceof OrderingClosedError));
        }
    }

    public function forget(CheckoutPlaceOrderExtension $extension): void
    {
        $this->wishes->forget($extension->context);
    }

    public function write(CartConvertedEvent $event): void
    {
        // An order that is edited keeps what was written when it was placed.
        if ($event->getCart()->hasExtension(OrderConverter::ORIGINAL_ID)) {
            return;
        }

        $order = $event->getConvertedCart();
        $preorder = $this->wishes->of($event->getSalesChannelContext())?->preorder;
        $sent = \is_array($order['customFields'] ?? null) ? $order['customFields'] : [];
        $customFields = array_diff_key($sent, array_flip(Preorder::CUSTOM_FIELDS)) + ($preorder?->customFields() ?? []);
        if ($customFields !== $sent) {
            $order['customFields'] = $customFields;
        }

        if ($preorder !== null && \is_array($order['deliveries'] ?? null)) {
            foreach (array_keys($order['deliveries']) as $key) {
                if (\is_array($order['deliveries'][$key])) {
                    $order['deliveries'][$key]['shippingDateEarliest'] = $preorder->shippingDate();
                    $order['deliveries'][$key]['shippingDateLatest'] = $preorder->shippingDate();
                }
            }
        }

        $event->setConvertedCart($order);
    }
}
