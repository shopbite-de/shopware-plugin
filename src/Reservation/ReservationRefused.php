<?php

declare(strict_types=1);

namespace ShopBite\Reservation;

use function Psl\Type\int;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request the reservation book does not carry out, with the answer the README describes. The
 * routes turn it into that answer themselves: it is everyday business, and Shopware would log an
 * exception. The message names fields and rules, never values, because they may be guest data.
 */
final class ReservationRefused extends \RuntimeException
{
    public const string INVALID = 'SHOPBITE__RESERVATION_INVALID';
    public const string CLOSED = 'SHOPBITE__RESERVATION_CLOSED';
    public const string HOLIDAY = 'SHOPBITE__RESERVATION_HOLIDAY';
    public const string OVER = 'SHOPBITE__RESERVATION_OVER';
    public const string TOO_FAR = 'SHOPBITE__RESERVATION_TOO_FAR';
    public const string BRANCH = 'SHOPBITE__BRANCH_ACCESS_DENIED';
    public const string CHANNEL_NOT_FOUND = 'SHOPBITE__SALES_CHANNEL_NOT_FOUND';
    public const string NOT_FOUND = 'SHOPBITE__RESERVATION_NOT_FOUND';
    public const string OFF = 'SHOPBITE__RESERVATIONS_OFF';
    public const string TABLE_TAKEN = 'SHOPBITE__RESERVATION_TABLE_TAKEN';
    public const string NO_TABLE = 'SHOPBITE__RESERVATION_NO_TABLE';
    public const string CHANGED = 'SHOPBITE__RESERVATION_CHANGED';
    public const string STEP_NOT_POSSIBLE = 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE';
    public const string NOT_STARTED = 'SHOPBITE__RESERVATION_NOT_STARTED';
    public const string TABLE_IN_USE = 'SHOPBITE__RESERVATION_TABLE_IN_USE';
    public const string TABLES_CHANGED = 'SHOPBITE__RESERVATION_TABLES_CHANGED';
    public const string NOT_AVAILABLE = 'SHOPBITE__RESERVATION_NOT_AVAILABLE';
    public const string TOO_MANY = 'SHOPBITE__RESERVATION_TOO_MANY_REQUESTS';
    public const string BUSY = 'SHOPBITE__RESERVATION_BUSY';
    public const string PUSH_OFF = 'SHOPBITE__RESERVATION_PUSH_OFF';
    public const string PUSH_KEY_CHANGED = 'SHOPBITE__RESERVATION_PUSH_KEY_CHANGED';

    /** @var array<string, array{int, string}> status and detail */
    private const array ANSWERS = [
        self::INVALID => [Response::HTTP_BAD_REQUEST, 'Invalid request.'],
        self::CLOSED => [Response::HTTP_BAD_REQUEST, 'The start is outside the opening hours.'],
        self::HOLIDAY => [Response::HTTP_BAD_REQUEST, 'The start is on a holiday.'],
        self::OVER => [Response::HTTP_BAD_REQUEST, 'The visit would be over already.'],
        self::TOO_FAR => [Response::HTTP_BAD_REQUEST, 'The start is too far ahead.'],
        self::BRANCH => [Response::HTTP_FORBIDDEN, 'This sales channel is not one of your branches.'],
        self::CHANNEL_NOT_FOUND => [Response::HTTP_NOT_FOUND, 'Sales channel not found.'],
        self::NOT_FOUND => [Response::HTTP_NOT_FOUND, 'Reservation not found.'],
        self::OFF => [Response::HTTP_CONFLICT, 'Table reservations are switched off for this sales channel.'],
        self::TABLE_TAKEN => [Response::HTTP_CONFLICT, 'A table is not free at that time.'],
        self::NO_TABLE => [Response::HTTP_CONFLICT, 'No free table fits this number of people at that time.'],
        self::CHANGED => [Response::HTTP_CONFLICT, 'The reservation has been changed meanwhile.'],
        self::STEP_NOT_POSSIBLE => [Response::HTTP_CONFLICT, 'This step is not possible in the present state.'],
        self::NOT_STARTED => [Response::HTTP_CONFLICT, 'The visit has not begun yet.'],
        self::TABLE_IN_USE => [Response::HTTP_CONFLICT, 'A table with reservations to come cannot be deleted. Switch it off instead.'],
        self::TABLES_CHANGED => [Response::HTTP_CONFLICT, 'The tables have been changed meanwhile.'],
        self::NOT_AVAILABLE => [Response::HTTP_CONFLICT, 'Guests cannot ask for this online, or not any more.'],
        self::TOO_MANY => [Response::HTTP_TOO_MANY_REQUESTS, 'Too many requests by this client.'],
        self::PUSH_OFF => [Response::HTTP_CONFLICT, 'Messages to guests are switched off for this sales channel.'],
        self::PUSH_KEY_CHANGED => [Response::HTTP_CONFLICT, 'The subscription was made with another key. Subscribe again with this one.'],
        self::BUSY => [Response::HTTP_SERVICE_UNAVAILABLE, 'The reservation book is busy. Send the same request again.'],
    ];

    /**
     * @param key-of<self::ANSWERS> $errorCode
     * @param array<string, mixed>  $meta
     */
    public function __construct(public readonly string $errorCode, private readonly array $meta = [], ?string $detail = null)
    {
        parent::__construct($detail ?? self::ANSWERS[$errorCode][1]);
    }

    public static function invalid(string $field, string $rule): self
    {
        return new self(self::INVALID, ['field' => $field], $field . ' ' . $rule);
    }

    /**
     * With the seconds after which the client may try again.
     */
    public static function tooMany(int $retryAfter): self
    {
        return new self(self::TOO_MANY, ['retryAfter' => $retryAfter]);
    }

    public function toResponse(): JsonResponse
    {
        $status = self::ANSWERS[$this->errorCode][0];

        return new JsonResponse(['errors' => [[
            'status' => (string) $status,
            'code' => $this->errorCode,
            'detail' => $this->getMessage(),
            'meta' => (object) $this->meta,
        ]]], $status, isset($this->meta['retryAfter']) ? ['Retry-After' => (string) int()->coerce($this->meta['retryAfter'])] : []);
    }
}
