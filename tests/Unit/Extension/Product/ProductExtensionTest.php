<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Extension\Product;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Extension\Product\ProductExtension;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

#[CoversClass(ProductExtension::class)]
class ProductExtensionTest extends TestCase
{
    public function testStoreApiMayAnswerTheMainVariant(): void
    {
        $extension = new ProductExtension();
        $fields = new FieldCollection();
        $extension->extendFields($fields);

        $field = $fields->first();

        $this->assertSame('product', $extension->getEntityName());
        $this->assertCount(1, $fields);
        $this->assertSame('shopbiteMainVariant', $field?->getPropertyName());
        $this->assertTrue($field->is(Runtime::class));
        $this->assertTrue($field->getFlag(ApiAware::class)?->isSourceAllowed(SalesChannelApiSource::class));
        $this->assertFalse($field->getFlag(ApiAware::class)->isSourceAllowed(AdminApiSource::class));
    }
}
