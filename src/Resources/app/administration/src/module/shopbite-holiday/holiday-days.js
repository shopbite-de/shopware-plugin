/**
 * Holidays are whole days, stored as instants: the order check and the storefront close from the
 * date of `start` to the date of `end` in the time zone of the sales channel.
 */

/** OrderingWindowValidator::DEFAULT_TIME_ZONE, for sales channels without a business time zone. */
const DEFAULT_TIME_ZONE = 'Europe/Berlin';

export function shopTimeZone(salesChannel) {
    return salesChannel?.businessTimeZone || DEFAULT_TIME_ZONE;
}

/** The day (2026-12-26) the instant falls on for the sales channel. */
export function toDay(instant, salesChannel) {
    // sv-SE writes dates as YYYY-MM-DD
    return new Intl.DateTimeFormat('sv-SE', { timeZone: shopTimeZone(salesChannel) }).format(new Date(instant));
}

/**
 * An instant on that day for the sales channel: noon UTC, far from both ends of the day, or
 * midnight UTC where noon UTC is the next day already (UTC+12 and further east).
 */
export function toInstant(day, salesChannel) {
    const noon = `${day}T12:00:00.000+00:00`;

    return toDay(noon, salesChannel) === day ? noon : `${day}T00:00:00.000+00:00`;
}
