<?php

declare(strict_types=1);

namespace ShopBite\Settings;

use function Psl\Type\bool;

use Psl\Type\Exception\CoercionException;
use Psr\Clock\ClockInterface;
use ShopBite\Fulfillment\ShippingMethodFulfillment;
use ShopBite\Time\IsoInstant;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\NativeClock;

/**
 * The settings a restaurant changes during service (ordering on/off; orders for later days; the lead times of the
 * shipping methods, see SettingsRoute and ShippingMethodLeadTimes) and the menu category (read
 * only here, set in the plugin configuration), per sales channel with the global plugin value as
 * fallback, like ShopBiteConfigRoute reads them. Used by the backoffice through SettingsRoute,
 * so staff need no system_config privileges.
 *
 * The only place that decides whether ordering is open: the switch is on and no timed pause
 * (ORDERING_PAUSED_UNTIL) is running. The order check, the Store API config route and the settings
 * route all ask read(). A timed pause ends by itself: nothing is written or scheduled at its end.
 */
final readonly class RestaurantSettings
{
    public const string ORDERING_OPEN = 'ShopBitePlugin.config.isCheckoutEnabled';

    /**
     * End of a timed pause (ISO 8601, UTC), written per sales channel. Deliberately not below
     * "ShopBitePlugin.config.": the administration's plugin configuration page loads and saves
     * everything below that prefix, so a page left open would write back a pause that has ended.
     */
    public const string ORDERING_PAUSED_UNTIL = 'ShopBitePlugin.ordering.pausedUntil';

    /**
     * How far ahead a pause may end. "Until tonight" asked at 00:00 for an interval that closes
     * the next morning needs up to about 30 hours; longer closures are holidays.
     */
    public const int MAX_PAUSE_HOURS = 36;

    /** For how many days after today orders are taken, 0 = only for today (see OrderingWindow). */
    public const string PREORDER_DAYS = 'ShopBitePlugin.config.preorderDays';

    public const int MAX_PREORDER_DAYS = 14;

    public const string MENU_CATEGORY = 'ShopBitePlugin.config.menuCategoryId';

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(
        private SystemConfigService $systemConfig,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The menu category of a sales channel: the configured one, else its navigation category
     * (plugin#35; the storefront and the backoffice read it, so they cannot drift apart).
     */
    public static function menuCategoryId(mixed $configured, string $navigationCategoryId): string
    {
        return \is_string($configured) && preg_match('/^[0-9a-f]{32}$/', $configured) === 1 ? $configured : $navigationCategoryId;
    }

    /**
     * `orderingOpen` is the effective state. `orderingPausedUntil` is when ordering opens again by
     * itself: null while it is open, and while the switch is off, because that pause has no end.
     *
     * @return array{orderingOpen: bool, orderingPausedUntil: ?string, preorderDays: int, menuCategoryId: string}
     */
    public function read(string $salesChannelId, string $navigationCategoryId): array
    {
        $switchedOn = $this->isSwitchedOn($salesChannelId);
        $pausedUntil = $switchedOn ? IsoInstant::parse($this->systemConfig->get(self::ORDERING_PAUSED_UNTIL, $salesChannelId)) : null;
        if ($pausedUntil !== null && $pausedUntil <= $this->clock->now()) {
            $pausedUntil = null;
        }

        return [
            'orderingOpen' => $switchedOn && $pausedUntil === null,
            'orderingPausedUntil' => $pausedUntil?->format(\DATE_ATOM),
            'preorderDays' => self::preorderDays($this->systemConfig->get(self::PREORDER_DAYS, $salesChannelId)),
            'menuCategoryId' => self::menuCategoryId($this->systemConfig->get(self::MENU_CATEGORY, $salesChannelId), $navigationCategoryId),
        ];
    }

    /**
     * Off for anything but a whole number from 0 to MAX_PREORDER_DAYS: the console and a write to
     * the configuration entity check nothing (the console stores "3" as text).
     */
    private static function preorderDays(mixed $stored): int
    {
        if (\is_string($stored) && preg_match('/^\d{1,2}$/D', $stored) === 1) {
            $stored = (int) $stored;
        }

        return self::isPreorderDays($stored) ? $stored : 0;
    }

    /**
     * @psalm-assert-if-true int $value
     */
    private static function isPreorderDays(mixed $value): bool
    {
        return \is_int($value) && $value >= 0 && $value <= self::MAX_PREORDER_DAYS;
    }

    /**
     * The ordering switch alone, without a timed pause. Bool coercion, so "false" and "0" mean
     * off; unset or unreadable means on, like the plugin default.
     */
    public function isSwitchedOn(string $salesChannelId): bool
    {
        $value = $this->systemConfig->get(self::ORDERING_OPEN, $salesChannelId);

        try {
            return $value === null || bool()->coerce($value);
        } catch (CoercionException) {
            return true;
        }
    }

    /**
     * Writes the given values for this sales channel only; other channels keep theirs.
     *
     * Lead times are written by SettingsRoute through ShippingMethodLeadTimes. Setting the ordering
     * switch, on or off, always removes a timed pause: on reopens at once, off has no end.
     *
     * @param array{orderingOpen?: bool, orderingPausedUntil?: ?\DateTimeImmutable, preorderDays?: int, leadTimes?: array<string, int>} $changes
     */
    public function write(string $salesChannelId, array $changes): void
    {
        if (\array_key_exists('orderingOpen', $changes)) {
            $this->systemConfig->setMultiple([
                self::ORDERING_OPEN => $changes['orderingOpen'],
                self::ORDERING_PAUSED_UNTIL => null,
            ], $salesChannelId);
        } elseif (\array_key_exists('orderingPausedUntil', $changes)) {
            $until = $changes['orderingPausedUntil']?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
            $this->systemConfig->set(self::ORDERING_PAUSED_UNTIL, $until, $salesChannelId);
        }
        if (\array_key_exists('preorderDays', $changes)) {
            $this->systemConfig->set(self::PREORDER_DAYS, $changes['preorderDays'], $salesChannelId);
        }
    }

    /**
     * The valid changes of a request body, or an error message.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array{orderingOpen?: bool, orderingPausedUntil?: ?\DateTimeImmutable, preorderDays?: int, leadTimes?: array<string, int>}|string
     */
    public function changesFrom(array $body): array|string
    {
        $unknown = array_diff(array_map('strval', array_keys($body)), ['orderingOpen', 'orderingPausedUntil', 'preorderDays', 'leadTimes']);
        if ($unknown !== []) {
            return 'Unknown setting: ' . implode(', ', $unknown);
        }
        $changes = [];
        if (\array_key_exists('orderingOpen', $body)) {
            if (!\is_bool($body['orderingOpen'])) {
                return 'orderingOpen must be a boolean.';
            }
            $changes['orderingOpen'] = $body['orderingOpen'];
        }
        if (\array_key_exists('orderingPausedUntil', $body)) {
            $until = $this->pauseEndFrom($body['orderingPausedUntil']);
            if (\is_string($until)) {
                return $until;
            }
            if ($until !== null && \array_key_exists('orderingOpen', $changes)) {
                return 'orderingPausedUntil cannot be combined with orderingOpen: send the time alone for a pause with an end, orderingOpen alone to reopen (true) or to pause without an end (false).';
            }
            $changes['orderingPausedUntil'] = $until;
        }
        if (\array_key_exists('preorderDays', $body)) {
            if (!self::isPreorderDays($body['preorderDays'])) {
                return \sprintf('preorderDays must be a whole number from 0 to %d.', self::MAX_PREORDER_DAYS);
            }
            $changes['preorderDays'] = $body['preorderDays'];
        }
        if (\array_key_exists('leadTimes', $body)) {
            $leadTimes = self::leadTimesFrom($body['leadTimes']);
            if (\is_string($leadTimes)) {
                return $leadTimes;
            }
            if ($leadTimes !== []) {
                $changes['leadTimes'] = $leadTimes;
            }
        }

        return $changes === [] ? 'Nothing to change.' : $changes;
    }

    /**
     * The end of a timed pause (null = none), or an error message.
     */
    private function pauseEndFrom(mixed $value): \DateTimeImmutable|string|null
    {
        if ($value === null) {
            return null;
        }
        $until = IsoInstant::parse($value);
        if ($until === null) {
            return \is_string($value) && IsoInstant::parse($value . 'Z') !== null
                ? 'orderingPausedUntil needs an offset, e.g. 2026-11-16T22:00:00+01:00 or 2026-11-16T21:00:00Z.'
                : 'orderingPausedUntil must be null or an ISO 8601 date and time with an offset, e.g. 2026-11-16T22:00:00+01:00.';
        }
        $now = $this->clock->now();
        if ($until <= $now) {
            return 'orderingPausedUntil must be in the future.';
        }
        // In UTC, because PHP adds hours to the wall clock: 35 or 37 hours over a clock change.
        if ($until > $now->setTimezone(new \DateTimeZone('UTC'))->modify(\sprintf('+%d hours', self::MAX_PAUSE_HOURS))) {
            return \sprintf('orderingPausedUntil must be at most %d hours ahead.', self::MAX_PAUSE_HOURS);
        }

        return $until;
    }

    /**
     * `{"<shipping method id>": minutes}`; ids are lowercased.
     *
     * @return array<string, int>|string
     */
    private static function leadTimesFrom(mixed $value): array|string
    {
        if (!\is_array($value)) {
            return 'leadTimes must be an object of shipping method ids and minutes.';
        }
        $leadTimes = [];
        foreach ($value as $id => $minutes) {
            $id = strtolower((string) $id);
            if (!Uuid::isValid($id)) {
                return 'leadTimes must be an object of shipping method ids and minutes.';
            }
            $minutes = ShippingMethodFulfillment::validLeadTimeMinutes($minutes);
            if ($minutes === null) {
                return \sprintf(
                    'Lead times must be whole numbers from %d to %d.',
                    ShippingMethodFulfillment::MIN_LEAD_TIME_MINUTES,
                    ShippingMethodFulfillment::MAX_LEAD_TIME_MINUTES,
                );
            }
            $leadTimes[$id] = $minutes;
        }

        return $leadTimes;
    }
}
