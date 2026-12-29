<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Reservation\Api\ReservationRoute;
use ShopBite\Reservation\DeferredEvents;
use ShopBite\Reservation\ReservationBook;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Reservation\ReservationStore;
use ShopBite\Reservation\RestaurantCalendar;
use ShopBite\Reservation\Step;
use ShopBite\Staff\BranchBinding;
use ShopBite\Time\IsoInstant;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The routes with everything behind them but the database: what is checked, and in which order.
 */
#[CoversClass(ReservationRoute::class)]
#[CoversClass(ReservationBook::class)]
#[UsesNamespace('ShopBite\Reservation')]
#[UsesClass(BranchBinding::class)]
#[UsesClass(BusinessHourEntity::class)]
#[UsesClass(OpeningHours::class)]
#[UsesClass(IsoInstant::class)]
#[AllowMockObjectsWithoutExpectations]
class ReservationRouteTest extends TestCase
{
    private const string CHANNEL = '0190000000007000800000000000b001';
    private const string OTHER_CHANNEL = '0190000000007000800000000000b002';
    private const string USER = '0190000000007000800000000000a001';
    private const string ID = '0190000000007000800000000000c001';
    private const string TABLE_1 = '0190000000007000800000000000d001';
    private const string TABLE_2 = '0190000000007000800000000000d002';
    private const string NOW = '2027-01-02T18:00:00Z';

    private string $mode = 'book';
    private ?string $branch = null;
    private string $state = ReservationStates::CONFIRMED;
    private string $startsAt = '2027-01-02 16:00:00.000';
    private bool $isActive = true;
    private int $people = 2;
    private bool $isBigTableThere = false;
    /** @var non-empty-list<string> the tables of the reservation */
    private array $ownTables = [self::TABLE_1];
    /** @var list<array<string, ?string>> tables taken by others */
    private array $uses = [];
    private string $endsAt = '2027-01-02 20:00:00.000';
    private string $durations = '[{"upToPeople":null,"minutes":120}]';

    private FakeConnection $connection;
    /** Never open, unless a test adds hours. */
    private BusinessHourCollection $hours;
    private StateMachineRegistry&MockObject $stateMachine;
    private DeferredEvents $events;
    private EventDispatcher $dispatcher;
    private Context $context;
    private ReservationRoute $route;

    protected function setUp(): void
    {
        $this->connection = new FakeConnection($this->read(...));
        $this->hours = new BusinessHourCollection();
        $this->stateMachine = $this->createMock(StateMachineRegistry::class);
        $this->dispatcher = new EventDispatcher();
        $this->events = new DeferredEvents($this->dispatcher);
        $this->context = new Context(new AdminApiSource(self::USER));
        $calendar = new RestaurantCalendar($this->connection, $this->nothing($this->hours), $this->nothing(new HolidayCollection()));
        $this->route = new ReservationRoute(
            new ReservationBook(new ReservationStore($this->connection), $calendar, $this->stateMachine, $this->events, new MockClock(self::NOW)),
            new BranchBinding($this->connection),
        );
    }

    public function testEveryRouteAsksForItsPrivilege(): void
    {
        $privileges = [];
        foreach (new \ReflectionClass(ReservationRoute::class)->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $arguments = $attribute->getArguments();
                $privileges[$arguments['methods'][0] . ' ' . $arguments['path']] = $arguments['defaults']['_acl'] ?? null;
            }
        }

        self::assertSame([
            'GET /settings' => ['shopbite_reservation_desk:read'],
            'PATCH /settings' => ['shopbite_reservation_setup:update'],
            'GET /tables' => ['shopbite_reservation_desk:read'],
            'PUT /tables' => ['shopbite_reservation_setup:update'],
            'GET ' => ['shopbite_reservation_desk:read'],
            'GET /free-tables' => ['shopbite_reservation_desk:read'],
            'POST ' => ['shopbite_reservation_desk:update'],
            'POST /{id}/{step}' => ['shopbite_reservation_desk:update'],
        ], $privileges);
    }

    public function testThereIsARouteForEveryStep(): void
    {
        $route = new \ReflectionMethod(ReservationRoute::class, 'step')->getAttributes(Route::class)[0]->getArguments();

        self::assertSame(array_column(Step::cases(), 'value'), explode('|', $route['requirements']['step']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routes(): iterable
    {
        yield 'settings' => ['settings'];
        yield 'change settings' => ['changeSettings'];
        yield 'tables' => ['tables'];
        yield 'replace tables' => ['replaceTables'];
        yield 'days' => ['days'];
        yield 'free tables' => ['freeTables'];
        yield 'enter' => ['enter'];
        yield 'step' => ['step'];
    }

    #[DataProvider('routes')]
    public function testOtherBranchIsRefusedBeforeAnythingIsRead(string $route): void
    {
        $this->branch = self::OTHER_CHANNEL;
        $this->stateMachine->expects($this->never())->method('transition');

        self::assertSame([403, 'SHOPBITE__BRANCH_ACCESS_DENIED'], self::seen($this->call($route)));
        self::assertSame(['SELECT custom_fields FROM `user` WHERE id = :id'], $this->connection->statements);
    }

    #[DataProvider('routes')]
    public function testOnlyTheSettingsAnswerWhileTheFeatureIsOff(string $route): void
    {
        $answers = \in_array($route, ['settings', 'changeSettings'], true);
        $this->mode = 'off';
        $this->stateMachine->expects($this->never())->method('transition');
        $response = $this->call($route);

        self::assertSame($answers ? [200, null] : [409, 'SHOPBITE__RESERVATIONS_OFF'], self::seen($response));
        if (!$answers) {
            self::assertSame([], $this->writes());
            self::assertNull($this->connection->position('FROM shopbite_reservation r'));
        }
    }

    #[DataProvider('routes')]
    public function testNoAnswerIsCached(string $route): void
    {
        self::assertSame('no-store, private', $this->call($route)->headers->get('Cache-Control'));
    }

    public function testWhatTakesATableIsReadAndWrittenUnderTheLock(): void
    {
        $this->endsAt = '2027-01-02 21:00:00.000';
        self::assertSame(200, $this->call('step', step: 'seat')->getStatusCode());

        $order = array_map($this->connection->position(...), ['BEGIN', 'FOR UPDATE', 'SELECT LOWER(HEX(a.table_id)) AS table_id', 'INSERT INTO shopbite_reservation_table_assignment', 'UPDATE shopbite_reservation SET revision', 'COMMIT']);
        self::assertNotContains(null, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
        self::assertSame($order[0] + 1, $order[1]);
    }

    public function testEventsComeAfterTheCommitInTheScopeOfTheStateMachine(): void
    {
        $this->stateMachine->method('transition')->willReturnCallback(function (): StateMachineStateCollection {
            $this->events->dispatch(new \stdClass(), 'seated');

            return new StateMachineStateCollection();
        });
        $heard = [];
        $this->dispatcher->addListener('seated', function () use (&$heard): void {
            $heard[] = [$this->context->getScope(), \in_array('COMMIT', $this->connection->statements, true)];
        });
        $this->call('step', step: 'seat');

        self::assertSame([[Context::SYSTEM_SCOPE, true]], $heard);
        self::assertSame(Context::USER_SCOPE, $this->context->getScope());
    }

    public function testNobodyHearsOfAStepThatFailed(): void
    {
        $this->stateMachine->method('transition')->willReturnCallback(function (): never {
            $this->events->dispatch(new \stdClass(), 'seated');

            throw new \RuntimeException('failed');
        });
        $this->dispatcher->addListener('seated', static fn () => self::fail('heard'));

        try {
            $this->call('step', step: 'seat');
            self::fail('Nothing thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed', $exception->getMessage());
        }
        $this->events->release();
    }

    public function testChangingTheSettingAddsOnlyTheOwnTask(): void
    {
        self::assertSame(200, $this->call('changeSettings')->getStatusCode());

        $tasks = array_values(array_filter($this->writes(), static fn (string $sql): bool => str_contains($sql, 'scheduled_task')));
        self::assertCount(1, $tasks);
        self::assertStringStartsWith('INSERT INTO scheduled_task ', $tasks[0]);
        self::assertGreaterThan($this->connection->position('COMMIT'), $this->connection->position('INSERT INTO scheduled_task'));
    }

    public function testATakenTableIsRefused(): void
    {
        $this->uses = [self::use(self::TABLE_1, 'confirmed', '2027-01-02 19:00:00.000', '2027-01-02 21:00:00.000')];
        $this->stateMachine->expects($this->never())->method('transition');
        $response = $this->call('step', step: 'seat');

        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($response));
        $meta = self::json($response)['errors'][0]['meta'];
        self::assertSame([[self::TABLE_1], [self::TABLE_2]], [$meta['tableIds'], $meta['suggestedTableIds']]);
        self::assertSame([], $this->writes());
    }

    public function testSeatedGuestsMoveOnlyToATableThatIsFreeNow(): void
    {
        // Seated an hour early. The other table is free from 18:30 on, half an hour before their start.
        $this->state = ReservationStates::SEATED;
        $this->startsAt = '2027-01-02 19:00:00.000';
        $this->uses = [self::use(self::TABLE_2, 'confirmed', '2027-01-02 17:00:00.000', '2027-01-02 18:30:00.000')];

        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($this->moveTo(self::TABLE_2)));
    }

    public function testAReservationKeepsItsTableThatIsSwitchedOff(): void
    {
        $this->isActive = false;

        self::assertSame(200, $this->call('step', step: 'seat')->getStatusCode());
        self::assertSame([self::TABLE_1], array_column(self::json($this->call('freeTables'))['freeTables'], 'id'));
        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($this->moveTo(self::TABLE_2)));
    }

    #[DataProvider('reads')]
    public function testReadsKnowTheDeletionPeriodOfTheRestaurant(string $route): void
    {
        self::assertSame(200, $this->call($route)->getStatusCode());

        $since = [];
        foreach ($this->connection->statements as $index => $sql) {
            if (str_starts_with($sql, 'SELECT r.*')) {
                $since[] = $this->connection->parameters[$index]['keptSince'];
            }
        }
        // 10 days, not the default of 30.
        self::assertSame(['2026-12-23 18:00:00.000'], array_values(array_unique($since)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reads(): iterable
    {
        yield 'days' => ['days'];
        yield 'free tables' => ['freeTables'];
        yield 'step' => ['cancel'];
    }

    public function testMoveToATimeThatIsOverNamesTheReservation(): void
    {
        $response = $this->route->step(self::CHANNEL, self::ID, 'move', self::body(['revision' => 3, 'startsAt' => '2027-01-02T10:00:00Z']), $this->context);

        self::assertSame([400, 'SHOPBITE__RESERVATION_OVER'], self::seen($response));
        self::assertSame(self::ID, self::json($response)['errors'][0]['meta']['reservation']['id'] ?? null);
    }

    /**
     * @param array{int, ?string} $expected
     */
    #[DataProvider('ranges')]
    public function testDays(string $day, ?string $until, array $expected, int $count): void
    {
        $response = $this->route->days(self::CHANNEL, new Request(array_filter(['day' => $day, 'until' => $until])), $this->context);

        self::assertSame($expected, self::seen($response));
        self::assertCount($count, self::json($response)['days'] ?? []);
    }

    /**
     * @return iterable<string, array{string, ?string, array{int, ?string}, int}>
     */
    public static function ranges(): iterable
    {
        $invalid = [400, 'SHOPBITE__RESERVATION_INVALID'];
        yield 'one day' => ['2027-01-02', null, [200, null], 1];
        yield '62 days, over a clock change' => ['2027-03-01', '2027-05-01', [200, null], 62];
        yield '63 days' => ['2027-03-01', '2027-05-02', $invalid, 0];
        yield 'backwards' => ['2027-01-02', '2027-01-01', $invalid, 0];
        yield 'last day there is' => ['2999-12-31', null, [200, null], 1];
        yield 'year 9999' => ['9999-10-31', '9999-12-31', $invalid, 0];
        yield 'year 0001' => ['0001-01-01', null, $invalid, 0];
    }

    /**
     * Guests past their planned end: nothing is planned any more, only this moment counts.
     */
    public function testSeatedGuestsAreMovedAfterThePlannedEnd(): void
    {
        $this->state = ReservationStates::SEATED;
        $this->endsAt = '2027-01-02 17:30:00.000';

        self::assertSame(200, $this->moveTo(self::TABLE_2)->getStatusCode());
        $uses = $this->connection->position('SELECT LOWER(HEX(a.table_id)) AS table_id');
        self::assertNotNull($uses);
        self::assertSame('2027-01-02 18:01:00.000', $this->connection->parameters[$uses]['to']);
    }

    /**
     * What a change writes besides revision and step, for the reservation of two from 16:00 to 20:00.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function changes(): iterable
    {
        yield 'texts, cleaned as in an entry' => [
            ['name' => " Anna\u{202E}\n Beispiel ", 'phone' => '0123', 'note' => 'Child seat'],
            ['name' => 'Anna Beispiel', 'phone' => '0123', 'note' => 'Child seat'],
        ];
        yield 'phone and note removed' => [['people' => 1, 'phone' => null, 'note' => ' '], ['people' => 1, 'phone' => null, 'note' => null, 'ends_at' => '2027-01-02 18:00:00.000']];
        yield 'only the note removed' => [['note' => null], ['note' => null]];
        yield 'more people stay longer' => [['people' => 3], ['people' => 3, 'ends_at' => '2027-01-02 21:00:00.000']];
        yield 'the same number keeps its length, whatever the settings say now' => [['people' => 2, 'name' => 'Anna Beispiel'], ['people' => 2, 'name' => 'Anna Beispiel']];
        yield 'another table' => [['tableIds' => [self::TABLE_2]], []];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $written
     */
    #[DataProvider('changes')]
    public function testChangeWritesWhatIsNew(array $body, array $written): void
    {
        $this->durations = '[{"upToPeople":2,"minutes":120},{"upToPeople":null,"minutes":300}]';
        $this->stateMachine->expects($this->never())->method('transition');

        self::assertSame(200, $this->change($body)->getStatusCode());
        $update = $this->connection->position('UPDATE shopbite_reservation SET revision');
        self::assertNotNull($update);
        $values = array_diff_key($this->connection->parameters[$update], ['step' => 1, 'now' => 1, 'id' => 1]);
        ksort($values);
        ksort($written);
        self::assertSame($written, $values);
        self::assertSame('change', $this->connection->parameters[$update]['step']);
    }

    public function testChangeMovesTheReservationInTheSameStep(): void
    {
        $this->openOnSaturday();
        $this->durations = '[{"upToPeople":null,"minutes":60}]';

        self::assertSame(200, $this->change(['people' => 3, 'startsAt' => '2027-01-02T20:30:00Z', 'tableIds' => [self::TABLE_2]])->getStatusCode());
        $update = $this->connection->position('UPDATE shopbite_reservation SET revision');
        $assigned = $this->connection->position('INSERT INTO shopbite_reservation_table_assignment');
        self::assertNotNull($update);
        self::assertNotNull($assigned);
        self::assertSame(
            ['people' => 3, 'day' => '2027-01-02', 'starts_at' => '2027-01-02 20:30:00.000', 'ends_at' => '2027-01-02 21:30:00.000'],
            \array_slice($this->connection->parameters[$update], 0, 4),
        );
        self::assertSame(hex2bin(self::TABLE_2), $this->connection->parameters[$assigned]['table']);
    }

    public function testAnEarlierTimeIsCheckedAlsoWhenTheEndIsNotLater(): void
    {
        $this->openOnSaturday();
        $this->startsAt = '2027-01-02 20:00:00.000';
        $this->endsAt = '2027-01-02 22:00:00.000';
        $this->uses = [self::use(self::TABLE_1, 'confirmed', '2027-01-02 18:00:00.000', '2027-01-02 20:00:00.000')];

        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($this->change(['name' => 'Anna Beispiel', 'startsAt' => '2027-01-02T19:00:00Z'])));
        self::assertSame([], $this->writes());
    }

    public function testAnotherTableHasToBeFree(): void
    {
        $this->uses = [self::use(self::TABLE_2, 'confirmed', '2027-01-02 19:00:00.000', '2027-01-02 22:00:00.000')];

        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($this->change(['note' => 'Child seat', 'tableIds' => [self::TABLE_2]])));
        self::assertSame([], $this->writes());
    }

    public function testARefusedTableComesWithThoseForTheNewNumber(): void
    {
        $this->uses = [self::use(self::TABLE_1, 'confirmed', '2027-01-02 19:00:00.000', '2027-01-02 22:00:00.000')];
        $suggested = fn (int $people): array => self::json($this->change(['people' => $people, 'startsAt' => '2027-01-02T18:30:00Z', 'tableIds' => [self::TABLE_1]]))['errors'][0]['meta']['suggestedTableIds'];
        $this->openOnSaturday();

        self::assertSame([[self::TABLE_2], []], [$suggested(4), $suggested(5)]);
    }

    public function testATextDoesNotAskForTables(): void
    {
        self::assertSame(200, $this->change(['note' => 'Child seat', 'people' => 2, 'tableIds' => [self::TABLE_1]])->getStatusCode());

        self::assertNull($this->connection->position('AS table_id'));
        self::assertNull($this->connection->position('shopbite_reservation_table_assignment WHERE reservation_id'));
    }

    public function testALongerVisitIsCheckedAndWrittenUnderTheLock(): void
    {
        $this->durations = '[{"upToPeople":null,"minutes":300}]';
        self::assertSame(200, $this->change(['people' => 3])->getStatusCode());

        $order = array_map($this->connection->position(...), ['BEGIN', 'FOR UPDATE', 'SELECT LOWER(HEX(a.table_id)) AS table_id', 'UPDATE shopbite_reservation SET revision', 'COMMIT']);
        self::assertNotContains(null, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
        self::assertSame('2027-01-02 21:00:00.000', $this->connection->parameters[$order[2]]['to']);
    }

    /**
     * The next visit begins when this one ends, or after the planned end somebody already sits there.
     *
     * @return iterable<string, array{array<string, mixed>, bool, array{int, ?string}}>
     */
    public static function changesBeforeTheNextVisit(): iterable
    {
        $taken = [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'];
        yield 'longer' => [['people' => 3], false, $taken];
        yield 'longer at the named present table' => [['people' => 3, 'tableIds' => [self::TABLE_1]], false, $taken];
        yield 'longer at another table' => [['people' => 3, 'tableIds' => [self::TABLE_2]], false, [200, null]];
        yield 'shorter' => [['people' => 1], false, [200, null]];
        yield 'name' => [['name' => 'Anna Beispiel', 'people' => 2, 'tableIds' => [self::TABLE_1]], false, [200, null]];
        yield 'name, after the planned end' => [['name' => 'Anna Beispiel', 'people' => 2, 'tableIds' => [self::TABLE_1]], true, [200, null]];
        yield 'fewer, after the planned end' => [['people' => 1], true, [200, null]];
        yield 'longer, after the planned end' => [['people' => 3], true, $taken];
        yield 'longer, but still over by now' => [['people' => 4], true, [200, null]];
        yield 'fewer at another table, after the planned end' => [['people' => 1, 'tableIds' => [self::TABLE_2]], true, [200, null]];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array{int, ?string}   $expected
     */
    #[DataProvider('changesBeforeTheNextVisit')]
    public function testTheTableIsAskedForOnlyWhenMoreOfItIsNeeded(array $body, bool $isOver, array $expected): void
    {
        $this->state = ReservationStates::SEATED;
        $this->durations = '[{"upToPeople":2,"minutes":60},{"upToPeople":3,"minutes":300},{"upToPeople":null,"minutes":110}]';
        $this->endsAt = $isOver ? '2027-01-02 17:30:00.000' : '2027-01-02 20:00:00.000';
        $this->uses = [self::use(self::TABLE_1, 'confirmed', $this->endsAt, '2027-01-02 22:00:00.000')];

        self::assertSame($expected, self::seen($this->change($body)));
        if ($expected[0] !== 200) {
            self::assertSame([], $this->writes());
        }
    }

    public function testMorePeopleThanSeatsHaveToBeConfirmed(): void
    {
        $this->isBigTableThere = true;
        $refused = $this->change(['people' => 5]);

        self::assertSame([409, 'SHOPBITE__RESERVATION_NO_TABLE'], self::seen($refused));
        $meta = self::json($refused)['errors'][0]['meta'];
        self::assertSame([['suggestedTableIds', 'freeTables'], [self::TABLE_2]], [array_keys($meta), $meta['suggestedTableIds']]);
        self::assertSame([], $this->writes());
        self::assertSame(200, $this->change(['people' => 4])->getStatusCode());
        self::assertSame(200, $this->change(['people' => 5, 'tableIds' => [self::TABLE_1]])->getStatusCode());
    }

    public function testTheTablesForMorePeopleAreFreeForTheLongerVisit(): void
    {
        // The next visit at the big table begins when this one would have ended.
        $this->isBigTableThere = true;
        $this->durations = '[{"upToPeople":null,"minutes":300}]';
        $this->uses = [self::use(self::TABLE_2, 'confirmed', '2027-01-02 20:00:00.000', '2027-01-02 22:00:00.000')];
        $refused = $this->change(['people' => 5]);

        self::assertSame([409, 'SHOPBITE__RESERVATION_NO_TABLE'], self::seen($refused));
        $meta = self::json($refused)['errors'][0]['meta'];
        self::assertSame([[], [self::TABLE_1]], [$meta['suggestedTableIds'], array_column($meta['freeTables'], 'id')]);
        // Its own visit takes no table from it.
        $uses = $this->connection->position('AS table_id');
        self::assertNotNull($uses);
        self::assertSame(self::ID, bin2hex($this->connection->parameters[$uses]['except']));
    }

    public function testSeatsOfAllTablesCount(): void
    {
        $this->ownTables = [self::TABLE_1, self::TABLE_2];

        self::assertSame(200, $this->change(['people' => 8])->getStatusCode());
        self::assertSame([409, 'SHOPBITE__RESERVATION_NO_TABLE'], self::seen($this->change(['people' => 9])));
    }

    public function testNobodyNeedsAnotherTableForFewerPeople(): void
    {
        $this->people = 9;

        self::assertSame(200, $this->change(['people' => 8])->getStatusCode());
        self::assertSame(200, $this->change(['note' => 'Child seat'])->getStatusCode());
        self::assertSame([409, 'SHOPBITE__RESERVATION_NO_TABLE'], self::seen($this->change(['people' => 10])));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongChanges(): iterable
    {
        yield 'nothing' => [[], 'people'];
        yield 'nobody' => [['people' => 0], 'people'];
        yield 'people null' => [['people' => null, 'name' => 'Anna Beispiel'], 'people'];
        yield 'too many people' => [['people' => 501], 'people'];
        yield 'name removed' => [['name' => null], 'name'];
        yield 'long name' => [['name' => str_repeat('ä', 101)], 'name'];
        yield 'long phone' => [['phone' => str_repeat('1', 41)], 'phone'];
        yield 'long note' => [['note' => str_repeat('x', 201)], 'note'];
        yield 'an entry sent as a change' => [['attemptId' => 'attempt-1', 'people' => 3], '*'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrongChanges')]
    public function testWrongChangeNamesTheField(array $body, string $field): void
    {
        $response = $this->change($body);

        self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($response));
        self::assertSame($field, self::json($response)['errors'][0]['meta']['field']);
        self::assertStringNotContainsString('Anna', (string) $response->getContent());
        self::assertSame([], $this->writes());
    }

    public function testOnlyChangeTakesDetails(): void
    {
        self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($this->route->step(self::CHANNEL, self::ID, 'move', self::body(['revision' => 3, 'people' => 3, 'tableIds' => [self::TABLE_2]]), $this->context)));
    }

    public function testFreeTablesForAChangeKnowTheNewLength(): void
    {
        $this->durations = '[{"upToPeople":null,"minutes":300}]';
        $endsAt = fn (array $query): string => self::json($this->route->freeTables(self::CHANNEL, new Request(['reservationId' => self::ID, ...$query]), $this->context))['endsAt'];

        self::assertSame('2027-01-02T21:00:00+01:00', $endsAt([]));
        self::assertSame('2027-01-02T21:00:00+01:00', $endsAt(['people' => '3']));
        self::assertSame('2027-01-02T21:00:00+01:00', $endsAt(['people' => '2', 'step' => 'change']));
        self::assertSame('2027-01-02T22:00:00+01:00', $endsAt(['people' => '3', 'step' => 'change']));
        self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($this->route->freeTables(self::CHANNEL, new Request(['reservationId' => self::ID, 'step' => 'move']), $this->context)));
    }

    private function openOnSaturday(): void
    {
        $hours = new BusinessHourEntity();
        $hours->setUniqueIdentifier('saturday');
        $hours->assign(['dayOfWeek' => 6, 'openingTime' => '00:00', 'closingTime' => '24:00']);
        $this->hours->add($hours);
    }

    public function testFreeTablesForAStepNeedTheReservation(): void
    {
        $this->openOnSaturday();
        foreach (['seat', 'change'] as $step) {
            $response = $this->route->freeTables(self::CHANNEL, new Request(['step' => $step, 'people' => '2', 'startsAt' => '2027-01-02T20:00:00Z']), $this->context);

            self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($response));
            self::assertSame('reservationId', self::json($response)['errors'][0]['meta']['field']);
        }
    }

    public function testOnlySeatingNeedsTheTableFromNowOn(): void
    {
        $this->startsAt = '2027-01-02 20:00:00.000';
        $this->endsAt = '2027-01-02 22:00:00.000';
        $this->uses = [self::use(self::TABLE_1, 'confirmed', '2027-01-02 18:30:00.000', '2027-01-02 19:30:00.000')];
        $free = fn (string $step): array => array_column(self::json($this->route->freeTables(self::CHANNEL, new Request(['reservationId' => self::ID, 'step' => $step]), $this->context))['freeTables'], 'id');

        self::assertSame([self::TABLE_1, self::TABLE_2], $free('change'));
        self::assertSame([self::TABLE_2], $free('seat'));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function change(array $body): JsonResponse
    {
        return $this->route->step(self::CHANNEL, self::ID, 'change', self::body(['revision' => 3, ...$body]), $this->context);
    }

    private function moveTo(string $tableId): JsonResponse
    {
        return $this->route->step(self::CHANNEL, self::ID, 'move', self::body(['revision' => 3, 'tableIds' => [$tableId]]), $this->context);
    }

    /**
     * @return array<string, ?string>
     */
    private static function use(string $tableId, string $state, string $startsAt, string $endsAt): array
    {
        return ['table_id' => $tableId, 'reservation_id' => '0190000000007000800000000000c009', 'state' => $state, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'freed_at' => null];
    }

    private function call(string $route, string $step = 'free'): JsonResponse
    {
        return match ($route) {
            'settings' => $this->route->settings(self::CHANNEL, $this->context),
            'changeSettings' => $this->route->changeSettings(self::CHANNEL, self::body(['reservations' => 'book']), $this->context),
            'tables' => $this->route->tables(self::CHANNEL, $this->context),
            'replaceTables' => $this->route->replaceTables(self::CHANNEL, self::body(['revision' => 1, 'rooms' => [['id' => self::ID, 'name' => 'Room', 'active' => true, 'tables' => []]]]), $this->context),
            'days' => $this->route->days(self::CHANNEL, new Request(['day' => '2027-01-02']), $this->context),
            'freeTables' => $this->route->freeTables(self::CHANNEL, new Request(['reservationId' => self::ID]), $this->context),
            'enter' => $this->route->enter(self::CHANNEL, self::body(['attemptId' => 'attempt-1', 'people' => 2, 'startsAt' => '2027-01-02T20:00:00Z', 'name' => 'Anna Muster']), $this->context),
            'cancel' => $this->call('step', 'cancel'),
            'step' => $this->route->step(self::CHANNEL, self::ID, $step, self::body(['revision' => 3]), $this->context),
            default => self::fail('No such route.'),
        };
    }

    /**
     * One restaurant with two tables and one reservation at the first.
     *
     * @param array<array-key, mixed> $parameters
     */
    private function read(string $sql, array $parameters): mixed
    {
        $table = fn (string $id): array => ['id' => $id, 'name' => 'T', 'room_id' => 'r', 'room_name' => 'R', 'min_people' => '1', 'max_people' => $this->isBigTableThere && $id === self::TABLE_2 ? '6' : '4', 'active' => $this->isActive ? '1' : '0'];

        return match (true) {
            str_contains($sql, 'SELECT custom_fields') => json_encode(['shopbite_sales_channel_ids' => $this->branch === null ? [] : [$this->branch]], \JSON_THROW_ON_ERROR),
            str_contains($sql, 'FROM sales_channel ') => ['id' => $parameters['id']],
            str_contains($sql, 'SELECT * FROM shopbite_reservation_settings') => [
                'mode' => $this->mode,
                'durations' => $this->durations,
                'delete_after_days' => '10',
                'tables_revision' => '1',
                'last_deletion_at' => null,
                'created_at' => '2027-01-01 00:00:00.000',
            ],
            str_contains($sql, 'AS table_id') => $this->uses,
            str_contains($sql, 'SELECT r.*') => [[
                'id' => hex2bin(self::ID),
                'revision' => '3',
                'last_step' => null,
                'state' => $this->state,
                'day' => '2027-01-02',
                'starts_at' => $this->startsAt,
                'ends_at' => $this->endsAt,
                'freed_at' => null,
                'people' => (string) $this->people,
                'name' => 'Anna Muster',
                'phone' => '0456',
                'note' => 'Window',
                'created_at' => '2027-01-01 00:00:00.000',
            ]],
            str_contains($sql, 'SELECT a.reservation_id') => array_map(static fn (string $id): array => ['reservation_id' => hex2bin(self::ID), ...$table($id)], $this->ownTables),
            str_contains($sql, 'AS room_name') => [$table(self::TABLE_1), $table(self::TABLE_2)],
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function writes(): array
    {
        return array_values(array_filter($this->connection->statements, static fn (string $sql): bool => preg_match('/^(INSERT|UPDATE|DELETE)/', $sql) === 1));
    }

    /**
     * @template T of BusinessHourCollection|HolidayCollection
     *
     * @param T $collection
     *
     * @return EntityRepository<T>
     */
    private function nothing(BusinessHourCollection|HolidayCollection $collection): EntityRepository
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult('entity', 0, $collection, null, new Criteria(), Context::createDefaultContext()));

        return $repository;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function body(array $body): Request
    {
        return new Request([], $body);
    }

    /**
     * @return array{int, ?string}
     */
    private static function seen(JsonResponse $response): array
    {
        return [$response->getStatusCode(), self::json($response)['errors'][0]['code'] ?? null];
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 32, \JSON_THROW_ON_ERROR);
    }
}
