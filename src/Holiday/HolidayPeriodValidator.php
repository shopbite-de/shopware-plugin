<?php

declare(strict_types=1);

namespace ShopBite\Holiday;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use ShopBite\Checkout\Cart\Ordering\OrderingWindowValidator;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Refuses to write a holiday whose last day is before its first day, which would close nothing.
 * Days are counted as OrderingWindow counts them: the dates of `start` and `end` in the time zone
 * of the sales channel. A holiday is checked as it is after the write, so also when only one of
 * its days is written; stored holidays that no write changes are left alone.
 *
 * @psalm-api
 */
final readonly class HolidayPeriodValidator implements EventSubscriberInterface
{
    public const string ENDS_BEFORE_START = 'SHOPBITE__HOLIDAY_ENDS_BEFORE_START';

    private const array COLUMNS = ['start' => true, 'end' => true, 'sales_channel_id' => true];

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'validate'];
    }

    public function validate(PreWriteValidationEvent $event): void
    {
        $written = self::writtenHolidays($event->getCommands());
        if ($written === []) {
            return;
        }

        $stored = $this->rows(HolidayDefinition::ENTITY_NAME, array_keys($written));
        $holidays = [];
        foreach ($written as $id => ['path' => $path, 'values' => $values]) {
            $holidays[] = ['path' => $path, ...$values, ...array_diff_key($stored[$id] ?? [], $values)];
        }

        $salesChannels = $this->rows('sales_channel', array_values(array_filter(
            array_column($holidays, 'sales_channel_id'),
            \is_string(...),
        )));

        foreach ($holidays as $holiday) {
            $start = $holiday['start'] ?? null;
            $end = $holiday['end'] ?? null;
            if (!\is_string($start) || !\is_string($end)) {
                continue;
            }

            $timeZone = self::timeZone($salesChannels[$holiday['sales_channel_id'] ?? ''] ?? []);
            $firstDay = self::day($start, $timeZone);
            $lastDay = self::day($end, $timeZone);
            if ($lastDay < $firstDay) {
                $event->getExceptions()->add(self::endsBeforeStart($firstDay, $lastDay, $holiday['path']));
            }
        }
    }

    /**
     * The written values per holiday id, over all commands of the write (one sync request may
     * write a holiday more than once).
     *
     * @param list<WriteCommand> $commands
     *
     * @psalm-suppress InternalMethod write commands are internal, the event hands out nothing else
     *
     * @return array<string, array{path: string, values: array<string, mixed>}>
     */
    private static function writtenHolidays(array $commands): array
    {
        $holidays = [];
        foreach ($commands as $command) {
            $id = $command->getPrimaryKey()['id'] ?? null;
            if ($command->getEntityName() !== HolidayDefinition::ENTITY_NAME || !\is_string($id)) {
                continue;
            }
            if ($command instanceof DeleteCommand) {
                unset($holidays[$id]);

                continue;
            }
            $values = array_intersect_key($command->getPayload(), self::COLUMNS);
            if ($values !== []) {
                $previous = $command instanceof InsertCommand ? [] : $holidays[$id]['values'] ?? [];
                $holidays[$id] = ['path' => $command->getPath(), 'values' => [...$previous, ...$values]];
            }
        }

        return $holidays;
    }

    /**
     * All columns, because `sales_channel.business_time_zone` does not exist before Shopware 6.7.13.
     *
     * @param array<array-key> $ids binary ids
     *
     * @return array<array-key, array<string, mixed>> by binary id
     */
    private function rows(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT * FROM `%s` WHERE id IN (:ids)', $table),
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        );

        return array_column($rows, null, 'id');
    }

    /**
     * As OrderingWindowValidator reads it.
     *
     * @param array<string, mixed> $salesChannel
     */
    private static function timeZone(array $salesChannel): \DateTimeZone
    {
        $timeZone = $salesChannel['business_time_zone'] ?? null;

        try {
            return new \DateTimeZone(\is_string($timeZone) && $timeZone !== '' ? $timeZone : OrderingWindowValidator::DEFAULT_TIME_ZONE);
        } catch (\Exception) {
            return new \DateTimeZone(OrderingWindowValidator::DEFAULT_TIME_ZONE);
        }
    }

    private static function day(string $instant, \DateTimeZone $timeZone): string
    {
        return new \DateTimeImmutable($instant, new \DateTimeZone('UTC'))->setTimezone($timeZone)->format('Y-m-d');
    }

    private static function endsBeforeStart(string $firstDay, string $lastDay, string $path): WriteConstraintViolationException
    {
        $template = 'The last closed day ({{ lastDay }}) is before the first closed day ({{ firstDay }}).';
        $parameters = ['{{ lastDay }}' => $lastDay, '{{ firstDay }}' => $firstDay];

        return new WriteConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation(strtr($template, $parameters), $template, $parameters, null, '/end', $lastDay, null, self::ENDS_BEFORE_START),
        ]), $path);
    }
}
