<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Push\PushKind;
use ShopBite\Reservation\Push\PushMessageDue;
use ShopBite\Reservation\Step;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Walks the tables in PushPlan over time, from the tap of the staff to the phone of the guest. Every
 * visit here is on Saturday 2027-01-09 at 19:00 and was asked for on the Tuesday before at 12:00,
 * unless a case says something else.
 */
#[CoversNamespace('ShopBite\Reservation\Push')]
#[UsesNamespace('ShopBite')]
class PushWalkTest extends TestCase
{
    private const string TOLD = '2027-01-05 12:00 confirmed for 2027-01-09 19:00';
    private const string CANCELLED = '2027-01-05 12:00 cancelled for 2027-01-09 19:00';
    private const string DAY = '2027-01-08 19:00 reminder24 for 2027-01-09 19:00';
    private const string HOURS = '2027-01-09 17:00 reminder2 for 2027-01-09 19:00';
    private const string AFTER = '2027-01-10 12:00';

    /**
     * @return iterable<string, array{\Closure(TableForOne): void, list<string>, 2?: string, 3?: string}> events, what the phone gets, start, now
     */
    public static function walks(): iterable
    {
        $confirm = static fn (TableForOne $table): bool => $table->staff(Step::Confirm);

        yield 'confirmed' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'declined' => [static function (TableForOne $table): void {
            $table->staff(Step::Decline);
        }, ['2027-01-05 12:00 declined for 2027-01-09 19:00']];
        yield 'nobody answers' => [static function (): void {
        }, []];
        yield 'confirmed late, after it has expired' => [static function (TableForOne $table) use ($confirm): void {
            $table->until('2027-01-06 12:00');
            $confirm($table);
        }, ['2027-01-06 12:00 confirmed for 2027-01-09 19:00', self::DAY, self::HOURS]];
        yield 'confirmed less than 24 hours ahead' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
        }, ['2027-01-09 12:00 confirmed for 2027-01-09 19:00', self::HOURS], '2027-01-09 19:00', '2027-01-09 12:00'];
        yield 'confirmed less than 2 hours ahead' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
        }, ['2027-01-09 17:30 confirmed for 2027-01-09 19:00'], '2027-01-09 19:00', '2027-01-09 17:30'];

        yield 'moved after it was confirmed' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-06 12:00');
            $table->staff(Step::Move, '2027-01-10 18:00');
        }, [self::TOLD, '2027-01-06 12:00 moved for 2027-01-10 18:00', '2027-01-09 18:00 reminder24 for 2027-01-10 18:00', '2027-01-10 16:00 reminder2 for 2027-01-10 18:00'], '2027-01-09 19:00', '2027-01-05 12:00', '2027-01-11 12:00'];
        yield 'moved after the first reminder' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 20:00');
            $table->staff(Step::Move, '2027-01-09 20:30');
        }, [self::TOLD, self::DAY, '2027-01-08 20:00 moved for 2027-01-09 20:30', '2027-01-08 20:30 reminder24 for 2027-01-09 20:30', '2027-01-09 18:30 reminder2 for 2027-01-09 20:30']];
        yield 'moved to less than 2 hours from now' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-09 12:00');
            $table->staff(Step::Move, '2027-01-09 13:00');
        }, [self::TOLD, self::DAY, '2027-01-09 12:00 moved for 2027-01-09 13:00']];
        yield 'moved and back: the reminder that is out is not said again' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 20:00');
            $table->staff(Step::Move, '2027-01-12 19:00');
            $table->staff(Step::Move, '2027-01-09 19:00');
        }, [self::TOLD, self::DAY, '2027-01-08 20:00 moved for 2027-01-12 19:00', '2027-01-08 20:00 moved for 2027-01-09 19:00', self::HOURS]];
        yield 'moved before it is confirmed' => [static function (TableForOne $table) use ($confirm): void {
            $table->staff(Step::Move, '2027-01-09 20:00');
            $confirm($table);
        }, ['2027-01-05 12:00 moved for 2027-01-09 20:00', '2027-01-05 12:00 confirmed for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'another time as a change' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Change, '2027-01-09 20:00', ['people' => 3]);
        }, [self::TOLD, '2027-01-05 12:00 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'another name, more people' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Change, null, ['people' => 3, 'name' => 'Anna Beispiel']);
        }, [self::TOLD, self::DAY, self::HOURS]];

        yield 'the guest cancels' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 20:00');
            $table->cancelAsGuest();
        }, [self::TOLD, self::DAY]];
        yield 'the staff cancels' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
        }, [self::TOLD, self::CANCELLED]];
        yield 'a request cannot be cancelled by the staff' => [static function (TableForOne $table): void {
            self::assertFalse($table->staff(Step::Cancel));
            $table->until('2027-01-06 12:00');
            self::assertFalse($table->staff(Step::Cancel));
        }, []];
        yield 'cancelled after the visit has begun' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-09 19:00');
            self::assertTrue($table->staff(Step::Cancel));
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'cancelled before the visit, and restored after it has begun' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-09 18:55');
            $table->staff(Step::Cancel);
            $table->until('2027-01-09 19:00');
            self::assertTrue($table->staff(Step::Restore));
        }, [self::TOLD, self::DAY, self::HOURS, '2027-01-09 18:55 cancelled for 2027-01-09 19:00']];
        yield 'cancelled while the worker stands still until the visit' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Cancel);
            $table->until('2027-01-09 19:00');
            $table->startWorker();
        }, [self::TOLD]];
        yield 'an administrator cancels with the route of Shopware, the staff restores' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->administratorSets('cancelled');
            $table->until('2027-01-06 12:00');
            $table->staff(Step::Restore);
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'an administrator restores before it is out, the staff cancels again: once' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Cancel);
            $table->administratorSets('confirmed');
            $table->staff(Step::Cancel);
            $table->startWorker();
        }, [self::TOLD, self::CANCELLED]];

        // Restored: the guest hears what is missing, by the table "known" in PushPlan.
        yield 'cancelled and restored before it is out' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->startWorker();
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'confirmed, cancelled and restored before any is out' => [static function (TableForOne $table) use ($confirm): void {
            $table->stopWorker();
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->startWorker();
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'moved as a request, then confirmed, cancelled and restored before that is out' => [static function (TableForOne $table) use ($confirm): void {
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->stopWorker();
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->startWorker();
        }, ['2027-01-05 12:00 moved for 2027-01-09 20:00', '2027-01-05 12:00 confirmed for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'cancelled and restored twice' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            foreach (['2027-01-06', '2027-01-07'] as $day) {
                $table->until($day . ' 12:00');
                $table->staff(Step::Cancel);
                $table->until($day . ' 13:00');
                $table->staff(Step::Restore);
            }
        }, [
            self::TOLD,
            '2027-01-06 12:00 cancelled for 2027-01-09 19:00', '2027-01-06 13:00 confirmed for 2027-01-09 19:00',
            '2027-01-07 12:00 cancelled for 2027-01-09 19:00', '2027-01-07 13:00 confirmed for 2027-01-09 19:00',
            self::DAY, self::HOURS,
        ]];
        yield 'cancelled and restored twice before any is out' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            foreach ([Step::Cancel, Step::Restore, Step::Cancel, Step::Restore] as $step) {
                $table->staff($step);
            }
            $table->startWorker();
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'cancelled, and restored and cancelled again before that is out: the guest knows' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->stopWorker();
            $table->staff(Step::Restore);
            $table->staff(Step::Cancel);
            $table->startWorker();
        }, [self::TOLD, self::CANCELLED]];
        yield 'the same, and restored once more' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->stopWorker();
            foreach ([Step::Restore, Step::Cancel, Step::Restore] as $step) {
                $table->staff($step);
            }
            $table->startWorker();
        }, [self::TOLD, self::CANCELLED, self::TOLD, self::DAY, self::HOURS]];
        yield 'moved and cancelled before either is out' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Cancel);
            $table->startWorker();
        }, [self::TOLD, '2027-01-05 12:00 cancelled for 2027-01-09 20:00']];
        yield 'moved, cancelled and restored before any is out: the guest knows only the old time' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->startWorker();
        }, [self::TOLD, '2027-01-05 12:00 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'moved, cancelled and told, restored' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Cancel);
            $table->startWorker();
            $table->staff(Step::Restore);
        }, [self::TOLD, '2027-01-05 12:00 cancelled for 2027-01-09 20:00', '2027-01-05 12:00 confirmed for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'restored and moved before it is out: both, with the new time' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->stopWorker();
            $table->staff(Step::Restore);
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->startWorker();
        }, [self::TOLD, self::CANCELLED, '2027-01-05 12:00 confirmed for 2027-01-09 20:00', '2027-01-05 12:00 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'the guest cancels, the staff restores: they are expected again' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->cancelAsGuest();
            $table->until('2027-01-06 12:00');
            $table->staff(Step::Restore);
        }, [self::TOLD, '2027-01-06 12:00 confirmed for 2027-01-09 19:00', self::DAY, self::HOURS]];
        yield 'the guest cancels, the staff restores and cancels before that is out: nothing is new' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->cancelAsGuest();
            $table->stopWorker();
            $table->staff(Step::Restore);
            $table->staff(Step::Cancel);
            $table->startWorker();
        }, [self::TOLD]];
        yield 'the staff cancels, restores, and the guest cancels' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->cancelAsGuest();
        }, [self::TOLD, self::CANCELLED, self::TOLD]];
        yield 'cancelled and restored in between' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->until('2027-01-07 12:00');
            $table->staff(Step::Restore);
        }, [self::TOLD, self::CANCELLED, '2027-01-07 12:00 confirmed for 2027-01-09 19:00', self::DAY, self::HOURS]];
        yield 'cancelled over the moment of the first reminder' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->until('2027-01-08 19:10');
            $table->staff(Step::Restore);
        }, [self::TOLD, self::CANCELLED, '2027-01-08 19:10 confirmed for 2027-01-09 19:00', self::HOURS]];
        yield 'a request the guest has cancelled is restored' => [static function (TableForOne $table): void {
            $table->cancelAsGuest();
            $table->staff(Step::Restore);
        }, [self::TOLD, self::DAY, self::HOURS]];
        yield 'seated before the second reminder' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-09 16:30');
            $table->staff(Step::Seat);
        }, [self::TOLD, self::DAY]];

        yield 'the worker stands still over the first reminder' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 12:00');
            $table->stopWorker();
            $table->until('2027-01-08 19:35');
            $table->startWorker();
        }, [self::TOLD, self::HOURS]];
        yield 'the worker is back within half an hour' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 12:00');
            $table->stopWorker();
            $table->until('2027-01-08 19:20');
            $table->startWorker();
        }, [self::TOLD, '2027-01-08 19:20 reminder24 for 2027-01-09 19:00', self::HOURS]];
        yield 'the worker is back after the visit' => [static function (TableForOne $table) use ($confirm): void {
            $table->stopWorker();
            $confirm($table);
            $table->until('2027-01-09 19:00');
            $table->startWorker();
        }, []];
        yield 'an answer waits for the worker' => [static function (TableForOne $table) use ($confirm): void {
            $table->stopWorker();
            $confirm($table);
            $table->until('2027-01-06 12:00');
            $table->startWorker();
        }, ['2027-01-06 12:00 confirmed for 2027-01-09 19:00', self::DAY, self::HOURS]];
        yield 'confirmed and cancelled while the worker stands still' => [static function (TableForOne $table) use ($confirm): void {
            $table->stopWorker();
            $confirm($table);
            $table->staff(Step::Cancel);
            $table->startWorker();
        }, [self::CANCELLED]];
        yield 'moved twice while the worker stands still' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Move, '2027-01-09 20:30');
            $table->startWorker();
        }, [self::TOLD, '2027-01-05 12:00 moved for 2027-01-09 20:30', '2027-01-08 20:30 reminder24 for 2027-01-09 20:30', '2027-01-09 18:30 reminder2 for 2027-01-09 20:30']];
        yield 'moved, back and again while the worker stands still' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->stopWorker();
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Move, '2027-01-09 19:00');
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->startWorker();
        }, [self::TOLD, '2027-01-05 12:00 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'moved while the reminder waits' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 12:00');
            $table->stopWorker();
            $table->until('2027-01-08 19:10');
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->startWorker();
        }, [self::TOLD, '2027-01-08 19:10 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'the queue has lost it' => [static function (TableForOne $table) use ($confirm): void {
            $table->isQueueThere = false;
            self::assertTrue($confirm($table));
            $table->isQueueThere = true;
        }, ['2027-01-05 12:05 confirmed for 2027-01-09 19:00', self::DAY, self::HOURS]];

        // What the push service keeps, by the table "waiting" in PushPlan.
        yield 'the phone is off from the answer until after the first reminder' => [static function (TableForOne $table) use ($confirm): void {
            $table->isPhoneOff = true;
            $confirm($table);
            $table->until('2027-01-08 20:00');
            $table->switchPhoneOn();
        }, ['2027-01-08 20:00 confirmed for 2027-01-09 19:00', self::HOURS]];
        yield 'the phone is on again while the reminder is right' => [static function (TableForOne $table) use ($confirm): void {
            $table->isPhoneOff = true;
            $confirm($table);
            $table->until('2027-01-08 19:10');
            $table->switchPhoneOn();
        }, ['2027-01-08 19:10 confirmed for 2027-01-09 19:00', '2027-01-08 19:10 reminder24 for 2027-01-09 19:00', self::HOURS]];
        yield 'moved while the phone is off, and a reminder after it' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->isPhoneOff = true;
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->until('2027-01-09 19:00');
            $table->switchPhoneOn();
        }, [self::TOLD, '2027-01-09 19:00 moved for 2027-01-09 20:00']];
        yield 'confirmed and moved while the phone is off' => [static function (TableForOne $table) use ($confirm): void {
            $table->isPhoneOff = true;
            $confirm($table);
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->until('2027-01-06 12:00');
            $table->switchPhoneOn();
        }, ['2027-01-06 12:00 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'moved and confirmed while the phone is off' => [static function (TableForOne $table) use ($confirm): void {
            $table->isPhoneOff = true;
            $table->staff(Step::Move, '2027-01-09 20:00');
            $confirm($table);
            $table->until('2027-01-06 12:00');
            $table->switchPhoneOn();
        }, ['2027-01-06 12:00 confirmed for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];
        yield 'confirmed and cancelled while the phone is off' => [static function (TableForOne $table) use ($confirm): void {
            $table->isPhoneOff = true;
            $confirm($table);
            $table->until('2027-01-06 12:00');
            $table->staff(Step::Cancel);
            $table->until('2027-01-07 12:00');
            $table->switchPhoneOn();
        }, ['2027-01-07 12:00 cancelled for 2027-01-09 19:00']];
        yield 'moved and cancelled while the phone is off' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->isPhoneOff = true;
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Cancel);
            $table->until('2027-01-06 12:00');
            $table->switchPhoneOn();
        }, [self::TOLD, '2027-01-06 12:00 cancelled for 2027-01-09 20:00']];
        yield 'cancelled and restored while the phone is off' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->isPhoneOff = true;
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->until('2027-01-06 12:00');
            $table->switchPhoneOn();
        }, [self::TOLD, '2027-01-06 12:00 confirmed for 2027-01-09 19:00', self::DAY, self::HOURS]];
        yield 'moved to an earlier time and not heard before it: nothing is left with the old one' => [static function (TableForOne $table) use ($confirm): void {
            $table->isPhoneOff = true;
            $confirm($table);
            $table->staff(Step::Move, '2027-01-09 18:00');
            $table->until('2027-01-09 18:30');
            $table->switchPhoneOn();
        }, []];
        yield 'moved while the phone is off and the old reminder waits: the move comes last' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 18:50');
            $table->isPhoneOff = true;
            $table->until('2027-01-08 19:10');
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->until('2027-01-08 19:20');
            $table->switchPhoneOn();
        }, [self::TOLD, '2027-01-08 19:20 reminder24 for 2027-01-09 19:00', '2027-01-08 19:20 moved for 2027-01-09 20:00', '2027-01-08 20:00 reminder24 for 2027-01-09 20:00', '2027-01-09 18:00 reminder2 for 2027-01-09 20:00']];

        yield 'subscribed again between the moment of a reminder and the task' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 18:58');
            $table->stopWorker();
            $table->until('2027-01-08 19:02');
            $table->subscribe(language: 'en');
            $table->startWorker();
        }, [self::TOLD, '2027-01-08 19:02 reminder24 for 2027-01-09 19:00', '2027-01-09 17:02 reminder2 for 2027-01-09 19:00']];
        yield 'cancelled and restored between the moment of a reminder and the task' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->until('2027-01-08 18:58');
            $table->stopWorker();
            $table->until('2027-01-08 19:02');
            $table->staff(Step::Cancel);
            $table->staff(Step::Restore);
            $table->startWorker();
        }, [self::TOLD, '2027-01-08 19:02 reminder24 for 2027-01-09 19:00', '2027-01-09 17:02 reminder2 for 2027-01-09 19:00']];

        yield 'the guest switches it off' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            self::assertTrue($table->isSubscribed());
            $table->unsubscribe();
            self::assertFalse($table->isSubscribed());
        }, [self::TOLD]];
        yield 'the restaurant switches it off for a while' => [static function (TableForOne $table) use ($confirm): void {
            $confirm($table);
            $table->set(['push' => false]);
            $table->until('2027-01-08 20:00');
            $table->set(['push' => true]);
        }, [self::TOLD]];
        yield 'confirmed while it is switched off' => [static function (TableForOne $table) use ($confirm): void {
            $table->set(['push' => false]);
            $confirm($table);
        }, []];
    }

    /**
     * @param \Closure(TableForOne): void $events
     * @param list<string>                $heard
     */
    #[DataProvider('walks')]
    public function testWalk(\Closure $events, array $heard, string $startsAt = '2027-01-09 19:00', string $now = '2027-01-05 12:00', string $end = self::AFTER): void
    {
        $table = $this->table($startsAt, $now);
        $events($table);
        $table->until($end);

        self::assertSame($heard, $table->heard());
        $this->assertNothingIsInTheWayOfTheStaff($table);
        $table->set(['push' => true]);
        $table->until(new \DateTimeImmutable($end)->modify('+10 minutes')->format('Y-m-d H:i'));
        self::assertSame([0, 0], [$table->count('subscription'), $table->count('message')], 'Deleted after the visit.');
        self::assertSame([], array_filter($table->log, static fn (string $line): bool => str_contains($line, 'fcm.googleapis.com/')));
    }

    /**
     * Every order of four events, each in another moment of the time that is left and with the worker
     * running, stopped, or back late: of a request, and of a table that is confirmed, with the guest who
     * cancels too. Whatever happens, each message that arrives is right when it arrives, and in the end
     * the guest knows how the table stands.
     */
    public function testEveryOrderOfEvents(): void
    {
        $confirm = static fn (TableForOne $table): bool => $table->staff(Step::Confirm);
        $events = [
            'move' => static fn (TableForOne $table): bool => $table->staff(Step::Move, $table->stored()['startsAt'] === '2027-01-09 20:00' ? '2027-01-09 19:00' : '2027-01-09 20:00'),
            'cancel' => static fn (TableForOne $table): bool => $table->staff(Step::Cancel),
            'restore' => static fn (TableForOne $table): bool => $table->staff(Step::Restore),
            'stop or start' => static function (TableForOne $table): void {
                $table->isWorkerRunning ? $table->stopWorker() : $table->startWorker();
            },
        ];
        $arrived = [
            ...$this->arrivedInEveryOrder(['confirm' => $confirm, 'decline' => static fn (TableForOne $table): bool => $table->staff(Step::Decline), ...$events]),
            ...$this->arrivedInEveryOrder([...$events, 'the guest cancels' => static fn (TableForOne $table): bool => $table->cancelAsGuest()], $confirm),
        ];
        ksort($arrived);

        self::assertSame(['cancelled', 'confirmed', 'declined', 'moved', 'reminder2', 'reminder24'], array_keys($arrived));
    }

    /**
     * @param array<string, \Closure(TableForOne): mixed> $events
     * @param (\Closure(TableForOne): mixed)|null         $before what comes before all of them
     *
     * @return array<string, true> the kinds of the messages
     */
    private function arrivedInEveryOrder(array $events, ?\Closure $before = null): array
    {
        $moments = ['2027-01-08 18:50', '2027-01-08 19:10', '2027-01-09 16:50', '2027-01-09 17:20'];
        $orders = [[]];
        foreach ($moments as $_) {
            $longer = [];
            foreach ($orders as $order) {
                foreach (array_keys($events) as $name) {
                    $longer[] = [...$order, $name];
                }
            }
            $orders = $longer;
        }
        $arrived = [];
        foreach ($orders as $order) {
            $table = $this->table('2027-01-09 19:00', '2027-01-08 18:40');
            $table->pushService = function () use ($table): MockResponse {
                $table->seen[] = $table->stored();

                return new MockResponse('', ['http_code' => 201]);
            };
            if ($before !== null) {
                $before($table);
            }
            foreach ($order as $index => $name) {
                if ($index === 2) {
                    // The night, in which nothing is due, without the scheduled task.
                    $table->until('2027-01-08 20:35');
                    $table->clock->modify('2027-01-09 16:30');
                }
                $table->until($moments[$index]);
                $events[$name]($table);
            }
            $table->until('2027-01-09 17:40');
            $table->startWorker();
            $table->until('2027-01-09 20:05');
            $this->assertNothingIsInTheWayOfTheStaff($table);
            $this->assertEveryMessageWasRight($table, implode(', ', $order));
            $this->assertTheGuestKnows($table, implode(', ', $order));
            foreach ($table->got as $message) {
                $arrived[$message['kind']] = true;
            }
        }

        return $arrived;
    }

    /**
     * A worker that writes without the lock between two statements of a step makes the step fail
     * (MariaDB error 1020, a deadlock), and the queue must not hear of what can still be rolled back.
     */
    private function assertNothingIsInTheWayOfTheStaff(TableForOne $table): void
    {
        self::assertSame([[], []], [$table->connection->unlocked, $table->early]);
    }

    private function assertEveryMessageWasRight(TableForOne $table, string $events): void
    {
        $known = [];
        foreach ($table->got as $index => $message) {
            $stored = $table->seen[$index];
            $start = $message['date'] . ' ' . $message['time'];
            self::assertSame($stored['startsAt'], $start, $events . ': an old time');
            self::assertLessThan($start, $message['at'], $events . ': after the beginning');
            self::assertSame(['confirmed' => 'confirmed', 'declined' => 'declined', 'moved' => $message['state'], 'cancelled' => 'cancelled', 'reminder24' => 'confirmed', 'reminder2' => 'confirmed'][$message['kind']], $stored['state'], $events);
            self::assertSame($stored['state'], $message['state'], $events);
            if ($message['kind'] === 'cancelled') {
                self::assertSame('staff', $stored['cancelledBy'], $events);
            }
            $due = match ($message['kind']) {
                'reminder24' => '-24 hours',
                'reminder2' => '-2 hours',
                default => null,
            };
            if ($due !== null) {
                $late = new \DateTimeImmutable($message['at'])->getTimestamp() - new \DateTimeImmutable($start)->modify($due)->getTimestamp();
                self::assertTrue($late >= 0 && $late < 1800, $events . ': ' . $message['kind'] . ' at ' . $message['at']);
            }
            // Moved there and back again: both are news. So is a table that stands again, and one that does not.
            if ($due !== null) {
                $known[] = $message['kind'] . $start;
            }
        }
        self::assertSame($known, array_values(array_unique($known)), $events . ': a reminder twice');
        $answers = $this->whatTheGuestKnew($table);
        foreach ($answers as $index => $answer) {
            self::assertFalse($index > 0 && $answer === $answers[$index - 1] && !str_starts_with($answer, 'moved') && $answer !== 'cancelled by the guest', $events . ': ' . $answer . ' twice');
        }
    }

    /**
     * @return list<string> kind and time of each answer, and where the guest cancelled
     */
    private function whatTheGuestKnew(TableForOne $table): array
    {
        $known = [];
        foreach ([...$table->got, null] as $index => $message) {
            foreach (array_keys($table->guestCancelledAfter, $index, true) as $_) {
                $known[] = 'cancelled by the guest';
            }
            if ($message !== null && !str_starts_with($message['kind'], 'reminder')) {
                $known[] = $message['kind'] . ' ' . $message['date'] . ' ' . $message['time'];
            }
        }

        return $known;
    }

    private function assertTheGuestKnows(TableForOne $table, string $events): void
    {
        $stored = $table->stored();
        $known = $this->whatTheGuestKnew($table);
        $last = end($known) ?: '';
        match ($stored['state']) {
            'confirmed' => self::assertContains($last, ['confirmed ' . $stored['startsAt'], 'moved ' . $stored['startsAt']], $events . ': expected'),
            'declined', 'cancelled' => self::assertStringStartsWith($stored['state'], $last, $events . ': not expected'),
            default => null,
        };
    }

    public function testTwoWorkersSendItOnce(): void
    {
        $table = $this->table();
        $table->stopWorker();
        $table->staff(Step::Confirm);
        [[$id]] = $table->queue;
        $asked = 0;
        $table->pushService = static function () use ($table, $id, &$asked): MockResponse {
            // The other worker, while this one waits for the push service.
            ++$asked < 5 && ($table->worker)(new PushMessageDue($id));

            return new MockResponse('', ['http_code' => 201]);
        };
        ($table->worker)(new PushMessageDue($id));
        ($table->worker)(new PushMessageDue($id));

        self::assertSame([self::TOLD], $table->heard());
        self::assertSame(1, $asked);
    }

    public function testWhatIsInTheMessage(): void
    {
        $table = $this->table();
        $table->subscribe(language: 'en');
        $table->staff(Step::Confirm);

        self::assertSame([
            'at' => '2027-01-05 12:00',
            'version' => 1,
            'kind' => 'confirmed',
            'state' => 'confirmed',
            'date' => '2027-01-09',
            'time' => '19:00',
            'language' => 'en',
            'reference' => $table->subscribe()['reference'],
            'sentAt' => 1000 * new \DateTimeImmutable('2027-01-05 12:00 Europe/Berlin')->getTimestamp(),
        ], $table->got[0]);
    }

    public function testWhatIsInTheMessageOfACancelledTable(): void
    {
        $table = $this->table();
        $table->staff(Step::Confirm);
        $table->staff(Step::Cancel);

        self::assertSame([
            'at' => '2027-01-05 12:00',
            'version' => 1,
            'kind' => 'cancelled',
            'state' => 'cancelled',
            'date' => '2027-01-09',
            'time' => '19:00',
            'language' => 'de',
            'reference' => $table->got[0]['reference'],
            'sentAt' => 1000 * new \DateTimeImmutable('2027-01-05 12:00 Europe/Berlin')->getTimestamp(),
        ], $table->got[1]);
    }

    /**
     * Mozilla sends a message to Firefox on Android through Google. Its service makes a JSON of it with
     * the body in base64, and refuses one of more than 4096 bytes with 413 (autopush-rs,
     * routers/fcm/client.rs and routers/common.rs). Its documentation promises 2744 bytes of body. The
     * others take 4096 and more.
     */
    public function testEveryMessageHasTheSameLengthAndFitsEveryPushService(): void
    {
        $lengths = [];
        foreach (['de', 'en'] as $language) {
            $declined = $this->table();
            $declined->subscribe(language: $language);
            $declined->staff(Step::Decline);
            $table = $this->table();
            $table->subscribe(language: $language);
            $table->staff(Step::Move, '2027-01-09 20:00');
            $table->staff(Step::Confirm);
            $table->until('2027-01-09 19:00');
            $table->staff(Step::Cancel);
            $lengths += $declined->lengths + $table->lengths;
        }

        self::assertCount(2 * \count(PushKind::cases()), $lengths, implode(', ', array_keys($lengths)));
        self::assertCount(1, array_unique($lengths), json_encode($lengths) ?: '');
        $length = max($lengths);
        $forGoogle = json_encode(['chid' => '00000000-0000-0000-0000-000000000000', 'body' => Phone::base64url(str_repeat('x', $length)), 'con' => 'aes128gcm']);
        self::assertLessThanOrEqual(4096, \strlen((string) $forGoogle));
        self::assertLessThanOrEqual(2744, $length);
    }

    /**
     * Each device by what it has heard itself.
     */
    public function testTwoDevicesOfOneGuest(): void
    {
        $table = $this->table();
        $table->staff(Step::Confirm);
        $table->staff(Step::Cancel);
        $table->stopWorker();
        $table->staff(Step::Restore);
        $table->subscribe(new Phone('https://web.push.apple.com/other'));
        $table->staff(Step::Cancel);
        $table->startWorker();

        self::assertSame(['confirmed', 'cancelled'], array_column($table->got, 'kind'));
        self::assertSame(['cancelled'], array_column($table->gotByOthers, 'kind'));
    }

    /**
     * The push service asks to wait for `cancelled`, and the staff restores meanwhile.
     */
    public function testACancellationThatWaitsIsTakenBack(): void
    {
        $table = $this->table();
        $table->staff(Step::Confirm);
        $works = $table->pushService;
        $asked = 0;
        $table->pushService = static function () use (&$asked): MockResponse {
            ++$asked;

            return new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '600']]);
        };
        $table->staff(Step::Cancel);
        self::assertSame(1, $asked);
        $table->pushService = $works;
        $table->staff(Step::Restore);
        $table->until('2027-01-08 18:00');

        self::assertSame([self::TOLD], $table->heard());
    }

    /**
     * The push service lets `confirmed` wait after a restore, and the reminder is there first.
     */
    public function testAReminderSaysThatTheTableStands(): void
    {
        $table = $this->table();
        $table->staff(Step::Confirm);
        $table->staff(Step::Cancel);
        $table->until('2027-01-08 18:55');
        $works = $table->pushService;
        $table->pushService = static fn (): MockResponse => new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '1800']]);
        $table->staff(Step::Restore);
        $table->pushService = $works;
        $table->until('2027-01-08 19:10');
        $table->staff(Step::Cancel);

        self::assertSame(['confirmed', 'cancelled', 'reminder24', 'cancelled'], array_column($table->got, 'kind'));
    }

    /**
     * It said the new time, though it was planned for the old one: that is what the guest knows.
     */
    public function testWhatTheGuestKnowsIsWhatTheMessageSaid(): void
    {
        $table = $this->table();
        $table->stopWorker();
        $table->staff(Step::Confirm);
        $table->staff(Step::Move, '2027-01-09 20:00');
        $works = $table->pushService;
        $asked = 0;
        $table->pushService = static function () use ($works, &$asked): MockResponse {
            return ++$asked === 1 ? $works() : new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '600']]);
        };
        // `confirmed` arrives and says 20:00, `moved` has to wait.
        $table->startWorker();
        $table->pushService = $works;
        $table->stopWorker();
        $table->staff(Step::Move, '2027-01-09 19:00');
        $table->staff(Step::Cancel);
        $table->staff(Step::Restore);
        $table->startWorker();

        self::assertSame('2027-01-05 12:00 confirmed for 2027-01-09 20:00', $table->heard()[0]);
        self::assertSame('2027-01-05 12:00 moved for 2027-01-09 19:00', array_last($table->heard()));
    }

    public function testSubscribedAfterTheAnswerOnlyTheRemindersCome(): void
    {
        $table = $this->table(isSubscribed: false);
        $table->staff(Step::Confirm);
        $table->until('2027-01-06 12:00');
        $table->subscribe();
        // And not with a restore either: the guest knows, unless they were told of the cancellation.
        $table->stopWorker();
        $table->staff(Step::Cancel);
        $table->staff(Step::Restore);
        $table->startWorker();
        $table->until(self::AFTER);

        self::assertSame([self::DAY, self::HOURS], $table->heard());
    }

    /**
     * @return iterable<string, array{int, array<string, string>, list<string>, bool, 4?: string}> status, headers, moments at which it was asked, whether the device stays, level of the log
     */
    public static function answers(): iterable
    {
        yield 'gone' => [410, [], ['12:00'], false];
        yield 'not found' => [404, [], ['12:00'], false];
        yield 'an error' => [500, [], ['12:00'], true];
        // The next message would fare no better, so somebody has to look.
        yield 'not understood' => [400, [], ['12:00'], true, 'error'];
        yield 'a signature it does not take' => [401, [], ['12:00'], true, 'error'];
        yield 'refused' => [403, [], ['12:00'], true, 'error'];
        yield 'too large' => [413, [], ['12:00'], true, 'error'];
        yield 'down without a word' => [503, [], ['12:00'], true];
        // Every minute, at the next look of the queue or of the scheduled task (12:05).
        yield 'too many' => [429, [], ['12:00', '12:02', '12:04', '12:05', '12:06'], true];
        yield 'wait two minutes' => [503, ['Retry-After' => '119'], ['12:00', '12:02', '12:04', '12:06', '12:08'], true];
        // Longer than the queue waits: the scheduled task.
        yield 'wait half an hour' => [429, ['Retry-After' => '1800'], ['12:00', '12:30', '13:00', '13:30', '14:00'], true];
        yield 'wait until after the visit' => [429, ['Retry-After' => '9999999'], ['12:00'], true];
    }

    /**
     * @param array<string, string> $headers
     * @param list<string>          $moments
     */
    #[DataProvider('answers')]
    public function testThePushServiceSaysNo(int $status, array $headers, array $moments, bool $isKept, string $level = 'warning'): void
    {
        $table = $this->table();
        $asked = [];
        $table->pushService = static function () use ($table, $status, $headers, &$asked): MockResponse {
            $asked[] = $table->local('H:i');

            return new MockResponse('', ['http_code' => $status, 'response_headers' => $headers]);
        };
        self::assertTrue($table->staff(Step::Confirm));
        $table->until('2027-01-06 12:00');

        self::assertSame($moments, $asked);
        $this->assertNothingIsInTheWayOfTheStaff($table);
        self::assertSame($isKept, $table->isSubscribed());
        self::assertSame($isKept ? [$level] : [], array_map(static fn (string $line): string => explode(' ', $line)[0], $table->log));
        self::assertStringNotContainsString($table->phone->endpoint, str_replace('\/', '/', implode('', $table->log)));
    }

    public function testWithoutAConnectionItIsTriedAgainAFewTimes(): void
    {
        $table = $this->table();
        $asked = [];
        $table->pushService = static function () use ($table, &$asked): never {
            $asked[] = $table->local('H:i');

            throw new TransportException('Could not resolve host: ' . $table->phone->endpoint);
        };
        $table->staff(Step::Confirm);
        $table->until('2027-01-06 12:00');

        // After one minute, five, fifteen and an hour, each at the next look of the queue or the task.
        self::assertSame(['12:00', '12:02', '12:08', '12:24', '13:24'], $asked);
        self::assertTrue($table->isSubscribed());
        self::assertCount(1, $table->log);
        self::assertStringNotContainsString('fcm.googleapis.com/', str_replace('\/', '/', implode('', $table->log)));
    }

    public function testAfterAnInterruptionTheAnswerArrivesOnce(): void
    {
        $table = $this->table();
        $works = $table->pushService;
        $table->pushService = static fn (): never => throw new TransportException('Connection refused');
        $table->staff(Step::Confirm);
        $table->until('2027-01-05 12:10');
        $table->pushService = $works;
        $table->until('2027-01-06 12:00');

        self::assertSame(['2027-01-05 12:24 confirmed for 2027-01-09 19:00'], $table->heard());
    }

    /**
     * A step that holds the book is not disturbed: the worker finds it busy and leaves the message to
     * the scheduled task.
     */
    public function testWhileTheBookIsBusyNothingIsTaken(): void
    {
        $table = $this->table();
        $table->stopWorker();
        $table->staff(Step::Confirm);
        $table->connection->isBusy = true;
        $table->startWorker();
        self::assertSame([], $table->got);
        $table->connection->isBusy = false;
        $table->until('2027-01-05 12:06');

        self::assertSame(['2027-01-05 12:05 confirmed for 2027-01-09 19:00'], $table->heard());
    }

    public function testAReminderIsNotTriedAgainOnceItIsLate(): void
    {
        $table = $this->table();
        $table->staff(Step::Confirm);
        $asked = [];
        $table->pushService = static function () use ($table, &$asked): MockResponse {
            $asked[] = $table->local('m-d H:i');

            return new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '1200']]);
        };
        $table->until(self::AFTER);

        self::assertSame(['01-08 19:00', '01-08 19:20', '01-09 17:00', '01-09 17:20'], $asked);
    }

    public function testWithANewSecretNothingIsSentToTheOldSubscription(): void
    {
        $table = $this->table();
        $table->stopWorker();
        $table->staff(Step::Confirm);
        $table->connection->executeStatement("UPDATE shopbite_reservation_push_subscription SET key_fingerprint = 'of old'");
        self::assertFalse($table->isSubscribed());
        $table->startWorker();

        self::assertSame([[], 0], [$table->got, $table->count('subscription')]);
    }

    public function testSwitchedOffOrWithoutADeviceTheStepDoesNothingMore(): void
    {
        $off = $this->table(isSubscribed: false);
        $off->set(['push' => false]);
        $off->connection->statements = [];
        $off->staff(Step::Confirm);

        self::assertSame([], array_filter($off->connection->statements, static fn (string $sql): bool => str_contains($sql, 'push_')));
        self::assertSame([], $off->queue);
    }

    public function testFiveDevicesAtMostTheOldestGoes(): void
    {
        $table = $this->table();
        $phones = [];
        foreach (range(1, 5) as $number) {
            $table->clock->sleep(1);
            $phones[] = $phone = new Phone('https://web.push.apple.com/' . $number);
            $table->subscribe($phone);
        }

        self::assertSame(5, $table->count('subscription'));
        self::assertFalse($table->isSubscribed());
    }

    public function testTheSameDeviceAgainWritesNothing(): void
    {
        $table = $this->table();
        $table->connection->statements = [];
        $answer = $table->subscribe();

        self::assertTrue($answer['subscribed']);
        self::assertSame([], array_filter($table->connection->statements, static fn (string $sql): bool => preg_match('/^(INSERT|UPDATE|DELETE|SET)/', $sql) === 1));
        self::assertSame(['shopbite_reservation_push' => 1], $table->limits);
        // With other keys it is the same device.
        $table->subscribe(new Phone());
        self::assertSame([1, 2], [$table->count('subscription'), $table->limits['shopbite_reservation_push']]);
    }

    private function table(string $startsAt = '2027-01-09 19:00', string $now = '2027-01-05 12:00', bool $isSubscribed = true): TableForOne
    {
        return new TableForOne($this->createStub(...), $startsAt, $now, isSubscribed: $isSubscribed);
    }
}
