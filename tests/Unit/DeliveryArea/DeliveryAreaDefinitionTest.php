<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaDefinition;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreaMatcher;
use ShopBite\DeliveryArea\PostalCodesField;
use ShopBite\DeliveryArea\PostalCodesFieldSerializer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\ListFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Symfony\Component\Validator\Validation;

#[CoversClass(DeliveryAreaDefinition::class)]
#[CoversClass(DeliveryAreaEntity::class)]
#[CoversClass(PostalCodesField::class)]
#[CoversClass(PostalCodesFieldSerializer::class)]
#[UsesClass(DeliveryAreaMatcher::class)]
class DeliveryAreaDefinitionTest extends TestCase
{
    /**
     * @param list<array{postalCode: string, locality?: string|null}> $expected
     */
    #[DataProvider('columns')]
    public function testWhateverTheColumnHoldsOnlyUsableEntriesAreRead(?string $column, array $expected): void
    {
        $area = new DeliveryAreaEntity();
        $area->assign(['postalCodes' => $this->serializer()->decode(new PostalCodesField('postal_codes', 'postalCodes'), $column)]);

        $this->assertSame($expected, $area->getPostalCodes());
    }

    /**
     * @return iterable<string, array{string|null, list<array{postalCode: string, locality?: string|null}>}>
     */
    public static function columns(): iterable
    {
        $valid = ['postalCode' => '12345', 'locality' => null];

        yield 'valid' => ['[{"postalCode":"12345","locality":null},{"postalCode":"12346"}]', [$valid, ['postalCode' => '12346']]];
        yield 'NULL' => [null, []];
        yield 'broken JSON' => ['[{"postalCode":', []];
        yield 'empty' => ['', []];
        yield 'JSON null' => ['null', []];
        yield 'number' => ['12345', []];
        yield 'string' => ['"12345"', []];
        yield 'object' => ['{"postalCode":"12345"}', []];
        yield 'null entries' => ['[null,{"postalCode":"12345","locality":null},null]', [$valid]];
        yield 'scalars and lists' => ['["12345",1,true,["12345"],[]]', []];
        yield 'without the key' => ['[{},{"locality":"Musterdorf"}]', []];
        yield 'wrong types' => ['[{"postalCode":12345},{"postalCode":null},{"postalCode":["1"]},{"postalCode":"12345","locality":1},{"postalCode":"12345","locality":["x"]}]', []];
        yield 'nothing to match' => ['[{"postalCode":"-"},{"postalCode":" "},{"postalCode":"\u200b"},{"postalCode":"12345","locality":"-"}]', []];
    }

    public function testEntriesAreFilteredForEveryReader(): void
    {
        $area = new DeliveryAreaEntity();
        $area->assign(['postalCodes' => [null, 'x', ['postalCode' => '12345']]]);

        $this->assertSame([['postalCode' => '12345']], $area->getPostalCodes());
    }

    public function testListIsWrittenAsBefore(): void
    {
        $postalCodes = [['postalCode' => '12345', 'locality' => 'Müsterdorf'], ['postalCode' => '12346']];
        $definition = new DeliveryAreaDefinition();
        $written = iterator_to_array($this->serializer()->encode(
            new PostalCodesField('postal_codes', 'postalCodes'),
            EntityExistence::createEmpty(),
            new KeyValuePair('postalCodes', $postalCodes, true),
            new WriteParameterBag($definition, WriteContext::createFromContext(Context::createDefaultContext()), '', new WriteCommandQueue()),
        ));

        $this->assertSame($postalCodes, json_decode((string) $written['postal_codes'], true));
        $this->assertSame(['a' => 1], $this->serializer()->normalize(new PostalCodesField('postal_codes', 'postalCodes'), ['a' => 1], $this->createStub(WriteParameterBag::class)));
    }

    public function testDefaults(): void
    {
        $this->assertSame(['active' => true, 'position' => 0, 'minimumOrderValue' => 0.0, 'deliveryFee' => 0.0], new DeliveryAreaDefinition()->getDefaults());
    }

    private function serializer(): PostalCodesFieldSerializer
    {
        return new PostalCodesFieldSerializer(new ListFieldSerializer(Validation::createValidator(), $this->createStub(DefinitionInstanceRegistry::class)));
    }
}
