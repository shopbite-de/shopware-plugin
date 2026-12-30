<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\DiningTable;
use ShopBite\Reservation\Reservation;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Reservation\ReservationSteps;
use ShopBite\Reservation\Step;
use ShopBite\Reservation\StepDecision;
use ShopBite\Reservation\StepRequest;

/**
 * The table of states and events in the doc comment of ReservationSteps, cell by cell.
 */
#[CoversClass(ReservationSteps::class)]
#[UsesClass(Reservation::class)]
#[UsesClass(StepRequest::class)]
#[UsesClass(DiningTable::class)]
class ReservationStepsTest extends TestCase
{
    private const string START = '2027-01-02T19:00:00+01:00';
    private const string OTHER_TIME = '2027-01-02T20:00:00+01:00';
    private const string BEFORE = '2027-01-02T18:59:59+01:00';
    private const string DURING = '2027-01-02T19:00:00+01:00';
    /** The planned end. */
    private const string AFTER = '2027-01-02T21:00:00+01:00';

    /** The revision of the stored reservation. */
    private const int PRESENT = 5;

    /**
     * Column => step => decision for a request that saw the present revision.
     *
     * @return iterable<string, array{string, Step, StepDecision}>
     */
    public static function cells(): iterable
    {
        $apply = StepDecision::Apply;
        $same = StepDecision::Same;
        $no = StepDecision::NotPossible;
        $table = [
            //           confirmed, seated, freed, no_show, cancelled
            'cancel' => [$apply, $no, $no, $no, $same],
            'seat' => [$apply, $same, $same, $apply, $no],
            'no-show' => [$apply, $apply, $no, $same, $no],
            'free' => [$no, $apply, $same, $no, $no],
            'move' => [$apply, $no, $no, $no, $no],
            'change' => [$apply, $apply, $no, $no, $no],
            'restore' => [$no, $no, $no, $no, $apply],
            'resume' => [$no, $same, $apply, $no, $no],
        ];
        foreach ($table as $step => $cells) {
            foreach (['confirmed', 'seated', 'freed', 'no_show', 'cancelled'] as $index => $column) {
                yield $step . ' when ' . $column => [$column, Step::from($step), $cells[$index]];
            }
        }
    }

    #[DataProvider('cells')]
    public function testTable(string $column, Step $step, StepDecision $expected): void
    {
        $request = match ($step) {
            Step::Move => self::move(self::OTHER_TIME),
            Step::Change => self::change(['people' => 5]),
            default => new StepRequest($step, self::PRESENT),
        };

        self::assertSame($expected, $this->decide(self::reservation($column), $request));
    }

    /**
     * One thing that differs from the stored reservation, next to others that do not.
     *
     * @return iterable<string, array{array{people?: int, name?: string, phone?: ?string, note?: ?string}}>
     */
    public static function details(): iterable
    {
        yield 'people' => [['people' => 5]];
        yield 'name' => [['people' => 4, 'name' => 'Anna Beispiel']];
        yield 'phone' => [['name' => 'Anna Muster', 'phone' => '123']];
        // The same number, but another text.
        yield 'phone with a zero' => [['phone' => '0123.0']];
        yield 'phone removed' => [['phone' => null]];
        yield 'note' => [['phone' => '0123', 'note' => 'Child seat']];
    }

    /**
     * @param array{people?: int, name?: string, phone?: ?string, note?: ?string} $details
     */
    #[DataProvider('details')]
    public function testEachDetailIsAChange(array $details): void
    {
        foreach (['confirmed', 'seated'] as $column) {
            self::assertSame(StepDecision::Apply, $this->decide(self::reservation($column), self::change($details)));
            self::assertSame(StepDecision::Changed, $this->decide(self::reservation($column), self::change($details, revision: self::PRESENT - 1)));
        }
    }

    public function testAChangeToWhatIsThereIsNone(): void
    {
        $all = ['people' => 4, 'name' => 'Anna Muster', 'phone' => '0123', 'note' => null];
        foreach (['confirmed', 'seated'] as $column) {
            self::assertSame(StepDecision::Same, $this->decide(self::reservation($column), self::change($all, self::START, ['a'], 1)));
        }
        foreach (['freed', 'no_show', 'cancelled'] as $column) {
            self::assertSame(StepDecision::NotPossible, $this->decide(self::reservation($column), self::change($all)));
        }
    }

    public function testAChangeCanMoveTheReservationToo(): void
    {
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('confirmed'), self::change(['people' => 5], self::OTHER_TIME, ['b'])));
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('confirmed'), self::change(['people' => 4], self::OTHER_TIME)));
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('confirmed'), self::change(['people' => 4], tables: ['b'])));
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('seated'), self::change(['people' => 5], self::START, ['b'])));
        self::assertSame(StepDecision::NotPossible, $this->decide(self::reservation('seated'), self::change(['people' => 5], self::OTHER_TIME)));
    }

    public function testEveryStateAndStepOfTheStateMachineIsInTheTable(): void
    {
        $possible = [];
        foreach ([ReservationStates::CONFIRMED, ReservationStates::SEATED, ReservationStates::NO_SHOW, ReservationStates::CANCELLED] as $state) {
            foreach (Step::cases() as $step) {
                if ($step->transition($state) !== null && $this->decide(self::reservation($state), new StepRequest($step, self::PRESENT)) === StepDecision::Apply) {
                    $possible[] = $step->transition($state) . ' ' . $state;
                }
            }
        }
        $transitions = array_map(static fn (array $transition): string => $transition[0] . ' ' . $transition[1], ReservationStates::TRANSITIONS);

        self::assertEqualsCanonicalizing($transitions, $possible);
    }

    public function testNoActionLeadsToAStateItStartsFrom(): void
    {
        // Shopware's registry would take it as already done there and change nothing.
        foreach (ReservationStates::TRANSITIONS as [$action, , $to]) {
            self::assertNotContains([$action, $to], array_map(static fn (array $transition): array => [$transition[0], $transition[1]], ReservationStates::TRANSITIONS));
        }
    }

    public function testNobodyIsMissingBeforeTheVisitBegins(): void
    {
        $request = new StepRequest(Step::NoShow, self::PRESENT);

        self::assertSame(StepDecision::NotStarted, $this->decide(self::reservation('confirmed'), $request, self::BEFORE));
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('confirmed'), $request, self::DURING));
        // A wrong tap on "seat" is taken back at any time.
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('seated'), $request, self::BEFORE));
    }

    public function testMissedGuestsCannotComeAfterThePlannedEnd(): void
    {
        self::assertSame(StepDecision::Over, $this->decide(self::reservation('no_show'), new StepRequest(Step::Seat, self::PRESENT), self::AFTER));
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('seated'), self::move(tables: ['b']), self::AFTER));
    }

    public function testSeatAtOtherTablesIsNoMoveOfSeatedGuests(): void
    {
        foreach (['seated', 'freed'] as $column) {
            self::assertSame(StepDecision::Same, $this->decide(self::reservation($column), new StepRequest(Step::Seat, self::PRESENT, null, ['a'])));
            self::assertSame(StepDecision::NotPossible, $this->decide(self::reservation($column), new StepRequest(Step::Seat, self::PRESENT, null, ['b'])));
        }
    }

    public function testSeatedGuestsChangeTheTableButNotTheTime(): void
    {
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('seated'), self::move(tables: ['b'])));
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('seated'), self::move(self::START, ['b'])));
        self::assertSame(StepDecision::NotPossible, $this->decide(self::reservation('seated'), self::move(self::OTHER_TIME, ['b'])));
        self::assertSame(StepDecision::NotPossible, $this->decide(self::reservation('freed'), self::move(tables: ['b'])));
    }

    /**
     * The request that was carried out as revision 5, sent again because its answer was lost.
     *
     * @return iterable<string, array{Reservation, StepRequest}>
     */
    public static function repeatedRequests(): iterable
    {
        $seen = self::PRESENT - 1;
        yield 'cancel' => [self::reservation('cancelled', Step::Cancel), new StepRequest(Step::Cancel, $seen)];
        yield 'seat' => [self::reservation('seated', Step::Seat), new StepRequest(Step::Seat, $seen)];
        yield 'seat at other tables' => [self::reservation('seated', Step::Seat, ['a', 'b']), new StepRequest(Step::Seat, $seen, null, ['b', 'a'])];
        yield 'no-show' => [self::reservation('no_show', Step::NoShow), new StepRequest(Step::NoShow, $seen)];
        yield 'no-show that took back seated' => [self::reservation('confirmed', Step::NoShow), new StepRequest(Step::NoShow, $seen)];
        yield 'free' => [self::reservation('freed', Step::Free), new StepRequest(Step::Free, $seen)];
        yield 'move to a time' => [self::reservation('confirmed', Step::Move), self::move(self::START, revision: $seen)];
        yield 'move to a table' => [self::reservation('confirmed', Step::Move, ['b']), self::move(tables: ['b'], revision: $seen)];
        yield 'change' => [self::reservation('confirmed', Step::Change, ['b']), self::change(['people' => 4, 'phone' => '0123'], self::START, ['b'], $seen)];
        yield 'change of seated guests' => [self::reservation('seated', Step::Change), self::change(['note' => null], revision: $seen)];
        yield 'restore' => [self::reservation('confirmed', Step::Restore), new StepRequest(Step::Restore, $seen)];
        yield 'restore at other tables' => [self::reservation('confirmed', Step::Restore, ['b']), new StepRequest(Step::Restore, $seen, null, ['b'])];
        yield 'resume' => [self::reservation('seated', Step::Resume), new StepRequest(Step::Resume, $seen)];
        yield 'move of seated guests' => [self::reservation('seated', Step::Move, ['b']), self::move(tables: ['b'], revision: $seen)];
    }

    #[DataProvider('repeatedRequests')]
    public function testLostAnswerChangesNothingTwice(Reservation $reservation, StepRequest $request): void
    {
        self::assertSame(StepDecision::Same, $this->decide($reservation, $request));
    }

    /**
     * Requests that saw an older revision and want something else than what is there now.
     *
     * @return iterable<string, array{Reservation, StepRequest}>
     */
    public static function lateRequests(): iterable
    {
        yield 'cancel, but the guests have come' => [self::reservation('seated', Step::Seat), new StepRequest(Step::Cancel, 4)];
        yield 'seat, but it is cancelled' => [self::reservation('cancelled', Step::Cancel), new StepRequest(Step::Seat, 4)];
        yield 'seat arrives after the wrong tap was taken back' => [self::reservation('confirmed', Step::NoShow), new StepRequest(Step::Seat, 3)];
        yield 'no-show arrives after the undo and a move' => [self::reservation('confirmed', Step::Move), new StepRequest(Step::NoShow, 3)];
        yield 'an older no-show after the undo' => [self::reservation('confirmed', Step::NoShow), new StepRequest(Step::NoShow, 3)];
        yield 'move arrives after another move' => [self::reservation('confirmed', Step::Move), self::move(self::OTHER_TIME, revision: 3)];
        yield 'two people move to different tables' => [self::reservation('confirmed', Step::Move, ['b']), self::move(tables: ['c'], revision: 4)];
        yield 'two people change different things' => [self::reservation('confirmed', Step::Change), self::change(['name' => 'Anna Beispiel'], revision: 4)];
        yield 'change arrives after they have left' => [self::reservation('freed', Step::Free), self::change(['people' => 4], revision: 4)];
        yield 'free, but seated was taken back' => [self::reservation('confirmed', Step::NoShow), new StepRequest(Step::Free, 4)];
        yield 'cancel arrives after the restore' => [self::reservation('confirmed', Step::Restore), new StepRequest(Step::Cancel, 3)];
        yield 'free arrives after the resume' => [self::reservation('seated', Step::Resume), new StepRequest(Step::Free, 3)];
        yield 'restore arrives after another cancel' => [self::reservation('confirmed', Step::Restore), new StepRequest(Step::Restore, 2)];
        yield 'restore arrives after a move' => [self::reservation('confirmed', Step::Move), new StepRequest(Step::Restore, 3)];
        yield 'two people restore at different tables' => [self::reservation('confirmed', Step::Restore, ['b']), new StepRequest(Step::Restore, 4, null, ['c'])];
        yield 'resume, but freed again' => [self::reservation('freed', Step::Free), new StepRequest(Step::Resume, 3)];
        yield 'two people resume at different tables' => [self::reservation('seated', Step::Resume, ['b']), new StepRequest(Step::Resume, 4, null, ['c'])];
        yield 'a revision from the future' => [self::reservation('confirmed'), new StepRequest(Step::Cancel, 6)];
    }

    #[DataProvider('lateRequests')]
    public function testLateRequestNeverUndoesANewerStep(Reservation $reservation, StepRequest $request): void
    {
        self::assertSame(StepDecision::Changed, $this->decide($reservation, $request));
    }

    public function testSecondNoShowWithThePresentRevisionIsANewStep(): void
    {
        // Seated by mistake, taken back, and now the guests really do not come.
        self::assertSame(StepDecision::Apply, $this->decide(self::reservation('confirmed', Step::NoShow), new StepRequest(Step::NoShow, self::PRESENT)));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('possibleSteps')]
    public function testPossibleSteps(string $column, string $now, array $expected): void
    {
        self::assertSame($expected, ReservationSteps::possible(self::reservation($column), new \DateTimeImmutable($now)));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function possibleSteps(): iterable
    {
        yield 'confirmed, before' => ['confirmed', self::BEFORE, ['cancel', 'seat', 'move', 'change']];
        yield 'confirmed, from the start on' => ['confirmed', self::DURING, ['cancel', 'seat', 'no-show', 'move', 'change']];
        yield 'seated' => ['seated', self::DURING, ['no-show', 'free', 'move', 'change']];
        yield 'freed' => ['freed', self::DURING, ['resume']];
        yield 'freed, after the planned end' => ['freed', self::AFTER, ['resume']];
        yield 'freed, last second of the day' => ['freed', '2027-01-02T23:59:59+01:00', ['resume']];
        yield 'freed, the day after' => ['freed', '2027-01-03T00:00:00+01:00', []];
        yield 'no-show' => ['no_show', self::DURING, ['seat']];
        yield 'cancelled, days before' => ['cancelled', '2026-12-24T12:00:00+01:00', ['restore']];
        yield 'cancelled' => ['cancelled', self::DURING, ['restore']];
        yield 'cancelled, after the planned end' => ['cancelled', self::AFTER, []];
        yield 'confirmed, after the planned end' => ['confirmed', self::AFTER, ['cancel', 'seat', 'no-show', 'move', 'change']];
        yield 'seated, after the planned end' => ['seated', self::AFTER, ['no-show', 'free', 'move', 'change']];
        yield 'no-show, after the planned end' => ['no_show', self::AFTER, []];
    }

    public function testAVisitPastMidnightIsResumedUntilItsPlannedEnd(): void
    {
        $reservation = self::reservation('freed', Step::Free, start: '2027-01-02T23:30:00+01:00');
        $resume = new StepRequest(Step::Resume, self::PRESENT);

        self::assertSame(StepDecision::Apply, $this->decide($reservation, $resume, '2027-01-03T01:29:59+01:00'));
        self::assertSame(StepDecision::Over, $this->decide($reservation, $resume, '2027-01-03T01:30:00+01:00'));
    }

    public function testATapIsTakenBackOnlyByTheOneWhoSawIt(): void
    {
        foreach (['cancelled' => Step::Restore, 'freed' => Step::Resume] as $column => $step) {
            self::assertSame(StepDecision::Changed, $this->decide(self::reservation($column), new StepRequest($step, self::PRESENT - 1)));
            self::assertSame(StepDecision::Apply, $this->decide(self::reservation($column), new StepRequest($step, self::PRESENT, null, ['b'])));
        }
    }

    private function decide(Reservation $reservation, StepRequest $request, string $now = self::DURING): StepDecision
    {
        return ReservationSteps::decide($reservation, $request, new \DateTimeImmutable($now));
    }

    /**
     * @param list<string>|null $tables
     */
    private static function move(?string $startsAt = null, ?array $tables = null, int $revision = self::PRESENT): StepRequest
    {
        return new StepRequest(Step::Move, $revision, $startsAt === null ? null : new \DateTimeImmutable($startsAt), $tables);
    }

    /**
     * @param array{people?: int, name?: string, phone?: ?string, note?: ?string} $details
     * @param list<string>|null                                                   $tables
     */
    private static function change(array $details, ?string $startsAt = null, ?array $tables = null, int $revision = self::PRESENT): StepRequest
    {
        return new StepRequest(Step::Change, $revision, $startsAt === null ? null : new \DateTimeImmutable($startsAt), $tables, $details);
    }

    /**
     * @param list<string> $tables
     */
    private static function reservation(string $column, ?Step $lastStep = null, array $tables = ['a'], string $start = self::START): Reservation
    {
        $start = new \DateTimeImmutable($start);

        return new Reservation(
            'id',
            self::PRESENT,
            $lastStep,
            $column === 'freed' ? ReservationStates::SEATED : $column,
            '2027-01-02',
            $start,
            $start->modify('+2 hours'),
            $column === 'freed' ? $start->modify('+1 hour') : null,
            4,
            'Anna Muster',
            '0123',
            null,
            array_map(static fn (string $id): DiningTable => new DiningTable($id, 'T', 'r', 'R', 1, 4, true), $tables),
            $start->modify('-1 day'),
            null,
            null,
        );
    }
}
