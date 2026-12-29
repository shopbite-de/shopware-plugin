<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use Doctrine\DBAL\Connection;
use ShopBite\BusinessHour\BusinessHourCollection;
use ShopBite\BusinessHour\OpeningHours;
use ShopBite\Holiday\HolidayCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Time zone, opening hours and holidays of a sales channel.
 */
final readonly class RestaurantCalendar
{
    /**
     * @param EntityRepository<BusinessHourCollection> $businessHourRepository
     * @param EntityRepository<HolidayCollection>      $holidayRepository
     *
     * @psalm-suppress PossiblyUnusedMethod Constructed by the container
     */
    public function __construct(
        private Connection $connection,
        private EntityRepository $businessHourRepository,
        private EntityRepository $holidayRepository,
    ) {
    }

    /**
     * Null when there is no such sales channel.
     */
    public function timeZone(string $salesChannelId): ?\DateTimeZone
    {
        // All columns, because `business_time_zone` does not exist before Shopware 6.7.13.
        $row = $this->connection->fetchAssociative('SELECT * FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($salesChannelId)]);

        return $row === false ? null : OpeningHours::timeZone($row['business_time_zone'] ?? null);
    }

    /**
     * The opening hours with the holidays from this moment on.
     */
    public function openingHours(string $salesChannelId, \DateTimeZone $timeZone, \DateTimeImmutable $from, Context $context): OpeningHours
    {
        $hoursCriteria = new Criteria();
        $hoursCriteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));

        $holidayCriteria = new Criteria();
        $holidayCriteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));
        $holidayCriteria->addFilter(new RangeFilter('end', [
            RangeFilter::GTE => $from->setTimezone(new \DateTimeZone('UTC'))->modify('-2 days')->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]));

        return new OpeningHours(
            $this->businessHourRepository->search($hoursCriteria, $context)->getEntities(),
            $this->holidayRepository->search($holidayCriteria, $context)->getEntities(),
            $timeZone,
        );
    }
}
