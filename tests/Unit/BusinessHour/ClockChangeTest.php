<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\BusinessHour;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Checkout\Cart\Ordering\OrderingWindow;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\VisitTime;

/**
 * Closing times around both clock changes, for orders and for table reservations: on Sunday, 28 March
 * 2027 the clock goes from 02:00 to 03:00, on Sunday, 31 October 2027 from 03:00 back to 02:00.
 */
#[CoversClass(OpeningHours::class)]
#[UsesNamespace('ShopBite')]
class ClockChangeTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{int, string, string}>, string}> rows, the moment they close
     */
    public static function closings(): iterable
    {
        foreach ([
            'forward' => [
                ['02:00', '2027-03-28T03:00:00+02:00', '2027-03-29T02:00:00+02:00'],
                ['02:30', '2027-03-28T03:30:00+02:00', '2027-03-29T02:30:00+02:00'],
                ['03:00', '2027-03-28T03:00:00+02:00', '2027-03-29T03:00:00+02:00'],
                ['03:30', '2027-03-28T03:30:00+02:00', '2027-03-29T03:30:00+02:00'],
            ],
            'back' => [
                ['01:30', '2027-10-31T01:30:00+02:00', '2027-11-01T01:30:00+01:00'],
                ['02:00', '2027-10-31T02:00:00+01:00', '2027-11-01T02:00:00+01:00'],
                ['02:30', '2027-10-31T02:30:00+01:00', '2027-11-01T02:30:00+01:00'],
                ['03:00', '2027-10-31T03:00:00+01:00', '2027-11-01T03:00:00+01:00'],
            ],
        ] as $change => $times) {
            foreach ($times as [$closes, $sunday, $monday]) {
                $name = "$change, $closes, ";
                yield $name . 'the evening before' => [[[6, '18:00', $closes]], $sunday];
                yield $name . 'the evening before in two rows' => [[[6, '18:00', '24:00'], [7, '00:00', $closes]], $sunday];
                yield $name . 'the night itself' => [[[7, '00:00', $closes]], $sunday];
                yield $name . 'the evening after' => [[[7, '18:00', $closes]], $monday];
                yield $name . 'the evening after in two rows' => [[[7, '18:00', '24:00'], [1, '00:00', $closes]], $monday];
            }
        }
    }

    /**
     * @param list<array{int, string, string}> $rows
     */
    #[DataProvider('closings')]
    public function testLastOrderWithoutAWishedMoment(array $rows, string $closes): void
    {
        $window = new Shop($rows)->window();

        self::assertNull($window->closedReason(self::before($closes, 25)));
        self::assertSame(OrderingWindow::CLOSED, $window->closedReason(self::before($closes, 24)));
    }

    /**
     * @param list<array{int, string, string}> $rows
     */
    #[DataProvider('closings')]
    public function testLastWishedMoment(array $rows, string $closes): void
    {
        $window = new Shop($rows)->window();
        // 90 minutes before closing it is the same night, two days before it is a later one
        foreach ([90 => Shop::TODAY, 2880 => Shop::LATER] as $minutes => $expected) {
            $now = self::before($closes, $minutes);

            self::assertSame($expected, Shop::answer($window->decide($now, self::before($closes, 0), 2)));
            self::assertSame(OrderingWindow::WISH_CLOSED, Shop::answer($window->decide($now, self::before($closes, -1), 2)));
        }
    }

    /**
     * @param list<array{int, string, string}> $rows
     */
    #[DataProvider('closings')]
    public function testLastArrivalAtATable(array $rows, string $closes): void
    {
        $hours = new Shop($rows)->hours();
        $berlin = new \DateTimeZone('Europe/Berlin');

        self::assertSame($closes, VisitTime::serviceOf($hours, $berlin, self::before($closes, 1))[1]->format(\DATE_ATOM));
        $this->expectExceptionObject(new ReservationRefused(ReservationRefused::CLOSED));
        VisitTime::serviceOf($hours, $berlin, self::before($closes, 0));
    }

    /**
     * Hours that lie in the hour the clock skips are not open at all that day, least of all until the next one.
     */
    public function testHoursThatAreSkipped(): void
    {
        foreach ([['02:00', '03:00'], ['02:15', '02:45'], ['02:30', '03:00'], ['02:30', '03:15']] as [$opens, $closes]) {
            $shop = new Shop([[7, $opens, $closes]]);
            $services = array_map(static fn (array $service): string => $service[0]->format('H:i') . '-' . $service[1]->format('H:i'), $shop->hours()->ownServices(Shop::berlin('2027-03-28')));

            // Both ends as much later: a quarter of an hour stays a quarter of an hour.
            self::assertSame($closes === '02:45' ? ['03:15-03:45'] : [], $services, "$opens-$closes");
            self::assertSame(OrderingWindow::CLOSED, $shop->window()->closedReason(Shop::berlin('2027-03-28 12:00')));
        }
    }

    private static function before(string $closes, int $minutes): \DateTimeImmutable
    {
        $moment = Shop::berlin($closes);

        return $moment->setTimestamp($moment->getTimestamp() - 60 * $minutes);
    }
}
