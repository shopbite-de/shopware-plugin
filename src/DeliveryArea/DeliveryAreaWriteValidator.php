<?php

declare(strict_types=1);

namespace ShopBite\DeliveryArea;

use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Refuses (400) delivery areas the field definitions let pass, but that nobody can mean: no
 * postal code, a locality without letters or digits, negative amounts. The shape of the postal
 * code entries is checked by PostalCodeField.
 *
 * @psalm-api
 */
final readonly class DeliveryAreaWriteValidator implements EventSubscriberInterface
{
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'validate'];
    }

    /** @psalm-suppress InternalMethod write commands are internal, the event hands out nothing else */
    public function validate(PreWriteValidationEvent $event): void
    {
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() !== DeliveryAreaDefinition::ENTITY_NAME) {
                continue;
            }
            $violations = new ConstraintViolationList();
            foreach (self::problems($command) as $path => $message) {
                $violations->add(new ConstraintViolation($message, $message, [], null, $path, null));
            }
            if ($violations->count() > 0) {
                $event->getExceptions()->add(new WriteConstraintViolationException($violations, $command->getPath()));
            }
        }
    }

    /**
     * @psalm-suppress InternalMethod
     *
     * @return iterable<string, string> path => message
     */
    private static function problems(WriteCommand $command): iterable
    {
        $payload = $command->getPayload();
        if ($command instanceof InsertCommand || \array_key_exists('postal_codes', $payload)) {
            /** @var list<array{locality?: string|null}> $entries checked by PostalCodeField */
            $entries = json_decode((string) ($payload['postal_codes'] ?? '[]'), true);
            if ($entries === []) {
                yield '/postalCodes' => 'A delivery area needs at least one postal code.';
            }
            foreach ($entries as $i => $entry) {
                if (DeliveryAreaMatcher::isUnusableLocality($entry['locality'] ?? '')) {
                    yield '/postalCodes/' . $i . '/locality' => 'The locality has no letters or digits. Leave it out for the whole postal code.';
                }
            }
        }
        foreach (['minimum_order_value' => '/minimumOrderValue', 'delivery_fee' => '/deliveryFee'] as $column => $path) {
            if (($payload[$column] ?? 0) < 0) {
                yield $path => 'This value must not be negative.';
            }
        }
    }
}
