<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Holiday;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopBite\Holiday\HolidayPeriodValidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Uuid\Uuid;

#[CoversClass(HolidayPeriodValidator::class)]
class HolidayPeriodValidatorTest extends TestCase
{
    private const string NEW = '0190000000007000800000000000a001';
    private const string STORED = '0190000000007000800000000000a002';
    private const string STORED_WRONG = '0190000000007000800000000000a003';
    private const string BERLIN = '0190000000007000800000000000b001';
    private const string AUCKLAND = '0190000000007000800000000000b002';
    private const string BROKEN_ZONE = '0190000000007000800000000000b003';

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function newHolidays(): iterable
    {
        yield 'several days' => [self::BERLIN, '2026-12-24 12:00:00.000', '2026-12-26 12:00:00.000', true];
        yield 'one day as the backoffice writes it' => [self::BERLIN, '2026-12-24 12:00:00.000', '2026-12-24 12:00:00.000', true];
        yield 'one day, the end earlier in the day' => [self::BERLIN, '2026-12-24 18:00:00.000', '2026-12-24 08:00:00.000', true];
        yield 'the last day before the first' => [self::BERLIN, '2026-12-26 12:00:00.000', '2026-12-24 12:00:00.000', false];
        yield 'one UTC day, but the end is the day before in the shop' => [self::BERLIN, '2026-12-24 23:30:00.000', '2026-12-24 12:00:00.000', false];
        yield 'two UTC days, but one day in the shop' => [self::AUCKLAND, '2026-12-25 01:00:00.000', '2026-12-24 12:00:00.000', true];
        yield 'an unreadable time zone counts as Berlin' => [self::BROKEN_ZONE, '2026-12-24 23:30:00.000', '2026-12-24 12:00:00.000', false];
    }

    #[DataProvider('newHolidays')]
    public function testNewHoliday(string $salesChannel, string $start, string $end, bool $valid): void
    {
        $errors = $this->validate([$this->insert($start, $end, $salesChannel)]);

        static::assertCount($valid ? 0 : 1, $errors);
    }

    public function testTheErrorNamesTheFieldAndTheReason(): void
    {
        $errors = $this->validate([$this->insert('2026-12-26 12:00:00.000', '2026-12-24 12:00:00.000')]);

        static::assertCount(1, $errors);
        static::assertSame('SHOPBITE__HOLIDAY_ENDS_BEFORE_START', $errors[0]['code']);
        static::assertSame('400', $errors[0]['status']);
        static::assertSame('The last closed day (2026-12-24) is before the first closed day (2026-12-26).', $errors[0]['detail']);
        static::assertSame(['pointer' => '/0/end'], $errors[0]['source']);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function partialUpdates(): iterable
    {
        yield 'only the end, before the stored start' => [['end' => '2026-12-23 12:00:00.000'], false];
        yield 'only the end, after the stored start' => [['end' => '2026-12-31 12:00:00.000'], true];
        yield 'only the start, after the stored end' => [['start' => '2026-12-27 12:00:00.000'], false];
        yield 'only the start, on the stored end' => [['start' => '2026-12-26 12:00:00.000'], true];
    }

    /**
     * @param array<string, string> $payload
     */
    #[DataProvider('partialUpdates')]
    public function testPartialUpdateIsCheckedWithTheStoredDays(array $payload, bool $valid): void
    {
        static::assertCount($valid ? 0 : 1, $this->validate([$this->command(UpdateCommand::class, self::STORED, $payload)]));
    }

    public function testMovingAHolidayToASalesChannelWhereItEndsBeforeItStartsIsRefused(): void
    {
        // One day in Auckland, 25 December, but 25 to 24 December in Berlin.
        $errors = $this->validate([
            $this->insert('2026-12-25 01:00:00.000', '2026-12-24 12:00:00.000', self::AUCKLAND),
            $this->command(UpdateCommand::class, self::NEW, ['sales_channel_id' => Uuid::fromHexToBytes(self::BERLIN)]),
        ]);

        static::assertCount(1, $errors);
    }

    public function testSeveralCommandsForOneHolidayAreCheckedTogether(): void
    {
        $start = $this->command(UpdateCommand::class, self::STORED, ['start' => '2027-01-02 12:00:00.000']);
        $end = $this->command(UpdateCommand::class, self::STORED, ['end' => '2027-01-03 12:00:00.000']);

        static::assertCount(0, $this->validate([$start, $end]));
        static::assertCount(1, $this->validate([$end, $start, $this->command(UpdateCommand::class, self::STORED, ['end' => '2027-01-01 12:00:00.000'])]));
    }

    public function testEveryWrongHolidayOfAWriteIsReported(): void
    {
        $errors = $this->validate([
            $this->insert('2026-12-26 12:00:00.000', '2026-12-24 12:00:00.000'),
            $this->command(UpdateCommand::class, self::STORED, ['end' => '2026-12-01 12:00:00.000']),
        ]);

        static::assertCount(2, $errors);
    }

    public function testAStoredWrongHolidayCanBeCorrectedAndDeleted(): void
    {
        static::assertCount(0, $this->validate([$this->command(UpdateCommand::class, self::STORED_WRONG, ['end' => '2026-12-27 12:00:00.000'])]));
        static::assertCount(0, $this->validate([$this->command(DeleteCommand::class, self::STORED_WRONG, [])]));
        // Shopware sends commands without values for rows a write only touches.
        static::assertCount(0, $this->validate([$this->command(UpdateCommand::class, self::STORED_WRONG, [])]));
    }

    public function testAHolidayDeletedInTheSameWriteIsNotChecked(): void
    {
        static::assertCount(0, $this->validate([
            $this->command(UpdateCommand::class, self::STORED, ['end' => '2026-12-01 12:00:00.000']),
            $this->command(DeleteCommand::class, self::STORED, []),
        ]));
    }

    public function testWritesWithoutHolidaysCostNoQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllAssociative');

        static::assertCount(0, $this->validate([$this->command(UpdateCommand::class, self::STORED, ['end' => '2000-01-01 12:00:00.000'], 'product')], $connection));
    }

    public function testListensToTheValidationOfEveryWrite(): void
    {
        static::assertSame([PreWriteValidationEvent::class => 'validate'], HolidayPeriodValidator::getSubscribedEvents());
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return list<array<string, mixed>>
     */
    private function validate(array $commands, ?Connection $connection = null): array
    {
        $event = new PreWriteValidationEvent(WriteContext::createFromContext(Context::createDefaultContext()), $commands);
        new HolidayPeriodValidator($connection ?? $this->connection())->validate($event);

        return array_values(iterator_to_array($event->getExceptions()->getErrors(), false));
    }

    private function connection(): Connection
    {
        $tables = [
            'shopbite_holiday' => [
                self::STORED => ['start' => '2026-12-24 12:00:00.000', 'end' => '2026-12-26 12:00:00.000', 'sales_channel_id' => Uuid::fromHexToBytes(self::BERLIN)],
                self::STORED_WRONG => ['start' => '2026-12-26 12:00:00.000', 'end' => '2026-12-24 12:00:00.000', 'sales_channel_id' => Uuid::fromHexToBytes(self::BERLIN)],
            ],
            'sales_channel' => [
                // without the column, as before Shopware 6.7.13
                self::BERLIN => [],
                self::AUCKLAND => ['business_time_zone' => 'Pacific/Auckland'],
                self::BROKEN_ZONE => ['business_time_zone' => 'Mars/Olympus'],
            ],
        ];
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql, array $params) use ($tables): array {
                static::assertSame(1, preg_match('/FROM `([a-z_]+)`/', $sql, $match));
                $rows = [];
                foreach ($params['ids'] as $id) {
                    $row = $tables[$match[1]][Uuid::fromBytesToHex($id)] ?? null;
                    if ($row !== null) {
                        $rows[] = ['id' => $id, ...$row];
                    }
                }

                return $rows;
            },
        );

        return $connection;
    }

    private function insert(string $start, string $end, string $salesChannel = self::BERLIN): WriteCommand
    {
        return $this->command(InsertCommand::class, self::NEW, [
            'start' => $start,
            'end' => $end,
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannel),
        ]);
    }

    /**
     * @param class-string<WriteCommand> $class
     * @param array<string, string>      $payload
     */
    private function command(string $class, string $id, array $payload, string $entity = 'shopbite_holiday'): WriteCommand
    {
        $command = $this->createStub($class);
        $command->method('getEntityName')->willReturn($entity);
        $command->method('getPrimaryKey')->willReturn(['id' => Uuid::fromHexToBytes($id)]);
        $command->method('getPayload')->willReturn($payload);
        $command->method('getPath')->willReturn('/0');

        return $command;
    }
}
