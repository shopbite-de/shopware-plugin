<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Holiday\HolidayEntity;
use ShopBite\Reservation\Api\ReservationRoute;
use ShopBite\Reservation\BookWork;
use ShopBite\Reservation\DeferredEvents;
use ShopBite\Reservation\Push\GuestMessages;
use ShopBite\Reservation\Push\PushStore;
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
use Shopware\Core\System\StateMachine\Transition;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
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
    /** @var list<string> the tables of the reservation */
    private array $ownTables = [self::TABLE_1];
    /** @var list<array<string, ?string>> tables taken by others */
    private array $uses = [];
    private string $endsAt = '2027-01-02 20:00:00.000';
    private string $now = self::NOW;
    private ?string $freedAt = null;
    private ?string $attempt = null;
    private ?string $holdUntil = null;
    /** @var array<string, string> the numbers of the unanswered requests by id */
    private array $phones = [];
    private int $unanswered = 1;
    private HolidayCollection $holidays;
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
        $this->holidays = new HolidayCollection();
        $this->stateMachine = $this->createMock(StateMachineRegistry::class);
        $this->dispatcher = new EventDispatcher();
        $this->events = new DeferredEvents($this->dispatcher);
        $this->context = new Context(new AdminApiSource(self::USER));
        $this->openTheBook();
    }

    /**
     * At the time $now.
     */
    private function openTheBook(): void
    {
        $calendar = new RestaurantCalendar($this->connection, $this->nothing($this->hours), $this->nothing($this->holidays));
        $store = new ReservationStore($this->connection);
        $devices = new PushStore($this->connection);
        $this->route = new ReservationRoute(
            new ReservationBook($store, $calendar, new BookWork($store, $this->stateMachine, $this->events), new GuestMessages($devices, $this->createStub(MessageBusInterface::class), new NullLogger()), $devices, new MockClock($this->now)),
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
            'GET /requests' => ['shopbite_reservation_desk:read'],
            'GET /free-tables' => ['shopbite_reservation_desk:read'],
            'GET /free-times' => ['shopbite_reservation_desk:read'],
            'POST ' => ['shopbite_reservation_desk:update'],
            'POST /walk-in' => ['shopbite_reservation_desk:update'],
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
        yield 'requests' => ['requests'];
        yield 'free tables' => ['freeTables'];
        yield 'free times' => ['freeTimes'];
        yield 'enter' => ['enter'];
        yield 'walk-in' => ['walkIn'];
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
        self::assertStringStartsWith('INSERT INTO scheduled_task ', $tasks[0]);
        // Without messages to guests their task rests.
        self::assertSame(['UPDATE scheduled_task SET status = :inactive WHERE name = :name AND status = :scheduled'], \array_slice($tasks, 1));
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
        yield 'requests' => ['requests'];
        yield 'free tables' => ['freeTables'];
        yield 'free times' => ['freeTimes'];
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
        $this->open(6, '00:00', '24:00');
    }

    private function open(int $dayOfWeek, string $opens, string $closes): void
    {
        $hours = new BusinessHourEntity();
        $hours->setUniqueIdentifier($dayOfWeek . $opens);
        $hours->assign(['dayOfWeek' => $dayOfWeek, 'openingTime' => $opens, 'closingTime' => $closes]);
        $this->hours->add($hours);
    }

    /**
     * A day of Friday 18:00-02:00, Saturday 11:40-14:00 and 17:00-24:00, Sunday 00:00-04:00 and
     * 17:00-22:00. Both tables are taken for an hour in the evening, the first one for longer.
     *
     * @return iterable<string, array{string, string, int, ?string, ?string, 5?: string}> day, now, how many times, first, last, holiday
     */
    public static function evenings(): iterable
    {
        yield 'two openings, one off the quarter, the second past midnight in two rows' => ['2027-01-02', '2027-01-01T12:00:00Z', 10 + 44, '2027-01-02T11:40:00+01:00', '2027-01-03T03:45:00+01:00'];
        yield 'past midnight' => ['2027-01-01', '2027-01-01T12:00:00Z', 32, '2027-01-01T18:00:00+01:00', '2027-01-02T01:45:00+01:00'];
        yield 'what belongs to the evening before is not in the list' => ['2027-01-03', '2027-01-01T12:00:00Z', 20, '2027-01-03T17:00:00+01:00', '2027-01-03T21:45:00+01:00'];
        yield 'clock set forward, 02:00 to 03:00 is missing' => ['2027-03-27', '2027-03-27T06:00:00Z', 10 + 40, '2027-03-27T11:40:00+01:00', '2027-03-28T03:45:00+02:00'];
        yield 'clock set back, 02:00 to 03:00 comes twice' => ['2027-10-30', '2027-10-30T06:00:00Z', 10 + 48, '2027-10-30T11:40:00+02:00', '2027-10-31T03:45:00+01:00'];
        yield 'holiday' => ['2027-01-02', '2027-01-01T12:00:00Z', 0, null, null, '2027-01-02'];
        yield 'after a holiday the row past midnight is closed as well' => ['2027-01-03', '2027-01-01T12:00:00Z', 20, '2027-01-03T17:00:00+01:00', '2027-01-03T21:45:00+01:00', '2027-01-02'];
        yield 'closed day' => ['2027-01-04', '2027-01-01T12:00:00Z', 0, null, null];
        yield 'today: what would be over is missing' => ['2027-01-02', '2027-01-02T20:07:00Z', 15 + 16, '2027-01-02T20:15:00+01:00', '2027-01-03T03:45:00+01:00'];
        yield 'a day that has passed' => ['2027-01-01', '2027-01-02T12:00:00Z', 0, null, null];
        yield 'too far ahead' => ['2028-01-08', '2027-01-02T12:00:00Z', 0, null, null];
    }

    public function testTheOpeningsOfADayAreTheSameForANightInTwoRows(): void
    {
        $services = [];
        foreach ([[[6, '17:00', '04:00']], [[6, '17:00', '24:00'], [7, '00:00', '04:00']]] as $night) {
            $this->hours->clear();
            foreach ([...$night, [7, '17:00', '22:00']] as $row) {
                $this->open(...$row);
            }
            $services[] = array_column(self::json($this->route->days(self::CHANNEL, new Request(['day' => '2027-01-02', 'until' => '2027-01-03']), $this->context))['days'], 'services');
        }

        self::assertSame([[['opensAt' => '2027-01-02T17:00:00+01:00', 'closesAt' => '2027-01-03T04:00:00+01:00']], [['opensAt' => '2027-01-03T17:00:00+01:00', 'closesAt' => '2027-01-03T22:00:00+01:00']]], $services[0]);
        self::assertSame($services[0], $services[1]);
    }

    /**
     * What the list calls free is entered at these tables, what it calls taken is refused, and what
     * is not in the list is refused for its time or belongs to another day.
     */
    #[DataProvider('evenings')]
    public function testFreeTimesAndEntriesNeverDisagree(string $day, string $now, int $count, ?string $first, ?string $last, ?string $holiday = null): void
    {
        $this->durations = '[{"upToPeople":null,"minutes":60}]';
        foreach ([[5, '18:00', '02:00'], [6, '11:40', '14:00'], [6, '17:00', '24:00'], [7, '00:00', '04:00'], [7, '17:00', '22:00']] as $row) {
            $this->open(...$row);
        }
        if ($holiday !== null) {
            $entity = new HolidayEntity();
            $entity->setUniqueIdentifier('holiday');
            $entity->assign(['start' => new \DateTimeImmutable($holiday . 'T12:00:00Z'), 'end' => new \DateTimeImmutable($holiday . 'T12:00:00Z')]);
            $this->holidays->add($entity);
        }
        $this->now = $now;
        $this->openTheBook();
        $midnight = new \DateTimeImmutable($day, new \DateTimeZone('Europe/Berlin'));
        $evening = $midnight->setTime(20, 0)->setTimezone(new \DateTimeZone('UTC'));
        $stored = static fn (string $more): string => $evening->modify($more)->format('Y-m-d H:i:s.v');
        $this->uses = [
            self::use(self::TABLE_1, 'confirmed', $stored('+0 hours'), $stored('+3 hours')),
            self::use(self::TABLE_2, 'confirmed', $stored('+1 hour'), $stored('+2 hours')),
            self::use(self::TABLE_1, 'confirmed', $stored('+6 hours'), $stored('+7 hours')),
            self::use(self::TABLE_2, 'confirmed', $stored('+6 hours'), $stored('+7 hours')),
        ];

        foreach ([2, 8] as $people) {
            $answer = self::json($this->route->freeTimes(self::CHANNEL, new Request(['day' => $day, 'people' => (string) $people]), $this->context));
            $times = array_column($answer['times'], null, 'startsAt');
            self::assertSame([$count, $first, $last], [\count($answer['times']), array_key_first($times), array_key_last($times)]);
            self::assertCount($count, $times);
            if ($count >= 32 && $holiday === null) {
                self::assertSame([false, true], array_values(array_unique(self::sorted(array_column($times, 'free')))));
            }

            for ($minute = 0; $minute < 32 * 60; $minute += 5) {
                $startsAt = $midnight->setTimestamp($midnight->getTimestamp() + 60 * $minute)->format(\DATE_ATOM);
                $written = \count($this->connection->statements);
                $entry = $this->route->enter(self::CHANNEL, self::body(['attemptId' => 'attempt-1', 'people' => $people, 'startsAt' => $startsAt, 'name' => 'Anna Muster']), $this->context);
                $time = $times[$startsAt] ?? null;
                if ($time !== null) {
                    self::assertSame($time['free'] ? [201, null] : [409, 'SHOPBITE__RESERVATION_NO_TABLE'], self::seen($entry), $startsAt);
                    self::assertSame($time['free'], $time['suggestedTableIds'] !== []);
                }
                $statements = \array_slice($this->connection->statements, $written, null, true);
                $tables = $visitDay = [];
                foreach ($statements as $index => $sql) {
                    if (str_starts_with($sql, 'INSERT INTO shopbite_reservation_table_assignment')) {
                        $tables[] = bin2hex($this->connection->parameters[$index]['table']);
                    }
                    if (str_starts_with($sql, 'INSERT INTO shopbite_reservation (')) {
                        $visitDay[] = $this->connection->parameters[$index]['day'];
                    }
                }
                if ($time !== null) {
                    self::assertSame([$time['suggestedTableIds'], $time['free'] ? [$day] : []], [$tables, $visitDay], $startsAt);
                } elseif ($minute % 15 === 0) {
                    // Only quarter hours are listed, so nothing else is said about the other minutes.
                    self::assertNotSame([$day], $visitDay, $startsAt . ' is missing');
                }
            }
        }
    }

    /**
     * @param list<bool> $values
     *
     * @return list<bool>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * With the reservation of two at the first table from 17:00 to 21:00: what the list says is what
     * the change does, without tables where it keeps its own, else with the suggested ones.
     *
     * @return iterable<string, array{string, bool, int}> state, big table there, people
     */
    public static function plannedChanges(): iterable
    {
        yield 'as many people' => [ReservationStates::CONFIRMED, false, 2];
        yield 'more people than seats' => [ReservationStates::CONFIRMED, false, 5];
        yield 'more people than seats, a big table' => [ReservationStates::CONFIRMED, true, 5];
        yield 'fewer people' => [ReservationStates::CONFIRMED, false, 1];
        yield 'seated' => [ReservationStates::SEATED, false, 3];
        yield 'cancelled' => [ReservationStates::CANCELLED, false, 2];
        yield 'missed' => [ReservationStates::NO_SHOW, false, 2];
    }

    #[DataProvider('plannedChanges')]
    public function testFreeTimesAndChangesNeverDisagree(string $state, bool $isBigTableThere, int $people): void
    {
        $this->openOnSaturday();
        $this->state = $state;
        $this->isBigTableThere = $isBigTableThere;
        $this->startsAt = '2027-01-02 16:07:00.000';
        $this->uses = [
            self::use(self::TABLE_1, 'confirmed', '2027-01-02 20:00:00.000', '2027-01-02 21:00:00.000'),
            self::use(self::TABLE_2, 'confirmed', '2027-01-02 20:30:00.000', '2027-01-02 22:00:00.000'),
        ];
        $answer = self::json($this->route->freeTimes(self::CHANNEL, new Request(['day' => '2027-01-02', 'reservationId' => self::ID, 'people' => (string) $people]), $this->context));
        $times = array_column($answer['times'], null, 'startsAt');

        $open = \in_array($state, ReservationStates::BLOCKING, true);
        self::assertSame($open, isset($times['2027-01-02T17:07:00+01:00']));
        if ($state !== ReservationStates::CONFIRMED) {
            self::assertCount($open ? 1 : 0, $times);
        }
        $day = new \DateTimeImmutable('2027-01-02T00:07:00+01:00');
        for ($minute = 0; $minute < 24 * 60; ++$minute) {
            $startsAt = $day->modify('+' . $minute . ' minutes')->format(\DATE_ATOM);
            $time = $times[$startsAt] ?? null;
            if ($time === null && $minute % 15 !== 8) {
                continue;
            }
            $change = ['people' => $people, 'startsAt' => $startsAt];
            $keeps = $this->change($change)->getStatusCode();
            self::assertSame($time['keepsTables'] ?? false, $keeps === 200, $startsAt);
            if ($time !== null && $time['suggestedTableIds'] !== []) {
                self::assertSame(200, $this->change([...$change, 'tableIds' => $time['suggestedTableIds']])->getStatusCode(), $startsAt);
            }
            self::assertSame($time !== null && ($time['keepsTables'] || $time['suggestedTableIds'] !== []), $time['free'] ?? false, $startsAt);
        }
    }

    public function testFreeTimesTakeAFixedNumberOfQueries(): void
    {
        $this->openOnSaturday();
        $queries = function (array $query): int {
            $before = \count($this->connection->statements);
            $times = self::json($this->route->freeTimes(self::CHANNEL, new Request(['day' => '2027-01-02', ...$query]), $this->context))['times'];
            self::assertGreaterThan(20, \count($times));

            return \count($this->connection->statements) - $before;
        };

        // Branch, time zone, settings, tables, uses; the two for hours and holidays go to the DAL.
        self::assertSame(5, $queries(['people' => '2']));
        $this->uses = array_fill(0, 60, self::use(self::TABLE_1, 'confirmed', '2027-01-02 19:00:00.000', '2027-01-02 21:00:00.000'));
        self::assertSame(5, $queries(['people' => '8']));
        // And the reservation with its tables and its last change.
        self::assertSame(8, $queries(['reservationId' => self::ID]));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function wrongQueries(): iterable
    {
        yield 'no day' => [['people' => '2'], 'day'];
        yield 'day that does not exist' => [['day' => '2027-02-30', 'people' => '2'], 'day'];
        yield 'no people' => [['day' => '2027-01-02'], 'people'];
        yield 'nobody' => [['day' => '2027-01-02', 'people' => '0'], 'people'];
        yield 'no id' => [['day' => '2027-01-02', 'reservationId' => 'x'], 'reservationId'];
        yield 'unknown field' => [['day' => '2027-01-02', 'people' => '2', 'until' => '2027-01-03'], '*'];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('wrongQueries')]
    public function testWrongFreeTimesNameTheField(array $query, string $field): void
    {
        $response = $this->route->freeTimes(self::CHANNEL, new Request($query), $this->context);

        self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID', $field], [...self::seen($response), self::json($response)['errors'][0]['meta']['field'] ?? null]);
    }

    public function testAWalkInIsSeatedInOneTransaction(): void
    {
        $this->openOnSaturday();
        $this->now = '2027-01-02T18:00:42Z';
        $this->openTheBook();
        $this->stateMachine->expects($this->once())->method('transition')->willReturnCallback(function (Transition $transition): StateMachineStateCollection {
            self::assertSame('seat', $transition->getTransitionName());
            self::assertNotContains('COMMIT', $this->connection->statements);

            return new StateMachineStateCollection();
        });

        self::assertSame(201, $this->walkIn(['until' => '2027-01-02T18:45:00Z', 'tableIds' => [self::TABLE_2]])->getStatusCode());
        $order = array_map($this->connection->position(...), ['BEGIN', 'FOR UPDATE', 'attempt_id = :attempt', 'AS table_id', 'INSERT INTO shopbite_reservation (', 'INSERT INTO shopbite_reservation_table_assignment', 'COMMIT']);
        self::assertNotContains(null, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
        self::assertSame($order[0] + 1, $order[1]);
        $inserted = $this->connection->parameters[$order[4]];
        self::assertSame(['2027-01-02 18:00:00.000', '2027-01-02 18:45:00.000', '', null], [$inserted['startsAt'], $inserted['endsAt'], $inserted['name'], $inserted['phone']]);
        self::assertSame(hex2bin(self::TABLE_2), $this->connection->parameters[$order[5]]['table']);
    }

    public function testAnEntryIsNotSeated(): void
    {
        $this->openOnSaturday();
        $this->stateMachine->expects($this->never())->method('transition');

        self::assertSame(201, $this->call('enter')->getStatusCode());
    }

    /**
     * Both tables: guests of a confirmed reservation come at 19:30, an hour and a half before 21:00.
     *
     * @return iterable<string, array{array<string, mixed>, array{int, ?string}}>
     */
    public static function walkIns(): iterable
    {
        $invalid = [400, 'SHOPBITE__RESERVATION_INVALID'];
        yield 'the next guests come before the planned end' => [['tableIds' => [self::TABLE_1]], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN']];
        yield 'any table' => [[], [409, 'SHOPBITE__RESERVATION_NO_TABLE']];
        yield 'until they come' => [['tableIds' => [self::TABLE_1], 'until' => '2027-01-02T18:30:00Z'], [201, null]];
        yield 'any table until they come' => [['until' => '2027-01-02T18:30:00Z'], [201, null]];
        yield 'a minute longer' => [['tableIds' => [self::TABLE_1], 'until' => '2027-01-02T18:31:00Z'], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN']];
        yield 'arrives after until' => [['until' => '2027-01-02T17:59:00Z'], [400, 'SHOPBITE__RESERVATION_OVER']];
        yield 'until now' => [['until' => '2027-01-02T18:00:00Z'], [400, 'SHOPBITE__RESERVATION_OVER']];
        yield 'longer than any visit' => [['until' => '2027-01-03T06:01:00Z'], $invalid];
        yield 'nobody' => [['people' => 0], $invalid];
        yield 'long name' => [['name' => str_repeat('x', 101)], $invalid];
        yield 'an entry sent as a walk-in' => [['startsAt' => '2027-01-02T18:00:00Z'], $invalid];
        yield 'no attempt' => [['attemptId' => null], $invalid];
    }

    /**
     * @param array<string, mixed> $body
     * @param array{int, ?string}  $expected
     */
    #[DataProvider('walkIns')]
    public function testWalkIn(array $body, array $expected): void
    {
        $this->openOnSaturday();
        $this->uses = [
            self::use(self::TABLE_1, 'confirmed', '2027-01-02 18:30:00.000', '2027-01-02 20:00:00.000'),
            self::use(self::TABLE_2, 'confirmed', '2027-01-02 18:30:00.000', '2027-01-02 20:00:00.000'),
        ];

        self::assertSame($expected, self::seen($this->walkIn($body)));
        if ($expected[0] !== 201) {
            self::assertSame([], $this->writes());
        }
    }

    public function testWalkInsKeepTheOpeningHours(): void
    {
        self::assertSame([400, 'SHOPBITE__RESERVATION_CLOSED'], self::seen($this->walkIn()));
        self::assertSame([], $this->writes());
    }

    public function testAWalkInSentAgainIsTheStoredOneWhateverHasHappened(): void
    {
        // They have left meanwhile, `until` has passed, it is closed and others have the table.
        $this->attempt = self::ID;
        $this->state = ReservationStates::SEATED;
        $this->freedAt = '2027-01-02 17:30:00.000';
        $this->uses = [self::use(self::TABLE_1, 'seated', '2027-01-02 17:30:00.000', '2027-01-02 20:00:00.000')];
        $this->stateMachine->expects($this->never())->method('transition');
        $response = $this->walkIn(['until' => '2027-01-02T17:00:00Z', 'tableIds' => [self::TABLE_1]]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([self::ID, '2027-01-02T18:30:00+01:00'], [self::json($response)['id'], self::json($response)['freedAt']]);
        self::assertSame([], $this->writes());
    }

    public function testRestoreGivesTheTableBackUnderTheLock(): void
    {
        $this->state = ReservationStates::CANCELLED;
        // Its own table may be switched off.
        $this->isActive = false;
        $this->stateMachine->expects($this->once())->method('transition')->with(self::callback(static fn (Transition $transition): bool => $transition->getTransitionName() === 'restore'));

        self::assertSame(200, $this->call('step', 'restore')->getStatusCode());
        $order = array_map($this->connection->position(...), ['FOR UPDATE', 'AS table_id', 'INSERT INTO shopbite_reservation_table_assignment', 'UPDATE shopbite_reservation SET revision', 'COMMIT']);
        self::assertNotContains(null, $order);
        self::assertNull($this->connection->parameters[$order[3]]['cancelled_at']);
        self::assertArrayHasKey('cancelled_at', $this->connection->parameters[$order[3]]);
        // The state machine writes this one.
        self::assertNull($this->connection->position('INSERT INTO state_machine_history'));
    }

    public function testWhoeverSitsDownIsNotFreed(): void
    {
        // Freed, then taken back through Shopware's own state route, which leaves the time there.
        $this->state = ReservationStates::CONFIRMED;
        $this->freedAt = '2027-01-02 17:55:00.000';

        self::assertSame(200, $this->call('step', 'seat')->getStatusCode());
        self::assertArrayHasKey('freed_at', $this->lastUpdate());
        self::assertNull($this->lastUpdate()['freed_at']);
    }

    public function testResumeTakesTheTableAgainAndIsInTheHistory(): void
    {
        $this->state = ReservationStates::SEATED;
        $this->freedAt = '2027-01-02 17:55:00.000';
        $this->stateMachine->expects($this->never())->method('transition');

        self::assertSame(200, $this->call('step', 'resume')->getStatusCode());
        $order = array_map($this->connection->position(...), ['FOR UPDATE', 'AS table_id', 'INSERT INTO shopbite_reservation_table_assignment', 'UPDATE shopbite_reservation SET revision', 'INSERT INTO state_machine_history', 'COMMIT']);
        self::assertNotContains(null, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
        self::assertArrayHasKey('freed_at', $this->connection->parameters[$order[3]]);
        self::assertNull($this->connection->parameters[$order[3]]['freed_at']);
        self::assertSame(['resume', self::USER], [$this->connection->parameters[$order[4]]['step'], bin2hex($this->connection->parameters[$order[4]]['user'])]);
    }

    public function testFreeIsInTheHistory(): void
    {
        $this->state = ReservationStates::SEATED;

        self::assertSame(200, $this->call('step', 'free')->getStatusCode());
        $note = $this->connection->position('INSERT INTO state_machine_history');
        self::assertNotNull($note);
        self::assertSame('free', $this->connection->parameters[$note]['step']);
    }

    /**
     * @return iterable<string, array{string, string, list<string>, array{int, ?string}}> step, end, tables it still has
     */
    public static function tapsTakenBack(): iterable
    {
        $end = '2027-01-02 20:00:00.000';
        $taken = [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'];
        yield 'restore, others have the table' => ['restore', $end, [self::TABLE_1], $taken];
        yield 'restore, the table is deleted' => ['restore', $end, [], $taken];
        yield 'restore after the planned end' => ['restore', '2027-01-02 17:30:00.000', [self::TABLE_1], [400, 'SHOPBITE__RESERVATION_OVER']];
        yield 'resume, others have the table' => ['resume', $end, [self::TABLE_1], $taken];
        yield 'resume, the table is deleted' => ['resume', $end, [], $taken];
        yield 'resume after the planned end, others have the table' => ['resume', '2027-01-02 17:30:00.000', [self::TABLE_1], $taken];
        yield 'resume after the planned end, the table is deleted' => ['resume', '2027-01-02 17:30:00.000', [], $taken];
    }

    /**
     * @param list<string>        $ownTables
     * @param array{int, ?string} $expected
     */
    #[DataProvider('tapsTakenBack')]
    public function testTakingBackATap(string $step, string $endsAt, array $ownTables, array $expected): void
    {
        $this->state = $step === 'restore' ? ReservationStates::CANCELLED : ReservationStates::SEATED;
        $this->freedAt = $step === 'restore' ? null : '2027-01-02 17:20:00.000';
        $this->endsAt = $endsAt;
        $this->ownTables = $ownTables;
        $this->uses = [self::use(self::TABLE_1, 'seated', '2027-01-02 17:25:00.000', '2027-01-02 22:00:00.000')];
        $response = $this->call('step', $step);

        self::assertSame($expected, self::seen($response));
        if ($expected[0] !== 200) {
            self::assertSame([], $this->writes());
        }
        if ($expected[0] === 409) {
            self::assertSame([self::TABLE_2], self::json($response)['errors'][0]['meta']['suggestedTableIds']);
            self::assertSame(200, $this->route->step(self::CHANNEL, self::ID, $step, self::body(['revision' => 3, 'tableIds' => [self::TABLE_2]]), $this->context)->getStatusCode());
        }
    }

    /**
     * Eight at two tables with four seats each. The second one was deleted, and its assignment with it.
     */
    #[TestWith(['restore'])]
    #[TestWith(['resume'])]
    public function testATapIsNotTakenBackAtOnlyAPartOfTheTables(string $step): void
    {
        $this->state = $step === 'restore' ? ReservationStates::CANCELLED : ReservationStates::SEATED;
        $this->freedAt = $step === 'restore' ? null : '2027-01-02 17:20:00.000';
        $this->people = 8;
        $refused = $this->call('step', $step);

        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($refused));
        $meta = self::json($refused)['errors'][0]['meta'];
        self::assertSame([[], [self::TABLE_1, self::TABLE_2]], [$meta['tableIds'], $meta['suggestedTableIds']]);
        self::assertSame([], $this->writes());
        // Squeezed in on purpose.
        self::assertSame(200, $this->route->step(self::CHANNEL, self::ID, $step, self::body(['revision' => 3, 'tableIds' => [self::TABLE_1]]), $this->context)->getStatusCode());
    }

    public function testSqueezedInGuestsWhoComeAfterAllSitDownWithoutNamingTheirTable(): void
    {
        $this->state = ReservationStates::NO_SHOW;
        $this->people = 5;

        self::assertSame(200, $this->call('step', 'seat')->getStatusCode());
    }

    /**
     * The newer guests are past their planned end, but have not left.
     */
    public function testGuestsAreNotResumedWhereOthersStillSit(): void
    {
        $this->openOnSaturday();
        $this->state = ReservationStates::SEATED;
        $this->freedAt = '2027-01-02 16:20:00.000';
        $this->uses = [self::use(self::TABLE_1, 'seated', '2027-01-02 16:25:00.000', '2027-01-02 17:55:00.000')];
        $refused = $this->call('step', 'resume');

        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($refused));
        $meta = self::json($refused)['errors'][0]['meta'];
        self::assertSame([[self::TABLE_1], [self::TABLE_2], [self::TABLE_2]], [$meta['tableIds'], $meta['suggestedTableIds'], array_column($meta['freeTables'], 'id')]);
        self::assertSame([], $this->writes());
        // New guests can have the table as before.
        self::assertSame(201, $this->walkIn(['tableIds' => [self::TABLE_1]])->getStatusCode());
    }

    public function testAnIntegrationIsTheAuthorInTheHistory(): void
    {
        $this->state = ReservationStates::SEATED;
        $this->context = new Context(new AdminApiSource(null, self::USER));

        self::assertSame(200, $this->call('step', 'free')->getStatusCode());
        $note = $this->connection->position('INSERT INTO state_machine_history');
        self::assertNotNull($note);
        self::assertStringContainsString('integration_id', $this->connection->statements[$note]);
        self::assertSame([null, hex2bin(self::USER)], [$this->connection->parameters[$note]['user'], $this->connection->parameters[$note]['integration'] ?? null]);
    }

    public function testFreeTimesMarkWhereGuestsStillSit(): void
    {
        $this->openOnSaturday();
        // Both tables, planned until 18:50 in Berlin; it is 19:00.
        $this->uses = [
            self::use(self::TABLE_1, 'seated', '2027-01-02 16:00:00.000', '2027-01-02 17:50:00.000'),
            self::use(self::TABLE_2, 'seated', '2027-01-02 16:00:00.000', '2027-01-02 17:50:00.000'),
        ];
        $times = array_column(self::json($this->route->freeTimes(self::CHANNEL, new Request(['day' => '2027-01-02', 'people' => '2']), $this->context))['times'], 'stillSeated', 'startsAt');

        self::assertSame([true, true, false], [$times['2027-01-02T19:00:00+01:00'], $times['2027-01-02T21:45:00+01:00'], $times['2027-01-02T22:00:00+01:00']]);
    }

    public function testFreeTimesReadTheUsesFromTheFirstStartToTheLastEnd(): void
    {
        $this->openOnSaturday();
        $this->route->freeTimes(self::CHANNEL, new Request(['day' => '2027-01-02', 'people' => '2']), $this->context);
        $uses = $this->connection->position('AS table_id');

        self::assertNotNull($uses);
        // Now less the longest visit and stay, and 23:45 in Berlin with its two hours.
        self::assertSame(['2027-01-02 03:00:00.000', '2027-01-03 00:45:00.000'], [$this->connection->parameters[$uses]['earliest'], $this->connection->parameters[$uses]['to']]);
    }

    public function testTheStepsOfAnAnswerKnowTheDayOfTheRestaurant(): void
    {
        $this->state = ReservationStates::SEATED;
        $this->freedAt = '2027-01-02 19:00:00.000';
        $steps = [];
        foreach (['2027-01-02T22:59:59Z', '2027-01-02T23:30:00Z'] as $now) {
            $this->now = $now;
            $this->openTheBook();
            $steps[] = self::json($this->call('days'))['reservations'][0]['steps'];
        }

        self::assertSame([['resume'], []], $steps);
    }

    public function testWhoChangedTheStateIsNotWhoFreedTheTable(): void
    {
        $this->call('days');
        $changes = $this->connection->position('FROM state_machine_history h');

        self::assertNotNull($changes);
        self::assertStringContainsString('AND h.from_state_id <> h.to_state_id ORDER BY', $this->connection->statements[$changes]);
    }

    public function testTheDayOfTheVisitIsTheOneOfTheRestaurant(): void
    {
        // 23:30 UTC is half past midnight on the next day in Berlin.
        $this->state = ReservationStates::SEATED;
        $this->freedAt = '2027-01-02 19:00:00.000';
        foreach (['2027-01-02T22:59:59Z' => [200, null], '2027-01-02T23:30:00Z' => [400, 'SHOPBITE__RESERVATION_OVER']] as $now => $expected) {
            $this->now = $now;
            $this->openTheBook();

            self::assertSame($expected, self::seen($this->call('step', 'resume')));
        }
    }

    public function testTheSettingsNameWhatIsNewOnlyWhileTheBookIsOn(): void
    {
        self::assertSame(['freeTimes', 'walkIn', 'restore', 'resume', 'requests', 'push', 'pushCancelled'], self::json($this->call('settings'))['features'] ?? null);
        $this->mode = 'off';
        self::assertSame(['reservations', 'durations', 'deleteAfterDays', 'deletion'], array_keys(self::json($this->call('settings'))));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function walkIn(array $body = []): JsonResponse
    {
        return $this->route->walkIn(self::CHANNEL, self::body(['attemptId' => 'attempt-2', 'people' => 2, ...$body]), $this->context);
    }

    public function testARequestIsConfirmedAtTheTableItHolds(): void
    {
        $this->asked('2027-01-02 20:30:00.000');

        self::assertSame(200, $this->call('step', 'confirm')->getStatusCode());
        // It cannot have lost it, so nobody asks.
        self::assertNull($this->connection->position('AS table_id'));
        self::assertNull($this->lastUpdate()['hold_until']);
    }

    public function testALateAnswerTakesTheTableOnlyWhenItIsFree(): void
    {
        $this->asked('2027-01-02 17:00:00.000');
        self::assertSame(200, $this->call('step', 'confirm')->getStatusCode());

        $this->uses = [self::use(self::TABLE_1, 'confirmed', '2027-01-02 21:00:00.000', '2027-01-02 23:00:00.000')];
        self::assertSame([409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'], self::seen($this->call('step', 'confirm')));
        self::assertSame(200, $this->route->step(self::CHANNEL, self::ID, 'confirm', self::body(['revision' => 3, 'tableIds' => [self::TABLE_2]]), $this->context)->getStatusCode());
    }

    public function testADeclinedRequestIsDeletedLikeACancelledOne(): void
    {
        $this->asked('2027-01-02 20:30:00.000');

        self::assertSame(200, $this->call('step', 'decline')->getStatusCode());
        self::assertSame([null, '2027-01-02 18:00:00.000'], [$this->lastUpdate()['hold_until'], $this->lastUpdate()['cancelled_at']]);
    }

    public function testAMoveNeverHoldsTheTableUntilTheVisit(): void
    {
        $this->openOnSaturday();
        $this->asked('2027-01-02 20:30:00.000');
        $move = fn (string $startsAt): int => $this->route->step(self::CHANNEL, self::ID, 'move', self::body(['revision' => 3, 'startsAt' => $startsAt]), $this->context)->getStatusCode();

        self::assertSame(200, $move('2027-01-02T20:00:00Z'));
        self::assertSame('2027-01-02 19:30:00.000', $this->lastUpdate()['hold_until']);
        self::assertSame(200, $move('2027-01-02T22:00:00Z'));
        self::assertArrayNotHasKey('hold_until', $this->lastUpdate(), 'later: the guest was told the time');
    }

    public function testAMoveToTheOpeningHoldsTheTableUntilTheVisit(): void
    {
        // Now is 18:00 UTC, 19:00 in Berlin: closed until 21:00.
        $this->open(6, '21:00', '24:00');
        $this->asked('2027-01-02 21:00:00.000');
        $move = fn (string $startsAt): int => $this->route->step(self::CHANNEL, self::ID, 'move', self::body(['revision' => 3, 'startsAt' => $startsAt]), $this->context)->getStatusCode();

        self::assertSame(200, $move('2027-01-02T20:15:00Z'));
        self::assertSame('2027-01-02 20:15:00.000', $this->lastUpdate()['hold_until']);
        self::assertSame(200, $move('2027-01-02T21:15:00Z'));
        self::assertSame('2027-01-02 20:45:00.000', $this->lastUpdate()['hold_until']);
    }

    public function testOnlyWhatWasAskedForOnlineSaysSo(): void
    {
        self::assertArrayNotHasKey('request', self::json($this->call('days'))['reservations'][0]);
        $this->asked('2027-01-02 20:30:00.000');
        self::assertSame(['holdUntil' => '2027-01-02T21:30:00+01:00', 'cancelledBy' => null, 'sameNumber' => 0], self::json($this->call('days'))['reservations'][0]['request']);
    }

    public function testTheStaffSeesHowManyOtherRequestsHaveTheNumber(): void
    {
        $this->asked('2027-01-02 20:30:00.000');
        $this->phones = [self::ID => '0456', 'c2' => '+49 456', 'c3' => '0049 (0)456', 'c4' => '456', 'c5' => '0457'];
        $request = fn (): array => self::json($this->call('days'))['reservations'][0]['request'];

        self::assertSame(2, $request()['sameNumber']);
        $this->holdUntil = '2027-01-02 17:00:00.000';
        self::assertSame(2, $request()['sameNumber'], 'expired');
        $this->state = ReservationStates::CONFIRMED;
        self::assertSame(['holdUntil' => null, 'cancelledBy' => null, 'sameNumber' => null], $request(), 'confirmed past the plugin, its hold time is still stored');
    }

    public function testAMoveToATimeThatHasBegunEndsTheHoldTime(): void
    {
        $this->openOnSaturday();
        $this->asked('2027-01-02 20:30:00.000');
        $move = fn (string $startsAt): int => $this->route->step(self::CHANNEL, self::ID, 'move', self::body(['revision' => 3, 'startsAt' => $startsAt]), $this->context)->getStatusCode();

        // Now is 18:00.
        foreach (['18:15', '18:00', '17:30'] as $time) {
            self::assertSame(200, $move('2027-01-02T' . $time . ':00Z'));
            self::assertSame('2027-01-02 ' . $time . ':00.000', $this->lastUpdate()['hold_until']);
        }
    }

    public function testRequestsSayWhenTheListWasCut(): void
    {
        self::assertFalse(self::json($this->call('requests'))['truncated']);
        $this->unanswered = 101;
        self::assertTrue(self::json($this->call('requests'))['truncated']);
        $query = $this->connection->statements[(int) $this->connection->position('ORDER BY (s.technical_name = :requested')];
        self::assertStringContainsString('LIMIT 101', $query);
    }

    /**
     * A request of a guest for 21:00 to 23:00 UTC.
     */
    private function asked(string $holdUntil): void
    {
        [$this->state, $this->holdUntil, $this->startsAt, $this->endsAt] = [ReservationStates::REQUESTED, $holdUntil, '2027-01-02 21:00:00.000', '2027-01-02 23:00:00.000'];
    }

    /**
     * @return array<string, mixed>
     */
    private function lastUpdate(): array
    {
        $updates = array_filter($this->connection->statements, static fn (string $sql): bool => str_starts_with($sql, 'UPDATE shopbite_reservation SET'));

        return $this->connection->parameters[array_key_last($updates) ?? self::fail('No update.')];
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
            'requests' => $this->route->requests(self::CHANNEL, $this->context),
            'freeTables' => $this->route->freeTables(self::CHANNEL, new Request(['reservationId' => self::ID]), $this->context),
            'enter' => $this->route->enter(self::CHANNEL, self::body(['attemptId' => 'attempt-1', 'people' => 2, 'startsAt' => '2027-01-02T20:00:00Z', 'name' => 'Anna Muster']), $this->context),
            'freeTimes' => $this->route->freeTimes(self::CHANNEL, new Request(['day' => '2027-01-02', 'reservationId' => self::ID]), $this->context),
            'walkIn' => $this->walkIn(),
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
                'minimum_notice_minutes' => '120',
                'days_ahead' => '60',
                'last_arrival_minutes' => '60',
                'largest_online_group' => '9',
                'hold_minutes' => '120',
            ],
            str_contains($sql, 'attempt_id = :attempt') => $this->attempt,
            str_contains($sql, 'AS table_id') => $this->uses,
            str_contains($sql, 'r.phone') => $this->phones,
            str_contains($sql, 'ORDER BY (s.technical_name') => array_fill(0, $this->unanswered, hex2bin(self::ID)),
            str_contains($sql, 'SELECT r.*') => [[
                'id' => hex2bin(self::ID),
                'revision' => '3',
                'last_step' => null,
                'state' => $this->state,
                'day' => '2027-01-02',
                'starts_at' => $this->startsAt,
                'ends_at' => $this->endsAt,
                'freed_at' => $this->freedAt,
                'people' => (string) $this->people,
                'name' => 'Anna Muster',
                'phone' => '0456',
                'note' => 'Window',
                'is_online' => $this->holdUntil === null ? '0' : '1',
                'hold_until' => $this->holdUntil,
                'cancelled_by' => null,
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
        $repository->method('search')->willReturn(new EntitySearchResult($collection->first()?->getApiAlias() ?? 'entity', 0, $collection, null, new Criteria(), Context::createDefaultContext()));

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
