<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\BusinessHour;

use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\BusinessHourEntity;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Checkout\Cart\Ordering\OrderingWindow;
use ShopBite\Checkout\Cart\Ordering\WishDecision;
use ShopBite\Holiday\HolidayCollection;
use ShopBite\Holiday\HolidayEntity;

/**
 * A restaurant in Berlin with a lead time of 30 minutes, for the tests that ask orders and table
 * reservations about the same hours.
 */
final readonly class Shop
{
    public const string TODAY = 'order of today';
    public const string LATER = 'order for a later day';

    private BusinessHourCollection $rows;
    private HolidayCollection $holidays;

    /**
     * @param list<array{int, string, string}> $rows     weekday, opening and closing time
     * @param list<string>                     $holidays days
     */
    public function __construct(array $rows, array $holidays = [])
    {
        $this->rows = new BusinessHourCollection(array_map(static function (array $row): BusinessHourEntity {
            $hour = new BusinessHourEntity();
            $hour->setId(bin2hex(random_bytes(16)));
            $hour->setDayOfWeek($row[0]);
            $hour->setOpeningTime($row[1]);
            $hour->setClosingTime($row[2]);

            return $hour;
        }, $rows));
        $this->holidays = new HolidayCollection(array_map(static function (string $day): HolidayEntity {
            $holiday = new HolidayEntity();
            $holiday->setId(bin2hex(random_bytes(16)));
            $holiday->setStart(new \DateTimeImmutable($day . 'T12:00:00Z'));
            $holiday->setEnd(new \DateTimeImmutable($day . 'T12:00:00Z'));

            return $holiday;
        }, $holidays));
    }

    public static function berlin(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin'))->setTimezone(new \DateTimeZone('Europe/Berlin'));
    }

    public function window(): OrderingWindow
    {
        return new OrderingWindow($this->rows, $this->holidays, new \DateTimeZone('Europe/Berlin'), 30);
    }

    public function hours(): OpeningHours
    {
        return new OpeningHours($this->rows, $this->holidays, new \DateTimeZone('Europe/Berlin'));
    }

    public static function answer(WishDecision $decision): string
    {
        return $decision->refusal ?? ($decision->preorder === null ? self::TODAY : self::LATER);
    }
}
