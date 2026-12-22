<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaDefinition;
use ShopBite\DeliveryArea\PostalCodeField;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\ListFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validation;

#[CoversClass(DeliveryAreaDefinition::class)]
#[CoversClass(PostalCodeField::class)]
class DeliveryAreaDefinitionTest extends TestCase
{
    /**
     * @param list<mixed> $postalCodes
     * @param list<string> $paths
     */
    #[DataProvider('postalCodes')]
    public function testEveryPostalCodeEntryIsValidated(array $postalCodes, array $paths): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [DeliveryAreaDefinition::class, SalesChannelDefinition::class],
            $validator = Validation::createValidator(),
            $this->createStub(EntityWriteGatewayInterface::class),
        );
        $definition = $registry->get(DeliveryAreaDefinition::class);
        $field = $definition->getField('postalCodes');
        $this->assertInstanceOf(ListField::class, $field);
        $context = WriteContext::createFromContext(Context::createDefaultContext());

        $written = iterator_to_array(new ListFieldSerializer($validator, $registry)->encode(
            $field,
            EntityExistence::createEmpty(),
            new KeyValuePair('postalCodes', $postalCodes, true),
            new WriteParameterBag($definition, $context, '', new WriteCommandQueue()),
        ));

        $this->assertSame($postalCodes, json_decode($written['postal_codes'], true));
        $errors = [];
        foreach ($context->getExceptions()->getErrors() as $error) {
            $errors[] = $error['source']['pointer'] ?? $error['code'];
        }
        $this->assertSame($paths, $errors);
    }

    /**
     * @return iterable<string, array{list<mixed>, list<string>}>
     */
    public static function postalCodes(): iterable
    {
        yield 'with and without locality' => [[['postalCode' => '12345', 'locality' => 'Müsterdorf'], ['postalCode' => '12346', 'locality' => null], ['postalCode' => '12347']], []];
        yield 'missing postal code' => [[['locality' => 'Musterdorf']], ['/postalCodes/key/postalCode']];
        yield 'empty postal code' => [[['postalCode' => '']], ['/postalCodes/key/postalCode']];
        yield 'number' => [[['postalCode' => 12345]], ['/postalCodes/key/postalCode']];
        yield 'plain string' => [['12345'], ['/postalCodes/0']];
        yield 'unknown key' => [[['postalCode' => '12345', 'city' => 'Musterdorf']], ['FRAMEWORK__WRITE_UNEXPECTED_FIELD_ERROR']];
    }

    public function testDefaults(): void
    {
        $this->assertSame(['active' => true, 'position' => 0, 'minimumOrderValue' => 0.0, 'deliveryFee' => 0.0], new DeliveryAreaDefinition()->getDefaults());
    }
}
