<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\Reservation\Guest\GuestCode;
use ShopBite\Reservation\Guest\GuestDesk;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\Guest\SalesChannel\CustomerReservationRoute;
use ShopBite\Reservation\Guest\SalesChannel\GuestReservationRoute;
use ShopBite\Reservation\ReservationSettings;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The guest routes with everything behind them but the database: the table in the doc comment of
 * GuestDesk, and what the answers say, with the code and to the customer who was logged in. Two guests at once: tests/EndToEnd/reservations.mjs.
 */
#[CoversClass(GuestReservationRoute::class)]
#[CoversClass(CustomerReservationRoute::class)]
#[CoversClass(GuestDesk::class)]
#[UsesNamespace('ShopBite')]
class GuestReservationRouteTest extends TestCase
{
    use GuestDeskFixture;

    private const string CHANNEL = '0190000000007000800000000000b001';
    private const string ID = '0190000000007000800000000000c001';
    private const string CUSTOMER = '0190000000007000800000000000f001';
    private const string TABLE_1 = '0190000000007000800000000000d001';
    private const string TABLE_2 = '0190000000007000800000000000d002';
    private const string ROOM = '0190000000007000800000000000e001';
    private const array REQUEST = ['attemptId' => 'Zk3f0aQ9_sX-81mPq7Tr', 'people' => 2, 'startsAt' => '2027-01-02T19:00:00+01:00', 'name' => 'Anna Muster', 'phone' => '030 1234567', 'note' => 'Window'];

    private string $mode = 'online';
    /** @var array<string, ?string> */
    private array $reservation = [];
    private bool $isStored = false;
    private bool $isBookFromTheLockOn = false;
    private int $openRequests = 0;
    /** @var array<string, string> the numbers of the unanswered requests by id */
    private array $phones = [];
    /** @var list<array<string, ?string>> */
    private array $uses = [];
    private ?string $overLimit = null;
    /** @var list<string> */
    private array $limits = [];
    /** @var list<string> */
    private array $transitions = [];
    /** Who is logged in. */
    private ?CustomerEntity $customer = null;
    /** Whose the stored reservation is. */
    private ?string $linked = null;
    private bool $isLinkGoneFromTheLockOn = false;
    private bool $isAccountDeleted = false;
    private FakeConnection $connection;
    private CustomerReservationRoute $account;
    private GuestReservationRoute $route;
    private GuestDesk $desk;

    protected function setUp(): void
    {
        $this->connection = new FakeConnection($this->read(...));
        $limiter = $this->createStub(RateLimiter::class);
        $limiter->method('ensureAccepted')->willReturnCallback(function (string $limit): void {
            $this->limits[] = $limit;
            if ($limit === $this->overLimit) {
                throw new RateLimitExceededException(time() + 60);
            }
        });
        $stateMachine = $this->createStub(StateMachineRegistry::class);
        $stateMachine->method('transition')->willReturnCallback(function (Transition $transition): StateMachineStateCollection {
            $this->transitions[] = $transition->getTransitionName();
            $this->reservation['state'] = 'cancelled';

            return new StateMachineStateCollection();
        });
        // Saturday 17:00-22:00, the next open day is the Monday after.
        $hours = new BusinessHourCollection();
        foreach ([[6, '17:00', '22:00'], [1, '17:00', '22:00']] as [$day, $opens, $closes]) {
            $hour = new BusinessHourEntity();
            $hour->setUniqueIdentifier('day' . $day);
            $hour->assign(['dayOfWeek' => $day, 'openingTime' => $opens, 'closingTime' => $closes]);
            $hours->add($hour);
        }
        $this->desk = $this->guestDesk($this->connection, $hours, $limiter, $stateMachine, new MockClock('2027-01-02T12:00:00+01:00'));
        $devices = $this->guestDevices($this->desk, $this->connection, $limiter, new MockClock('2027-01-02T12:00:00+01:00'));
        $this->route = new GuestReservationRoute($this->desk, new GuestLimits($limiter), $devices);
        $this->account = new CustomerReservationRoute($this->desk, new GuestLimits($limiter), $devices);
    }

    public function testEveryRouteIsAPostSoThatNoCodeIsInAnAddress(): void
    {
        $class = new \ReflectionClass(GuestReservationRoute::class);

        self::assertSame(['POST'], $class->getAttributes(Route::class)[0]->getArguments()['methods']);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                self::assertArrayNotHasKey('methods', $attribute->getArguments());
                self::assertStringNotContainsString('{', $attribute->getArguments()['path']);
            }
        }
    }

    public function testTheFormKnowsTheLargestTableAndIsThereOnlyForGuests(): void
    {
        self::assertSame(['largestGroup' => 4, 'daysAhead' => 60], $this->desk->form(self::CHANNEL));
        foreach (['off', 'book'] as $this->mode) {
            self::assertNull($this->desk->form(self::CHANNEL));
        }
    }

    public function testTheConfigAnswersWhileAnUpdateHasNotCreatedTheTables(): void
    {
        $missing = new FakeConnection(static fn (): never => throw new TableNotFoundException(new class ('', '42S02', 1146) extends AbstractException {}, null));

        self::assertNull($this->guestDesk($missing)->form(self::CHANNEL));
        self::assertFalse(ReservationSettings::fromRow(['mode' => 'book', 'durations' => '[{"upToPeople":null,"minutes":90}]', 'delete_after_days' => '30', 'tables_revision' => '1', 'last_deletion_at' => null, 'created_at' => '2027-01-01 12:00:00.000'])->isOnline());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routes(): iterable
    {
        yield 'options' => ['options'];
        yield 'request' => ['request'];
        yield 'status' => ['status'];
        yield 'cancel' => ['cancel'];
    }

    #[DataProvider('routes')]
    public function testOffIsOffForEverything(string $route): void
    {
        $this->mode = 'off';
        $this->isStored = true;

        self::assertSame([409, 'SHOPBITE__RESERVATIONS_OFF'], self::seen($this->call($route)));
        self::assertSame([], $this->writes());
    }

    public function testBackToTheBookOnlyNewRequestsAreOff(): void
    {
        $this->mode = 'book';
        foreach (['options', 'request'] as $route) {
            self::assertSame([409, 'SHOPBITE__RESERVATIONS_OFF'], self::seen($this->call($route)));
        }
        self::assertSame([], $this->writes());
        self::assertSame(['shopbite_reservation_ask', 'shopbite_reservation_ask'], $this->limits);

        $this->isStored = true;
        $this->reservation = ['state' => 'confirmed'];
        self::assertSame([200, 'confirmed'], [$this->call('request')->getStatusCode(), self::json($this->call('request'))['state']]);
        self::assertSame('confirmed', self::json($this->call('status'))['state']);
        self::assertSame('cancelled', self::json($this->call('cancel'))['state']);
        self::assertSame(['cancel'], $this->transitions);
    }

    public function testBackToTheBookWhileARequestWaitsForTheLock(): void
    {
        $this->isBookFromTheLockOn = true;

        self::assertSame([409, 'SHOPBITE__RESERVATIONS_OFF'], self::seen($this->call('request')));
        self::assertNull($this->connection->position('INSERT INTO shopbite_reservation ('));
    }

    #[DataProvider('routes')]
    public function testTheLimitComesBeforeAnythingIsRead(string $route): void
    {
        $this->overLimit = 'shopbite_reservation_ask';
        $response = $this->call($route);

        self::assertSame([429, 'SHOPBITE__RESERVATION_TOO_MANY_REQUESTS'], self::seen($response));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertGreaterThan(50, (int) $response->headers->get('Retry-After'));
        self::assertSame([], $this->connection->statements);
    }

    public function testARequestIsStoredUnderTheLockAndNamesItsTable(): void
    {
        $response = $this->call('request');
        $answer = self::json($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(self::ID, new GuestCode('secret')->reservationId($answer['code']));
        self::assertSame([
            'state' => 'requested',
            'timeZone' => 'Europe/Berlin',
            'day' => '2027-01-02',
            'startsAt' => '2027-01-02T19:00:00+01:00',
            'endsAt' => '2027-01-02T21:00:00+01:00',
            'people' => 2,
            'tables' => [['name' => 'T1', 'roomName' => 'R']],
            'holdUntil' => '2027-01-02T18:30:00+01:00',
            'canCancel' => true,
        ], \array_slice($answer, 1));

        $insert = (int) $this->connection->position('INSERT INTO shopbite_reservation (');
        self::assertGreaterThan($this->connection->position('BEGIN'), $insert);
        self::assertLessThan($this->connection->position('COMMIT'), $insert);
        $stored = $this->connection->parameters[$insert];
        self::assertSame(['requested', '2027-01-02 17:30:00.000', 1], [$stored['state'], $stored['holdUntil'], $stored['isOnline']]);
        // The calendar is read before the lock, because the staff waits for it.
        self::assertSame(['shopbite_reservation_ask', 'shopbite_reservation_send', 'shopbite_reservation_send_daily'], $this->limits);
    }

    public function testTheSameAttemptIsTheSameReservationWhateverElseIsSent(): void
    {
        $this->isStored = true;
        $this->reservation = ['state' => 'declined'];
        $response = $this->call('request', ['people' => 400, 'startsAt' => '2030-01-02T19:00:00+01:00']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('declined', self::json($response)['state']);
        self::assertSame(self::ID, new GuestCode('secret')->reservationId(self::json($response)['code']));
        self::assertSame(['shopbite_reservation_ask'], $this->limits);
        self::assertSame([], $this->writes());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}> body, reason
     */
    public static function refusedWithoutTheLock(): iterable
    {
        yield 'group too large' => [['people' => 5], 'groupTooLarge'];
        yield 'too soon' => [['startsAt' => '2027-01-02T13:00:00+01:00'], null];
        yield 'closed' => [['startsAt' => '2027-01-02T23:00:00+01:00'], null];
        yield 'too far' => [['startsAt' => '2027-06-05T19:00:00+02:00'], 'nothingFree'];
        yield 'room that is not there' => [['roomId' => self::ID], null];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedWithoutTheLock')]
    public function testWhatIsNotOfferedIsRefusedWithoutTheLockAndTheLimit(array $body, ?string $reason): void
    {
        $response = $this->call('request', $body);

        self::assertSame([409, 'SHOPBITE__RESERVATION_NOT_AVAILABLE'], self::seen($response));
        self::assertSame($reason, self::meta($response)['reason']);
        self::assertSame($reason === null, self::meta($response)['options'] !== []);
        self::assertSame(['shopbite_reservation_ask'], $this->limits);
        self::assertNull($this->connection->position('BEGIN'));
    }

    public function testATakenTimeIsRefusedWithTheNearestOnes(): void
    {
        // Both tables until 20:00: the first free start is then.
        $this->uses = [self::use(self::TABLE_1), self::use(self::TABLE_2)];
        $meta = self::meta($this->call('request'));

        self::assertSame(['taken', null], [$meta['wished'], $meta['reason']]);
        self::assertSame(['20:00', '20:30', '21:00'], array_map(static fn (array $option): string => substr($option['startsAt'], 11, 5), $meta['options']));
        self::assertSame(['day' => '2027-01-02', 'startsAt' => '2027-01-02T20:00:00+01:00', 'endsAt' => '2027-01-02T22:00:00+01:00', 'room' => ['id' => self::ROOM, 'name' => 'R'], 'table' => ['name' => 'T1']], $meta['options'][0]);
    }

    public function testAFullDesk(): void
    {
        $this->openRequests = 20;
        $full = $this->call('request');

        self::assertSame([409, 'SHOPBITE__RESERVATION_NOT_AVAILABLE'], self::seen($full));
        self::assertSame('tooManyRequests', self::meta($full)['reason']);
        self::assertSame(['shopbite_reservation_ask'], $this->limits);
        self::assertSame([], $this->writes());
    }

    public function testNoAnswerToAGuestDependsOnTheTelephoneNumber(): void
    {
        $answers = [];
        foreach ([[], ['0190000000007000800000000000c002' => '+49 30 1234567', '0190000000007000800000000000c003' => '030/1234567']] as $this->phones) {
            foreach (['request', 'status', 'options'] as $route) {
                $response = $this->call($route);
                // The id behind the code is random.
                $answers[$route][] = [$response->getStatusCode(), array_diff_key(self::json($response), ['code' => true])];
            }
        }

        foreach ($answers as $route => [$without, $with]) {
            self::assertSame($without, $with, $route);
        }
        self::assertSame(201, $answers['request'][0][0]);
    }

    public function testTooManyRequestsOfOneClient(): void
    {
        $this->overLimit = 'shopbite_reservation_send_daily';

        self::assertSame([429, 'SHOPBITE__RESERVATION_TOO_MANY_REQUESTS'], self::seen($this->call('request')));
        self::assertNull($this->connection->position('BEGIN'));
    }

    public function testOptions(): void
    {
        $wished = self::json($this->call('options'));
        self::assertSame(['free', null, 1], [$wished['wished'], $wished['reason'], \count($wished['options'])]);

        // Closed on Sunday: the same time on the next open days.
        $sunday = self::json($this->call('options', ['day' => '2027-01-03']));
        self::assertSame('closed', $sunday['wished']);
        self::assertSame(['2027-01-04T19:00:00+01:00', '2027-01-09T19:00:00+01:00', '2027-01-11T19:00:00+01:00'], array_column($sunday['options'], 'startsAt'));

        $large = self::json($this->call('options', ['people' => 5]));
        self::assertSame([null, [], 'groupTooLarge'], [$large['wished'], $large['options'], $large['reason']]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function wrongBodies(): iterable
    {
        yield 'no day' => ['options', ['day' => null], 'day'];
        yield 'no time' => ['options', ['time' => '24:00'], 'time'];
        yield 'nobody' => ['options', ['people' => 0], 'people'];
        yield 'a note that is too long' => ['request', ['note' => str_repeat('x', 201)], 'note'];
        yield 'no code' => ['status', ['code' => ''], 'code'];
        yield 'a book as code' => ['cancel', ['code' => str_repeat('x', 101)], 'code'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrongBodies')]
    public function testWrongBodyNamesTheField(string $route, array $body, string $field): void
    {
        $response = $this->call($route, $body);

        self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($response));
        self::assertSame($field, self::meta($response)['field']);
    }

    /**
     * @return iterable<string, array{array<string, ?string>, array{string, int, bool}}> stored, then state, tables, can be cancelled
     */
    public static function shownStates(): iterable
    {
        yield 'requested' => [['state' => 'requested'], ['requested', 1, true]];
        yield 'the hold time is over, nobody has written it down' => [['state' => 'requested', 'hold_until' => '2027-01-02 11:00:00.000'], ['expired', 0, true]];
        yield 'expired' => [['state' => 'expired', 'hold_until' => '2027-01-02 10:00:00.000'], ['expired', 0, true]];
        yield 'confirmed' => [['state' => 'confirmed'], ['confirmed', 1, true]];
        yield 'declined' => [['state' => 'declined'], ['declined', 0, false]];
        yield 'cancelled' => [['state' => 'cancelled'], ['cancelled', 0, false]];
        yield 'seated' => [['state' => 'seated'], ['confirmed', 1, false]];
        yield 'freed' => [['state' => 'seated', 'freed_at' => '2027-01-02 10:00:00.000'], ['over', 0, false]];
        yield 'no-show' => [['state' => 'no_show'], ['over', 0, false]];
        yield 'over' => [['state' => 'confirmed', 'starts_at' => '2027-01-02 09:00:00.000', 'ends_at' => '2027-01-02 11:00:00.000'], ['over', 0, false]];
    }

    /**
     * @param array<string, ?string>   $stored
     * @param array{string, int, bool} $expected
     */
    #[DataProvider('shownStates')]
    public function testStatus(array $stored, array $expected): void
    {
        $this->reservation = $stored;
        $response = $this->call('status');
        $answer = self::json($response);

        self::assertSame($expected, [$answer['state'], \count($answer['tables']), $answer['canCancel']]);
        foreach (['Anna', '1234567', 'Window', 'code', self::ID] as $secret) {
            self::assertStringNotContainsString($secret, (string) $response->getContent());
        }
    }

    public function testAWrongCodeAndOneOfNothingGetTheSameAnswer(): void
    {
        $wrong = $this->call('status', ['code' => str_repeat('A', 43)]);
        $this->reservation = ['id' => null];
        $deleted = $this->call('status');

        self::assertSame([404, 'SHOPBITE__RESERVATION_NOT_FOUND'], self::seen($wrong));
        self::assertSame($wrong->getContent(), $deleted->getContent());
    }

    public function testTheGuestCancels(): void
    {
        $this->reservation = ['state' => 'confirmed'];
        $first = $this->call('cancel');
        $again = $this->call('cancel');

        self::assertSame([200, 'cancelled'], [$first->getStatusCode(), self::json($first)['state']]);
        self::assertSame($first->getContent(), $again->getContent());
        self::assertSame(['cancel'], $this->transitions);
        $update = $this->connection->parameters[(int) $this->connection->position('UPDATE shopbite_reservation SET')];
        self::assertSame(['guest', null, '2027-01-02 11:00:00.000'], [$update['cancelled_by'], $update['hold_until'], $update['cancelled_at']]);
    }

    /**
     * The staff waits for the same lock.
     */
    public function testNoLockWhenThereIsNothingToCancel(): void
    {
        foreach ([['state' => 'cancelled'], ['state' => 'declined'], ['state' => 'seated'], ['id' => null]] as $this->reservation) {
            $this->call('cancel');
        }

        self::assertNull($this->connection->position('BEGIN'));
    }

    public function testNoCancellationOnceTheVisitHasBegun(): void
    {
        $this->reservation = ['state' => 'confirmed', 'starts_at' => '2027-01-02 11:00:00.000', 'ends_at' => '2027-01-02 13:00:00.000'];
        $response = $this->call('cancel');

        self::assertSame([409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'], self::seen($response));
        self::assertSame('confirmed', self::meta($response)['reservation']['state']);
        self::assertStringNotContainsString('Anna', (string) $response->getContent());
        self::assertSame([], $this->transitions);
    }

    public function testTheAccountNeedsALoginWithAnAccount(): void
    {
        $route = new \ReflectionClass(CustomerReservationRoute::class)->getAttributes(Route::class)[0]->getArguments();

        self::assertTrue($route['defaults'][PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED]);
        self::assertArrayNotHasKey(PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED_ALLOW_GUEST, $route['defaults']);
        self::assertSame(['POST'], $route['methods']);
    }

    public function testARequestBelongsToWhoeverIsLoggedIn(): void
    {
        $without = $this->call('request');
        $plain = (int) $this->connection->position('INSERT INTO shopbite_reservation (');
        self::assertStringNotContainsString('customer', implode(' ', $this->connection->statements));
        self::assertArrayNotHasKey('customer', $this->connection->parameters[$plain]);

        $this->connection->statements = $this->connection->parameters = [];
        $this->logIn();
        $with = $this->call('request');
        $insert = (int) $this->connection->position('INSERT INTO shopbite_reservation (');
        self::assertStringContainsString(', customer_id) SELECT', $this->connection->statements[$insert]);
        self::assertStringContainsString(':now, :customer FROM', $this->connection->statements[$insert]);
        self::assertSame(hex2bin(self::CUSTOMER), $this->connection->parameters[$insert]['customer']);
        // Right after the lock of the book: a read before it would show the account as it was then.
        self::assertSame((int) $this->connection->position('FOR UPDATE') + 1, $this->connection->position('FROM customer'));

        // The answer is the same; only the id behind the code is random.
        self::assertSame($without->getStatusCode(), $with->getStatusCode());
        self::assertSame(\array_slice(self::json($without), 1), \array_slice(self::json($with), 1));
    }

    public function testNoLinkForACustomerWithoutAnAccountOrOneDeletedMeanwhile(): void
    {
        foreach ([[true, false], [false, true]] as [$isGuest, $this->isAccountDeleted]) {
            $this->connection->statements = $this->connection->parameters = [];
            $this->logIn($isGuest);

            self::assertSame(201, $this->call('request')->getStatusCode());
            self::assertStringNotContainsString('customer', $this->connection->statements[(int) $this->connection->position('INSERT INTO shopbite_reservation (')]);
        }
    }

    public function testTheBodyNamesNoCustomer(): void
    {
        foreach (['customerId', 'customer_id', 'customer'] as $field) {
            self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($this->call('request', [$field => self::CUSTOMER])));
            self::assertSame([400, 'SHOPBITE__RESERVATION_INVALID'], self::seen($this->callAccount('list', body: [$field => self::CUSTOMER])));
        }
    }

    public function testAnAttemptSentAgainAfterALoginIsNotTakenOver(): void
    {
        $this->isStored = true;
        $this->logIn();

        self::assertSame(200, $this->call('request')->getStatusCode());
        self::assertSame([], $this->writes());
    }

    public function testTheListOfTheAccount(): void
    {
        $this->linked = self::CUSTOMER;
        $response = $this->callAccount('list');

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame([
            'total' => 41,
            'upcoming' => 3,
            'page' => 1,
            'limit' => 20,
            'reservations' => [[
                'id' => self::ID,
                'isUpcoming' => true,
                'state' => 'requested',
                'timeZone' => 'Europe/Berlin',
                'day' => '2027-01-02',
                'startsAt' => '2027-01-02T19:00:00+01:00',
                'endsAt' => '2027-01-02T21:00:00+01:00',
                'people' => 2,
                'tables' => [['name' => 'T1', 'roomName' => 'R']],
                'holdUntil' => '2027-01-02T18:30:00+01:00',
                'canCancel' => true,
            ]],
        ], self::json($response));
        foreach (['COUNT(*) AS total', 'SELECT r.id FROM'] as $query) {
            $index = (int) $this->connection->position($query);
            self::assertStringContainsString('WHERE r.customer_id = :customer AND r.sales_channel_id = :channel', $this->connection->statements[$index]);
            self::assertSame([hex2bin(self::CUSTOMER), hex2bin(self::CHANNEL)], [$this->connection->parameters[$index]['customer'], $this->connection->parameters[$index]['channel']]);
        }

        $this->connection->statements = [];
        self::assertSame([3, 50], [self::json($this->callAccount('list', body: ['page' => 3, 'limit' => 50]))['page'], self::json($this->callAccount('list', body: ['page' => 3, 'limit' => 50]))['limit']]);
        self::assertStringEndsWith('LIMIT 50 OFFSET 100', $this->connection->statements[(int) $this->connection->position('SELECT r.id FROM')]);
        foreach ([['page' => 0], ['page' => 1001], ['limit' => 0], ['limit' => 51], ['limit' => '20']] as $body) {
            $wrong = $this->callAccount('list', body: $body);
            self::assertSame([400, array_key_first($body)], [$wrong->getStatusCode(), self::meta($wrong)['field']]);
        }
    }

    /**
     * @param array<string, ?string>   $stored
     * @param array{string, int, bool} $expected
     */
    #[DataProvider('shownStates')]
    public function testTheAccountShowsAndCancelsWhatTheCodeDoes(array $stored, array $expected): void
    {
        $this->linked = self::CUSTOMER;
        $own = ['id' => self::ID, 'isUpcoming' => $expected[2] || $expected[0] === 'confirmed'];
        $this->reservation = $stored;
        $byCode = self::json($this->call('status'));
        self::assertSame([...$own, ...$byCode], self::json($this->callAccount('status')));
        self::assertSame([...$own, ...$byCode], self::json($this->callAccount('list'))['reservations'][0]);

        $cancelled = $this->call('cancel');
        $this->reservation = $stored;
        $inAccount = $this->callAccount('cancel');
        self::assertSame(self::seen($cancelled), self::seen($inAccount));
        self::assertCount($expected[2] ? 2 : 0, $this->transitions);
        if ($cancelled->getStatusCode() === 200) {
            self::assertSame(['id' => self::ID, 'isUpcoming' => false, ...self::json($cancelled)], self::json($inAccount));
        } else {
            self::assertSame([...$own, ...self::meta($cancelled)['reservation']], self::meta($inAccount)['reservation']);
        }
    }

    /**
     * Of somebody else, without a link, unknown, and what is no id at all.
     */
    public function testWhatIsNotTheirsGetsOneAnswer(): void
    {
        $answers = [];
        foreach (['status', 'cancel'] as $route) {
            foreach ([null, '0190000000007000800000000000f002'] as $this->linked) {
                $answers[] = $this->callAccount($route);
            }
            $this->linked = self::CUSTOMER;
            foreach (['0190000000007000800000000000c00f', strtoupper(self::ID), self::ID . "\n", 'x', "' OR 1=1"] as $id) {
                $answers[] = $this->callAccount($route, $id);
            }
        }

        self::assertSame([404, 'SHOPBITE__RESERVATION_NOT_FOUND'], self::seen($answers[0]));
        self::assertCount(1, array_unique(array_map(static fn (JsonResponse $answer): string => $answer->getStatusCode() . $answer->headers->get('Cache-Control') . $answer->getContent(), $answers)));
        self::assertNull($this->connection->position('BEGIN'));
        self::assertSame([], $this->writes());
    }

    public function testNoCancellationWhenTheAccountIsDeletedBeforeTheLock(): void
    {
        $this->linked = self::CUSTOMER;
        $this->isLinkGoneFromTheLockOn = true;

        self::assertSame([404, 'SHOPBITE__RESERVATION_NOT_FOUND'], self::seen($this->callAccount('cancel')));
        self::assertNotNull($this->connection->position('BEGIN'));
        self::assertSame([], $this->transitions);
        self::assertSame([], $this->writes());
    }

    public function testTheAccountIsOffWithTheBookAndNotWithTheRequests(): void
    {
        $this->linked = self::CUSTOMER;
        $this->mode = 'off';
        foreach (['list', 'status', 'cancel'] as $route) {
            self::assertSame([409, 'SHOPBITE__RESERVATIONS_OFF'], self::seen($this->callAccount($route)));
        }
        self::assertSame([], $this->writes());

        $this->mode = 'book';
        foreach (['list', 'status', 'cancel'] as $route) {
            self::assertSame(200, $this->callAccount($route)->getStatusCode());
        }
        self::assertSame(['cancel'], $this->transitions);
    }

    public function testTheLimitOfTheAccountComesBeforeAnythingIsRead(): void
    {
        $this->overLimit = 'shopbite_reservation_ask';
        foreach (['list', 'status', 'cancel'] as $route) {
            self::assertSame([429, 'SHOPBITE__RESERVATION_TOO_MANY_REQUESTS'], self::seen($this->callAccount($route)));
        }
        self::assertSame([], $this->connection->statements);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $route, array $body = []): JsonResponse
    {
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::CHANNEL);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getCustomer')->willReturn($this->customer);
        $code = ['code' => new GuestCode('secret')->of(self::ID)];
        $body = [...match ($route) {
            'options' => ['people' => 2, 'day' => '2027-01-02', 'time' => '19:00'],
            'request' => self::REQUEST,
            default => $code,
        }, ...$body];
        $request = new Request([], $body, [], [], [], ['REMOTE_ADDR' => '192.0.2.7']);

        return match ($route) {
            'options' => $this->route->options($request, $context),
            'request' => $this->route->request($request, $context),
            'status' => $this->route->status($request, $context),
            default => $this->route->cancel($request, $context),
        };
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    private function read(string $sql, array $parameters): mixed
    {
        $table = static fn (string $id, string $name): array => ['id' => $id, 'name' => $name, 'room_id' => self::ROOM, 'room_name' => 'R', 'min_people' => '1', 'max_people' => '4', 'active' => '1'];

        return match (true) {
            str_contains($sql, 'FROM sales_channel ') => ['id' => $parameters['id']],
            str_contains($sql, 'SELECT * FROM shopbite_reservation_settings') => [
                'mode' => $this->isBookFromTheLockOn && str_contains($sql, 'FOR UPDATE') ? 'book' : $this->mode,
                'durations' => '[{"upToPeople":null,"minutes":120}]',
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
            str_contains($sql, 'attempt_id = :attempt') => $this->isStored ? self::ID : null,
            str_contains($sql, 'COUNT(*) AS total') => ['total' => '41', 'upcoming' => '3'],
            str_contains($sql, 'SELECT COUNT(*)') => $this->openRequests,
            str_contains($sql, 'r.phone') => $this->phones,
            str_contains($sql, 'AS table_id') => $this->uses,
            str_contains($sql, 'FROM customer ') => $this->isAccountDeleted ? null : '1',
            str_contains($sql, 'SELECT r.id FROM') => [hex2bin(self::ID)],
            str_contains($sql, 'SELECT r.*') => \array_key_exists('id', $this->reservation) || !$this->isFound($sql, $parameters) ? [] : [[
                'id' => hex2bin(self::ID),
                'revision' => '1',
                'last_step' => null,
                'state' => 'requested',
                'day' => '2027-01-02',
                'starts_at' => '2027-01-02 18:00:00.000',
                'ends_at' => '2027-01-02 20:00:00.000',
                'freed_at' => null,
                'people' => '2',
                'name' => 'Anna Muster',
                'phone' => '030 1234567',
                'note' => 'Window',
                'is_online' => '1',
                'hold_until' => '2027-01-02 17:30:00.000',
                'cancelled_by' => null,
                'created_at' => '2027-01-02 11:00:00.000',
                ...$this->reservation,
            ]],
            str_contains($sql, 'SELECT a.reservation_id') => [['reservation_id' => hex2bin(self::ID), ...$table(self::TABLE_1, 'T1')]],
            str_contains($sql, 'AS room_name') => [$table(self::TABLE_1, 'T1'), $table(self::TABLE_2, 'T2')],
            default => null,
        };
    }

    /**
     * By the SQL and not by the parameters: one that the SQL does not use says nothing.
     *
     * @param array<array-key, mixed> $parameters
     */
    private function isFound(string $sql, array $parameters): bool
    {
        if (!str_contains($sql, 'AND r.customer_id = :customer')) {
            return true;
        }
        $linked = $this->isLinkGoneFromTheLockOn && $this->connection->position('BEGIN') !== null ? null : $this->linked;

        return $parameters['id'] === hex2bin(self::ID) && $linked !== null && $parameters['customer'] === hex2bin($linked);
    }

    private function logIn(bool $isGuest = false, string $id = self::CUSTOMER): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId($id);
        $customer->setGuest($isGuest);

        return $this->customer = $customer;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function callAccount(string $route, string $id = self::ID, array $body = []): JsonResponse
    {
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::CHANNEL);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $request = new Request([], $body, [], [], [], ['REMOTE_ADDR' => '192.0.2.7']);
        $customer = $this->customer ?? $this->logIn();

        return match ($route) {
            'list' => $this->account->list($request, $context, $customer),
            'status' => $this->account->status($id, $request, $context, $customer),
            default => $this->account->cancel($id, $request, $context, $customer),
        };
    }

    /**
     * @return array<string, ?string>
     */
    private static function use(string $tableId): array
    {
        return ['table_id' => $tableId, 'reservation_id' => '0190000000007000800000000000c009', 'state' => 'confirmed', 'starts_at' => '2027-01-02 15:00:00.000', 'ends_at' => '2027-01-02 19:00:00.000', 'freed_at' => null];
    }

    /**
     * @return list<string>
     */
    private function writes(): array
    {
        return array_values(array_filter($this->connection->statements, static fn (string $sql): bool => preg_match('/^(INSERT|UPDATE|DELETE)/', $sql) === 1));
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
    private static function meta(JsonResponse $response): array
    {
        return self::json($response)['errors'][0]['meta'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 32, \JSON_THROW_ON_ERROR);
    }
}
