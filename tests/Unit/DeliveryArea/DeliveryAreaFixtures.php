<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use PHPUnit\Framework\MockObject\MockObject;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\Service\CustomFieldsInstaller;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\ContextSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\LanguageInfo;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * A sales channel in country HOME with delivery areas, and deliveries of its carts.
 */
trait DeliveryAreaFixtures
{
    private const string CHANNEL = '0190000000007000800000000000b001';
    private const string HOME = '0190000000007000800000000000c001';
    private const string ABROAD = '0190000000007000800000000000c002';

    private mixed $enabled = true;

    /** @var list<DeliveryAreaEntity> what the repository finds */
    private array $areas = [];

    /** @var list<Criteria> */
    private array $searches = [];

    private function deliveryAreas(): DeliveryAreas
    {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, ?string $salesChannelId): mixed => $key === DeliveryAreas::ENABLED && $salesChannelId === self::CHANNEL ? $this->enabled : null,
        );
        /** @var EntityRepository<DeliveryAreaCollection>&MockObject $repository */
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(function (Criteria $criteria): EntitySearchResult {
            $this->searches[] = $criteria;
            $result = $this->createStub(EntitySearchResult::class);
            $result->method('getEntities')->willReturn(new DeliveryAreaCollection($this->areas));

            return $result;
        });

        return new DeliveryAreas($config, $repository);
    }

    private function context(
        string $taxState = CartPrice::TAX_STATE_GROSS,
        string $locale = 'de-DE',
        float $currencyFactor = 1.0,
        ContextSource $source = new SalesChannelApiSource(self::CHANNEL),
        bool $adminOrder = false,
        ?string $priceBasis = null,
    ): SalesChannelContext {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::CHANNEL);
        $salesChannel->setCountryId(self::HOME);
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $customerGroup = new CustomerGroupEntity();
        $customerGroup->setDisplayGross($taxState === CartPrice::TAX_STATE_GROSS);
        // Shopware 6.7.17 and newer: the stored price from which the group's prices are derived
        if ($priceBasis !== null && method_exists($customerGroup, 'setPriceBasis')) {
            $customerGroup->setPriceBasis($priceBasis);
        }

        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::CHANNEL);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getContext')->willReturn(new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM], Defaults::LIVE_VERSION, $currencyFactor));
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getCurrentCustomerGroup')->willReturn($customerGroup);
        $context->method('getCurrencyId')->willReturn(Defaults::CURRENCY);
        $context->method('getLanguageInfo')->willReturn(new LanguageInfo('language', $locale));
        $context->method('getTaxState')->willReturn($taxState);
        $context->method('buildTaxRules')->willReturnCallback(static fn (string $taxId): TaxRuleCollection => new TaxRuleCollection([new TaxRule((float) $taxId)]));
        $context->method('getItemRounding')->willReturn(new CashRoundingConfig(2, 0.01, true));
        $context->method('getTotalRounding')->willReturn(new CashRoundingConfig(2, 0.01, true));
        $context->method('hasPermission')->willReturnCallback(static fn (string $permission): bool => $adminOrder && $permission === 'allowProductPriceOverwrites');

        return $context;
    }

    private function location(?string $postalCode, string $city = 'Musterstadt', string $countryId = self::HOME): ShippingLocation
    {
        $country = new CountryEntity();
        $country->setId($countryId);
        $address = new CustomerAddressEntity();
        $address->setCountry($country);
        $address->setCity($city);
        if ($postalCode !== null) {
            $address->setZipcode($postalCode);
        }

        return ShippingLocation::createFromAddress($address);
    }

    private function locationWithoutAddress(): ShippingLocation
    {
        $country = new CountryEntity();
        $country->setId(self::HOME);

        return ShippingLocation::createFromCountry($country);
    }

    private function delivery(ShippingLocation $location, string $fulfillment = 'delivery', ?DeliveryPositionCollection $positions = null): Delivery
    {
        $method = new ShippingMethodEntity();
        $method->setId('0190000000007000800000000000d001');
        $method->setUniqueIdentifier($method->getId());
        $method->setTaxType(ShippingMethodEntity::TAX_TYPE_AUTO);
        $method->setCustomFields([CustomFieldsInstaller::SHOPBITE_FULFILLMENT => $fulfillment]);

        return new Delivery(
            $positions ?? new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            $method,
            $location,
            new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()),
        );
    }
}
