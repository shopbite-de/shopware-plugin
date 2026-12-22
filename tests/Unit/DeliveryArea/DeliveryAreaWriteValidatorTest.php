<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaDefinition;
use ShopBite\DeliveryArea\DeliveryAreaMatcher;
use ShopBite\DeliveryArea\DeliveryAreaWriteValidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;

#[CoversClass(DeliveryAreaWriteValidator::class)]
#[UsesClass(DeliveryAreaDefinition::class)]
#[UsesClass(DeliveryAreaMatcher::class)]
class DeliveryAreaWriteValidatorTest extends TestCase
{
    private const string VALID = '[{"postalCode":"12345","locality":null},{"postalCode":"12346","locality":"Müsterdorf"},{"postalCode":"12347"}]';

    public function testSubscribedEvents(): void
    {
        $this->assertSame([PreWriteValidationEvent::class], array_keys(DeliveryAreaWriteValidator::getSubscribedEvents()));
    }

    /**
     * @param class-string<WriteCommand> $command
     * @param array<string, mixed>       $payload
     * @param list<string>               $pointers
     */
    #[DataProvider('writes')]
    public function testUnusableAreasAreRefused(string $command, array $payload, array $pointers, string $entity = DeliveryAreaDefinition::ENTITY_NAME): void
    {
        $write = $this->createStub($command);
        $write->method('getEntityName')->willReturn($entity);
        $write->method('getPayload')->willReturn($payload);
        $write->method('getPath')->willReturn('/0');
        $event = new PreWriteValidationEvent(WriteContext::createFromContext(Context::createDefaultContext()), [$write]);

        new DeliveryAreaWriteValidator()->validate($event);

        $errors = iterator_to_array($event->getExceptions()->getErrors(), false);
        $this->assertSame($pointers, array_map(static fn (array $error): string => $error['source']['pointer'], $errors));
        foreach ($errors as $error) {
            $this->assertSame('400', $error['status']);
        }
    }

    /**
     * @return iterable<string, array{0: class-string<WriteCommand>, 1: array<string, mixed>, 2: list<string>, 3?: string}>
     */
    public static function writes(): iterable
    {
        yield 'valid' => [InsertCommand::class, ['postal_codes' => self::VALID, 'minimum_order_value' => 0.0, 'delivery_fee' => 2.5], []];
        yield 'created without postal codes' => [InsertCommand::class, ['delivery_fee' => 2.5], ['/0/postalCodes']];
        yield 'created with null' => [InsertCommand::class, ['postal_codes' => null], ['/0/postalCodes']];
        yield 'created with an empty list' => [InsertCommand::class, ['postal_codes' => '[]'], ['/0/postalCodes']];
        yield 'emptied' => [UpdateCommand::class, ['postal_codes' => '[]'], ['/0/postalCodes']];
        yield 'other field changed' => [UpdateCommand::class, ['delivery_fee' => 3.0], []];
        yield 'unusable locality' => [UpdateCommand::class, ['postal_codes' => '[{"postalCode":"12345"},{"postalCode":"12345","locality":"-"}]'], ['/0/postalCodes/1/locality']];
        yield 'blank locality is none' => [UpdateCommand::class, ['postal_codes' => '[{"postalCode":"12345","locality":" "}]'], []];
        yield 'null entry' => [InsertCommand::class, ['postal_codes' => '[null]'], ['/0/postalCodes/0']];
        yield 'null after a valid entry' => [UpdateCommand::class, ['postal_codes' => '[{"postalCode":"12345"},null]'], ['/0/postalCodes/1']];
        yield 'scalar entries' => [UpdateCommand::class, ['postal_codes' => '["12345",12345,true]'], ['/0/postalCodes/0', '/0/postalCodes/1', '/0/postalCodes/2']];
        yield 'list as entry' => [UpdateCommand::class, ['postal_codes' => '[["12345"],[]]'], ['/0/postalCodes/0', '/0/postalCodes/1']];
        yield 'entry without the key' => [UpdateCommand::class, ['postal_codes' => '[{},{"locality":"Musterdorf"}]'], ['/0/postalCodes/0', '/0/postalCodes/1']];
        yield 'unknown key' => [UpdateCommand::class, ['postal_codes' => '[{"postalCode":"12345","city":"Musterdorf"}]'], ['/0/postalCodes/0']];
        yield 'wrong types' => [UpdateCommand::class, ['postal_codes' => '[{"postalCode":12345},{"postalCode":null},{"postalCode":"12345","locality":1},{"postalCode":"12345","locality":["Musterdorf"]}]'], ['/0/postalCodes/0', '/0/postalCodes/1', '/0/postalCodes/2', '/0/postalCodes/3']];
        yield 'unusable postal codes' => [UpdateCommand::class, ['postal_codes' => '[{"postalCode":"-"},{"postalCode":" "},{"postalCode":""},{"postalCode":"\u200b"}]'], ['/0/postalCodes/0/postalCode', '/0/postalCodes/1/postalCode', '/0/postalCodes/2/postalCode', '/0/postalCodes/3/postalCode']];
        yield 'null in columns with a default' => [InsertCommand::class, ['postal_codes' => self::VALID, 'minimum_order_value' => null, 'delivery_fee' => null, 'active' => null, 'position' => null], ['/0/minimumOrderValue', '/0/deliveryFee', '/0/active', '/0/position']];
        yield 'negative amounts' => [UpdateCommand::class, ['minimum_order_value' => -1.0, 'delivery_fee' => -0.01], ['/0/minimumOrderValue', '/0/deliveryFee']];
        yield 'deleted' => [DeleteCommand::class, [], []];
        yield 'other entity' => [InsertCommand::class, ['delivery_fee' => -1.0], [], 'shopbite_holiday'];
    }
}
