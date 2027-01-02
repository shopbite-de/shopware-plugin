<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Push\PushKind;
use ShopBite\Reservation\Push\PushPlan;

/**
 * The tables in PushPlan, row by row. What they lead to over time: PushWalkTest.
 */
#[CoversClass(PushPlan::class)]
class PushPlanTest extends TestCase
{
    /**
     * @param array<string, string> $expected
     */
    #[TestWith(['2027-01-09 19:00', '2027-01-05 12:00', ['reminder24' => '2027-01-08T19:00:00+01:00', 'reminder2' => '2027-01-09T17:00:00+01:00']], 'days ahead')]
    #[TestWith(['2027-01-09 19:00', '2027-01-08 19:00', ['reminder2' => '2027-01-09T17:00:00+01:00']], '24 hours ahead to the minute')]
    #[TestWith(['2027-01-09 19:00', '2027-01-09 16:59', ['reminder2' => '2027-01-09T17:00:00+01:00']], 'less than a day')]
    #[TestWith(['2027-01-09 19:00', '2027-01-09 17:00', []], 'two hours ahead to the minute')]
    #[TestWith(['2027-01-09 19:00', '2027-01-09 20:00', []], 'begun')]
    // The night to 2027-03-28 has 23 hours, the one to 2027-10-31 has 25.
    #[TestWith(['2027-03-28 12:00', '2027-03-20 12:00', ['reminder24' => '2027-03-27T12:00:00+01:00', 'reminder2' => '2027-03-28T10:00:00+02:00']], 'clocks go forward')]
    #[TestWith(['2027-10-31 12:00', '2027-10-20 12:00', ['reminder24' => '2027-10-30T12:00:00+02:00', 'reminder2' => '2027-10-31T10:00:00+01:00']], 'clocks go back')]
    #[TestWith(['2027-03-28 03:30', '2027-03-20 12:00', ['reminder24' => '2027-03-27T03:30:00+01:00', 'reminder2' => '2027-03-28T00:30:00+01:00']], 'two real hours over the missing one')]
    #[TestWith(['2027-10-31 03:30', '2027-10-20 12:00', ['reminder24' => '2027-10-30T03:30:00+02:00', 'reminder2' => '2027-10-31T02:30:00+02:00']], 'two real hours over the double one')]
    #[TestWith(['2027-03-29 02:30', '2027-03-20 12:00', ['reminder24' => '2027-03-28T03:30:00+02:00', 'reminder2' => '2027-03-29T00:30:00+02:00']], 'the day before has no such time')]
    public function testReminders(string $startsAt, string $now, array $expected): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $moments = [];
        foreach (PushPlan::reminders(new \DateTimeImmutable($startsAt, $zone)->setTimezone(new \DateTimeZone('UTC')), $zone, new \DateTimeImmutable($now, $zone)) as [$kind, $moment]) {
            $moments[$kind->value] = $moment->setTimezone($zone)->format(\DATE_ATOM);
        }

        self::assertSame($expected, $moments);
    }

    /**
     * @return iterable<string, array{PushKind, list<string>, bool}> kind, the states in which it is sent, whether also for another start
     */
    public static function rights(): iterable
    {
        yield 'confirmed' => [PushKind::Confirmed, ['confirmed'], true];
        yield 'declined' => [PushKind::Declined, ['declined'], true];
        yield 'moved' => [PushKind::Moved, ['requested', 'confirmed'], false];
        yield 'cancelled' => [PushKind::Cancelled, ['cancelled'], true];
        yield '24 hours' => [PushKind::ReminderDay, ['confirmed'], false];
        yield '2 hours' => [PushKind::ReminderHours, ['confirmed'], false];
    }

    /**
     * @param list<string> $states
     */
    #[DataProvider('rights')]
    public function testWhatIsSentWhenItIsDue(PushKind $kind, array $states, bool $isForEveryStart): void
    {
        $start = new \DateTimeImmutable('2027-01-09T18:00:00Z');
        $now = new \DateTimeImmutable('2027-01-09T16:00:00Z');
        $until = PushPlan::validUntil($kind, $now, $start);
        $sent = [];
        foreach (['requested', 'confirmed', 'declined', 'cancelled', 'expired', 'seated', 'no_show'] as $state) {
            if (PushPlan::isStillRight($kind, $start, $until, $state, $start, $now)) {
                $sent[] = $state;
            }
            self::assertFalse(PushPlan::isStillRight($kind, $start, $until, $state, $start, $start), 'begun');
        }

        self::assertSame($states, $sent);
        self::assertSame($isForEveryStart, PushPlan::isStillRight($kind, $start->modify('-1 day'), $until, $states[0], $start, $now));
    }

    #[TestWith([29, true])]
    #[TestWith([30, false])]
    public function testAReminderIsNotSentLate(int $minutes, bool $isSent): void
    {
        $start = new \DateTimeImmutable('2027-01-09T18:00:00Z');
        foreach ([[PushKind::ReminderDay, '-1 day'], [PushKind::ReminderHours, '-2 hours']] as [$kind, $before]) {
            $due = $start->modify($before);
            self::assertSame($isSent, PushPlan::isStillRight($kind, $start, PushPlan::validUntil($kind, $due, $start), 'confirmed', $start, $due->modify('+' . $minutes . ' minutes')));
        }
    }
}
