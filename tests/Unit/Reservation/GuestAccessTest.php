<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Guest\GuestCode;
use ShopBite\Reservation\Guest\GuestLimits;
use ShopBite\Reservation\ReservationRefused;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;

/**
 * Who may see a reservation without a login, and how often.
 */
#[CoversClass(GuestCode::class)]
#[CoversClass(GuestLimits::class)]
#[UsesClass(ReservationRefused::class)]
class GuestAccessTest extends TestCase
{
    private const string ID = '0190000000007000800000000000c001';

    public function testACodeOpensItsReservation(): void
    {
        $code = new GuestCode('secret')->of(self::ID);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $code);
        self::assertSame(self::ID, new GuestCode('secret')->reservationId($code));
    }

    public function testEveryOtherCodeOpensNothing(): void
    {
        $codes = new GuestCode('secret');
        $code = $codes->of(self::ID);

        self::assertNull(new GuestCode('another')->reservationId($code));
        for ($index = 0; $index < 42; ++$index) {
            $wrong = $code;
            $wrong[$index] = $wrong[$index] === 'A' ? 'B' : 'A';
            self::assertNull($codes->reservationId($wrong), 'character ' . $index);
        }
        foreach (['', self::ID, substr($code, 1), $code . 'A', 'ö', str_repeat('A', 43)] as $wrong) {
            self::assertNull($codes->reservationId($wrong));
        }
    }

    public function testNoCodeWithoutASecret(): void
    {
        $this->expectException(\LogicException::class);
        new GuestCode('')->of(self::ID);
    }

    #[TestWith(['192.0.2.7', '192.0.2.7', true])]
    #[TestWith(['192.0.2.7', '192.0.2.8', false])]
    #[TestWith(['192.0.2.7', '::ffff:192.0.2.7', true])]
    #[TestWith(['2001:db8:1:2::1', '2001:db8:1:2:ffff::9', true])]
    #[TestWith(['2001:db8:1:2::1', '2001:db8:1:3::1', false])]
    #[TestWith([null, 'no address', true])]
    public function testOneClient(?string $one, string $other, bool $isSame): void
    {
        $keys = [];
        $limiter = $this->createStub(RateLimiter::class);
        $limiter->method('ensureAccepted')->willReturnCallback(static function (string $route, string $key) use (&$keys): void {
            $keys[] = $route . ' ' . $key;
        });
        $limits = new GuestLimits($limiter);
        $limits->ask($one);
        $limits->ask($other);

        self::assertSame($isSame, $keys[0] === $keys[1]);
    }

    public function testOverTheLimitTheAnswerSaysWhenToTryAgain(): void
    {
        $limiter = $this->createStub(RateLimiter::class);
        $limiter->method('ensureAccepted')->willThrowException(new RateLimitExceededException(time() + 30));

        try {
            new GuestLimits($limiter)->ask('192.0.2.7');
            self::fail('must be refused');
        } catch (ReservationRefused $refused) {
            $response = $refused->toResponse();
            self::assertSame(429, $response->getStatusCode());
            self::assertEqualsWithDelta(30, (int) $response->headers->get('Retry-After'), 2);
            self::assertSame(ReservationRefused::TOO_MANY, $refused->errorCode);
        }
    }
}
