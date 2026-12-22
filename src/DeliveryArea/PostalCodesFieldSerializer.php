<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldSerializerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\ListFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;

/**
 * Writes like Shopware's list field, but reads a list of objects from any column value. Shopware's
 * own throws on broken JSON and on anything but a list, and areas are read with every cart.
 *
 * @psalm-api
 */
final readonly class PostalCodesFieldSerializer implements FieldSerializerInterface
{
    /** @psalm-suppress InternalClass core's list serializer is internal, but the only way to keep its writing */
    public function __construct(private ListFieldSerializer $inner)
    {
    }

    /** @psalm-suppress InternalMethod */
    #[\Override]
    public function normalize(Field $field, array $data, WriteParameterBag $parameters): array
    {
        return $this->inner->normalize($field, $data, $parameters);
    }

    /** @psalm-suppress InternalMethod */
    #[\Override]
    public function encode(Field $field, EntityExistence $existence, KeyValuePair $data, WriteParameterBag $parameters): \Generator
    {
        return $this->inner->encode($field, $existence, $data, $parameters);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    #[\Override]
    public function decode(Field $field, mixed $value): array
    {
        $entries = \is_string($value) ? json_decode($value, true) : null;

        return \is_array($entries) ? array_values(array_filter($entries, \is_array(...))) : [];
    }
}
