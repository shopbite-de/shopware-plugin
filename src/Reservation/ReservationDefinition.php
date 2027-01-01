<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\EntityProtectionCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\ReadProtection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\WriteProtection;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StateMachineStateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * The reservation as an entity, because Shopware's state machine works on entities. Nothing else
 * reads or writes it through the DAL: the rule for the free table needs the lock of
 * ReservationStore, so search, sync and the entity routes are closed to every API client,
 * administrators included (only system scope, in which the state machine runs, may pass).
 *
 * Rooms, tables, settings and the tables of a reservation are plain tables without an entity, so
 * the generic Admin API does not know them (as for passkeys).
 *
 * @psalm-api Registered through services.xml
 */
final class ReservationDefinition extends EntityDefinition
{
    public const string ENTITY_NAME = 'shopbite_reservation';

    #[\Override]
    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    #[\Override]
    protected function defineProtections(): EntityProtectionCollection
    {
        return new EntityProtectionCollection([
            new ReadProtection(Context::SYSTEM_SCOPE),
            new WriteProtection(Context::SYSTEM_SCOPE),
        ]);
    }

    #[\Override]
    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            new IdField('id', 'id')->addFlags(new PrimaryKey(), new Required()),
            new FkField('sales_channel_id', 'salesChannelId', SalesChannelDefinition::class)->addFlags(new Required()),
            new FkField('customer_id', 'customerId', CustomerDefinition::class),
            new StateMachineStateField('state_id', 'stateId', ReservationStates::MACHINE)->addFlags(new Required()),
            new StringField('attempt_id', 'attemptId', 64)->addFlags(new Required()),
            new IntField('revision', 'revision')->addFlags(new Required()),
            new StringField('last_step', 'lastStep', 16),
            new DateField('day', 'day')->addFlags(new Required()),
            new DateTimeField('starts_at', 'startsAt')->addFlags(new Required()),
            new DateTimeField('ends_at', 'endsAt')->addFlags(new Required()),
            new DateTimeField('freed_at', 'freedAt'),
            new DateTimeField('cancelled_at', 'cancelledAt'),
            new StringField('cancelled_by', 'cancelledBy', 8),
            new BoolField('is_online', 'isOnline'),
            new DateTimeField('hold_until', 'holdUntil'),
            new IntField('people', 'people')->addFlags(new Required()),
            new StringField('name', 'name', Entry::MAX_NAME)->addFlags(new Required()),
            new StringField('phone', 'phone', Entry::MAX_PHONE),
            new StringField('note', 'note', Entry::MAX_NOTE),
        ]);
    }
}
