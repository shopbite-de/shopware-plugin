<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Promotion;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Promotion\DishCartScopeDiscountPackager;
use ShopBite\Checkout\Cart\Promotion\DishPromotionProcessor;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Rule\LineItemInCategoryRule;
use Shopware\Core\Checkout\Cart\Rule\LineItemUnitPriceRule;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Framework\Rule\Rule;

/**
 * Carts without a configured dish: every kind of discount on every cart gives the same discount
 * line and the same cart price as Shopware without this plugin.
 */
#[CoversClass(DishCartScopeDiscountPackager::class)]
#[CoversClass(DishPromotionProcessor::class)]
class PlainDishDiscountTest extends TestCase
{
    use PromotionServices;

    /**
     * @return iterable<string, array{string, float, string, string, string, bool}>
     */
    public static function discounts(): iterable
    {
        foreach ([['percentage', 10], ['percentage', 33.33], ['percentage', 100], ['absolute', 5], ['absolute', 500], ['fixed', 7.77], ['fixed_unit', 3.33]] as [$type, $value]) {
            foreach (['cart', 'set', 'setgroup'] as $scope) {
                foreach (['none', 'all', 'cheapest', 'dearest'] as $usage) {
                    foreach ([false, true] as $restricted) {
                        yield sprintf('%s %s on %s, %s%s', $type, $value, $scope, $usage, $restricted ? ', restricted' : '')
                            => [$type, $value, $scope, $usage, $restricted];
                    }
                }
            }
        }
    }

    #[DataProvider('discounts')]
    public function testDiscountIsTheOneOfShopware(string $type, float $value, string $scope, string $usage, bool $restricted): void
    {
        $filter = match ($usage) {
            'all' => self::FILTER_ALL,
            'cheapest' => self::FILTER_CHEAPEST,
            'dearest' => self::FILTER_DEAREST,
            default => [],
        };
        $payload = [
            'discountScope' => $scope,
            'groupId' => '1',
            'setGroups' => $scope === 'cart' ? [] : [['groupId' => 'group', 'packagerKey' => 'COUNT', 'value' => 2.0, 'sorterKey' => 'PRICE_ASC', 'rules' => new RuleCollection()]],
        ];
        $granted = 0;

        foreach ($this->carts() as $name => $items) {
            foreach ([CartPrice::TAX_STATE_GROSS, CartPrice::TAX_STATE_NET, CartPrice::TAX_STATE_FREE] as $taxState) {
                $results = [];
                foreach ([false, true] as $decorated) {
                    $restriction = $restricted ? new LineItemInCategoryRule(Rule::OPERATOR_EQ, ['food']) : null;
                    $cart = $this->calculate($decorated, $items(), [
                        $this->discount($type, $value, $restriction, $filter, payload: $payload),
                        $this->discount('percentage', 5, new LineItemUnitPriceRule(Rule::OPERATOR_GTE, 3.0), id: 'second', payload: ['priority' => 0]),
                    ], $this->context($taxState));
                    $granted += $this->discountOf($cart) < 0 ? 1 : 0;
                    $results[] = $this->amountsOf($cart);
                }
                $this->assertSame($results[0], $results[1], $name . ', ' . $taxState);
            }
        }

        $this->assertGreaterThan(0, $granted, 'The table compares discounts, not carts without one.');
    }

    /**
     * @return array<string, callable(): list<LineItem>>
     */
    private function carts(): array
    {
        $food = ['categoryIds' => ['food']];

        return [
            'one dish' => fn (): array => [$this->plain('pizza', 7.99, payload: $food), $this->plain('cola', 2.5, 1, 19)],
            'quantities and taxes' => fn (): array => [$this->plain('pizza', 7.99, 3, payload: $food), $this->plain('cola', 2.49, 7, 19), $this->plain('salad', 5.55, 2, payload: $food)],
            'same prices' => fn (): array => [$this->plain('pizza', 8, 2, payload: $food), $this->plain('wine', 8, 1, 19, $food), $this->plain('pasta', 8, 1, payload: $food)],
        ];
    }

    private function amountsOf(Cart $cart): string
    {
        $lines = [];
        foreach ($cart->getLineItems() as $item) {
            $lines[$item->getId()] = [$item->getPrice(), $item->getQuantity(), $item->isStackable(), $item->hasPayloadValue('composition') ? $item->getPayloadValue('composition') : null];
        }

        return json_encode([$lines, $cart->getPrice(), array_keys($cart->getErrors()->getElements())], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT);
    }
}
