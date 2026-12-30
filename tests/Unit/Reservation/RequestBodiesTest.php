<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Checkout\Cart\Dish\DishText;
use ShopBite\Reservation\Entry;
use ShopBite\Reservation\RequestFields;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\RoomPlan;
use ShopBite\Time\IsoInstant;

#[CoversClass(Entry::class)]
#[CoversClass(RequestFields::class)]
#[CoversClass(ReservationSettings::class)]
#[CoversClass(RoomPlan::class)]
#[UsesClass(ReservationRefused::class)]
#[UsesClass(DishText::class)]
#[UsesClass(IsoInstant::class)]
class RequestBodiesTest extends TestCase
{
    private const array GUEST = ['attemptId' => 'Zk3f0aQ9_sX-81mPq7Tr', 'people' => 2, 'startsAt' => '2027-01-02T19:00:00+01:00', 'name' => 'Anna Muster', 'phone' => '030 1234567'];
    private const string ID = '1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d';
    private const string OTHER_ID = '2a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d';
    private const array ENTRY = ['attemptId' => 'attempt-1', 'people' => 4, 'startsAt' => '2027-01-02T19:00:00+01:00', 'name' => 'Anna Muster'];
    private const array TABLE = ['id' => self::ID, 'name' => 'T1', 'minPeople' => 1, 'maxPeople' => 2, 'active' => true];

    public function testEntryIsCleaned(): void
    {
        $entry = Entry::fromBody([
            ...self::ENTRY,
            'startsAt' => '2027-01-02T19:00:42.5+01:00',
            'name' => "  Anna\u{202E}\n Muster ",
            'phone' => ' ',
            'tableIds' => [self::ID, self::ID],
        ]);

        self::assertSame('Anna Muster', $entry->name);
        self::assertNull($entry->phone);
        self::assertNull($entry->note);
        self::assertSame([self::ID], $entry->tableIds);
        self::assertSame('2027-01-02T19:00:00.000000+01:00', $entry->startsAt->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongEntries(): iterable
    {
        yield 'no attempt' => [['attemptId' => null], 'attemptId'];
        yield 'attempt with other characters' => [['attemptId' => 'attempt 1'], 'attemptId'];
        yield 'nobody' => [['people' => 0], 'people'];
        yield 'people as text' => [['people' => '4'], 'people'];
        yield 'no offset' => [['startsAt' => '2027-01-02T19:00:00'], 'startsAt'];
        yield 'day that does not exist' => [['startsAt' => '2027-02-30T19:00:00+01:00'], 'startsAt'];
        yield 'empty name' => [['name' => " \u{200B} "], 'name'];
        yield 'long name' => [['name' => str_repeat('ä', 101)], 'name'];
        yield 'name as list' => [['name' => ['Anna Muster']], 'name'];
        yield 'broken text' => [['name' => "\xff"], 'name'];
        yield 'long phone' => [['phone' => str_repeat('1', 41)], 'phone'];
        yield 'long note' => [['note' => str_repeat('x', 201)], 'note'];
        yield 'no tables' => [['tableIds' => []], 'tableIds'];
        yield 'table that is no id' => [['tableIds' => ['T1']], 'tableIds'];
        yield 'tables as object' => [['tableIds' => ['a' => self::ID]], 'tableIds'];
        yield 'unknown field' => [['Anna Muster' => 1], '*'];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('wrongEntries')]
    public function testWrongEntryNamesTheFieldAndNoValue(array $changes, string $field): void
    {
        $refused = self::refused(static fn (): Entry => Entry::fromBody([...self::ENTRY, ...$changes]));

        self::assertSame(ReservationRefused::INVALID, $refused->errorCode);
        self::assertStringStartsWith($field . ' ', $refused->getMessage());
        self::assertStringNotContainsString('Anna', $refused->getMessage());
        $answer = json_decode((string) $refused->toResponse()->getContent(), true);
        self::assertSame(['field' => $field], $answer['errors'][0]['meta']);
        self::assertSame(400, $refused->toResponse()->getStatusCode());
    }

    public function testDefaultsAreOff(): void
    {
        $settings = ReservationSettings::fromRow(false);
        $utc = new \DateTimeZone('UTC');

        self::assertFalse($settings->isOn());
        self::assertSame([90, 90, 120, 150, 180, 180], array_map($settings->minutesFor(...), [1, 2, 3, 8, 9, 500]));
        self::assertSame(
            ['lastRunAt' => null, 'overdue' => false],
            $settings->toArray($utc, new \DateTimeImmutable())['deletion'],
        );
    }

    public function testSettingsChange(): void
    {
        $settings = new ReservationSettings()->with(['reservations' => 'book', 'durations' => [['upToPeople' => 6, 'minutes' => 100], ['minutes' => 200]]]);

        self::assertTrue($settings->isOn());
        self::assertSame([100, 200], [$settings->minutesFor(6), $settings->minutesFor(7)]);
        self::assertSame(30, $settings->deleteAfterDays);
        self::assertSame([['upToPeople' => 6, 'minutes' => 100], ['upToPeople' => null, 'minutes' => 200]], $settings->durations);
    }

    public function testWhatGuestsCanAskForChangesOneByOne(): void
    {
        $settings = new ReservationSettings()->with(['reservations' => 'online', 'holdMinutes' => 45])->with(['daysAhead' => 14]);
        $answer = $settings->toArray(new \DateTimeZone('UTC'), new \DateTimeImmutable());

        self::assertTrue($settings->isOnline());
        self::assertSame([120, 14, 60, 9, 45], [$answer['minimumNoticeMinutes'], $answer['daysAhead'], $answer['lastArrivalMinutes'], $answer['largestOnlineGroup'], $answer['holdMinutes']]);
        self::assertSame(['minimum_notice_minutes' => 120, 'days_ahead' => 14, 'last_arrival_minutes' => 60, 'largest_online_group' => 9, 'hold_minutes' => 45], $settings->onlineColumns());
        self::assertFalse($settings->with(['reservations' => 'book'])->isOnline());
        self::assertArrayNotHasKey('daysAhead', $settings->with(['reservations' => 'off'])->toArray(new \DateTimeZone('UTC'), new \DateTimeImmutable()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongGuestEntries(): iterable
    {
        yield 'guessable attempt' => [['attemptId' => 'attempt-1'], 'attemptId'];
        yield 'no name' => [['name' => ' '], 'name'];
        foreach (['Hangul filler' => "\u{3164}", 'fillers and marks' => "\u{115F}\u{FFA0} \u{0301}", 'empty braille' => "\u{2800}", 'blank musical and Egyptian signs' => "\u{1D159}\u{13441}", 'zero width' => "\u{200B}\u{2060}"] as $what => $nothing) {
            yield 'a name that shows nothing: ' . $what => [['name' => $nothing], 'name'];
        }
        yield 'no number' => [['phone' => null], 'phone'];
        yield 'short number' => [['phone' => '012 345'], 'phone'];
        yield 'text as number' => [['phone' => 'call me 0301234567'], 'phone'];
        yield 'a table' => [['tableIds' => [self::ID]], '*'];
        yield 'long note' => [['note' => str_repeat('x', 201)], 'note'];
        yield 'nobody' => [['people' => 0], 'people'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('wrongGuestEntries')]
    public function testWrongRequestsOfGuests(array $change, string $field): void
    {
        self::assertStringStartsWith($field . ' ', self::refused(static fn (): Entry => Entry::byGuest([...self::GUEST, ...$change]))->getMessage());
    }

    public function testNamesOfEveryScript(): void
    {
        foreach (['Ayşe Yılmaz', '김민준', 'Нина', 'محمد', "O'Neill", 'X'] as $name) {
            self::assertSame($name, Entry::byGuest([...self::GUEST, 'name' => $name])->name);
        }
    }

    public function testTheAttemptOfAGuestIsStoredAsAHashThatNoStaffEntryCanName(): void
    {
        $entry = Entry::byGuest(self::GUEST);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $entry->attemptId);
        self::assertNotSame(hash('sha256', self::GUEST['attemptId']), $entry->attemptId);
    }

    public function testOneTelephoneNumberInEveryWriting(): void
    {
        foreach (['030/1234567', '+49 (0)30 1234567', '0049 (0)30 123-45-67', '(030) 1234567', '49 30 1234567', '+49 030 1234567', '+49 (030) 1234567', '0049 030 1234567', '+49 0 30 1234567', '+49 (0 30) 1234567', '+49( 0 )30 1234567'] as $written) {
            self::assertSame('49301234567', Entry::normalPhone($written), $written);
        }
        // Numbers in Italy keep their zero.
        self::assertSame('39061234567', Entry::normalPhone('+39 06 1234567'));
        self::assertSame('39061234567', Entry::normalPhone('0039 06 1234567'));
        // Another area code, another country, one more digit.
        foreach (['040 1234567', '+43 30 1234567', '030 1234567-1'] as $other) {
            self::assertNotSame('49301234567', Entry::normalPhone($other), $other);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongSettings(): iterable
    {
        yield 'nothing' => [[], '*'];
        yield 'unknown' => [['mode' => 'book'], '*'];
        yield 'unknown mode' => [['reservations' => 'auto'], 'reservations'];
        yield 'too little notice' => [['minimumNoticeMinutes' => 59], 'minimumNoticeMinutes'];
        yield 'too much notice' => [['minimumNoticeMinutes' => 10081], 'minimumNoticeMinutes'];
        yield 'no day ahead' => [['daysAhead' => 0], 'daysAhead'];
        yield 'further than the staff can' => [['daysAhead' => 366], 'daysAhead'];
        yield 'last arrival after closing' => [['lastArrivalMinutes' => -1], 'lastArrivalMinutes'];
        yield 'nobody online' => [['largestOnlineGroup' => 0], 'largestOnlineGroup'];
        yield 'group as text' => [['largestOnlineGroup' => '9'], 'largestOnlineGroup'];
        yield 'no time to answer' => [['holdMinutes' => 14], 'holdMinutes'];
        yield 'held for more than a day' => [['holdMinutes' => 1441], 'holdMinutes'];
        yield 'null' => [['reservations' => null], 'reservations'];
        yield 'no days' => [['deleteAfterDays' => 0], 'deleteAfterDays'];
        yield 'too many days' => [['deleteAfterDays' => 366], 'deleteAfterDays'];
        yield 'no durations' => [['durations' => []], 'durations'];
        yield 'nothing for everybody else' => [['durations' => [['upToPeople' => 2, 'minutes' => 90]]], 'durations[0].upToPeople'];
        yield 'everybody first' => [['durations' => [['upToPeople' => null, 'minutes' => 90], ['upToPeople' => null, 'minutes' => 90]]], 'durations[0].upToPeople'];
        yield 'not ascending' => [['durations' => [['upToPeople' => 4, 'minutes' => 90], ['upToPeople' => 4, 'minutes' => 90], ['minutes' => 90]]], 'durations[1].upToPeople'];
        yield 'too short' => [['durations' => [['upToPeople' => null, 'minutes' => 14]]], 'durations[0].minutes'];
        yield 'too long' => [['durations' => [['upToPeople' => null, 'minutes' => 721]]], 'durations[0].minutes'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrongSettings')]
    public function testWrongSettings(array $body, string $field): void
    {
        self::assertStringStartsWith($field . ' ', self::refused(static fn (): ReservationSettings => new ReservationSettings()->with($body))->getMessage());
    }

    public function testDeletionIsOverdueAfterTwoDays(): void
    {
        $row = [
            'mode' => 'book',
            'durations' => '[{"upToPeople":null,"minutes":90}]',
            'delete_after_days' => '30',
            'tables_revision' => '3',
            'last_deletion_at' => null,
            'created_at' => '2027-01-01 12:00:00.000',
            'minimum_notice_minutes' => '120',
            'days_ahead' => '60',
            'last_arrival_minutes' => '60',
            'largest_online_group' => '9',
            'hold_minutes' => '120',
        ];
        $deletion = static fn (array $changes, string $now): array => ReservationSettings::fromRow([...$row, ...$changes])
            ->toArray(new \DateTimeZone('Europe/Berlin'), new \DateTimeImmutable($now))['deletion'];

        self::assertSame(['lastRunAt' => null, 'overdue' => false], $deletion([], '2027-01-03T12:00:00Z'));
        self::assertSame(['lastRunAt' => null, 'overdue' => true], $deletion([], '2027-01-03T12:00:01Z'));
        self::assertSame(
            ['lastRunAt' => '2027-01-03T04:00:00+01:00', 'overdue' => false],
            $deletion(['last_deletion_at' => '2027-01-03 03:00:00.000'], '2027-01-04T12:00:00Z'),
        );
    }

    public function testDeletionPeriodIsCountedFromNow(): void
    {
        $settings = new ReservationSettings(deleteAfterDays: 2);

        self::assertSame('2027-01-01T12:00:00+00:00', $settings->keptSince(new \DateTimeImmutable('2027-01-03T12:00:00Z'))->format(\DATE_ATOM));
    }

    public function testRoomPlan(): void
    {
        $plan = RoomPlan::fromBody(['revision' => 0, 'rooms' => [['id' => self::OTHER_ID, 'name' => 'Main', 'active' => true, 'tables' => [self::TABLE]]]]);

        self::assertSame([self::OTHER_ID], $plan->roomIds());
        self::assertSame([self::ID], $plan->tableIds());
        self::assertSame([self::TABLE], $plan->rooms[0]['tables']);
        self::assertSame([], RoomPlan::fromBody(['revision' => 3, 'rooms' => []])->tableIds());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongRooms(): iterable
    {
        $body = static fn (array $room, array $table = []): array => ['revision' => 0, 'rooms' => [
            ['id' => self::OTHER_ID, 'name' => 'Main', 'active' => true, 'tables' => [[...self::TABLE, ...$table]], ...$room],
        ]];
        yield 'no revision' => [['rooms' => []], 'revision'];
        yield 'no rooms' => [['revision' => 0], 'rooms'];
        yield 'room without id' => [$body(['id' => null]), 'rooms[0].id'];
        yield 'room without a name' => [$body(['name' => '']), 'rooms[0].name'];
        yield 'largest below smallest' => [$body([], ['minPeople' => 3]), 'rooms[0].tables[0].maxPeople'];
        yield 'answer sent back unchanged' => [$body([], ['upcoming' => 0]), 'rooms[0].tables[0].*'];
        yield 'id used twice' => [$body(['id' => self::ID]), 'rooms'];
        yield 'too many tables' => [['revision' => 0, 'rooms' => array_map(static fn (int $room): array => [
            'id' => \sprintf('%032x', $room),
            'name' => 'Main',
            'active' => true,
            'tables' => array_map(static fn (int $table): array => [...self::TABLE, 'id' => \sprintf('%032x', 1000 * $room + $table)], range(1, 200)),
        ], [1, 2])], 'rooms'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrongRooms')]
    public function testWrongRooms(array $body, string $field): void
    {
        self::assertStringStartsWith($field . ' ', self::refused(static fn (): RoomPlan => RoomPlan::fromBody($body))->getMessage());
    }

    private static function refused(callable $work): ReservationRefused
    {
        try {
            $work();
        } catch (ReservationRefused $refused) {
            return $refused;
        }
        self::fail('must be refused');
    }
}
