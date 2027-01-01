<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Push\PushDevice;
use ShopBite\Reservation\Push\PushEndpoint;
use ShopBite\Reservation\RequestFields;
use ShopBite\Reservation\ReservationRefused;

#[CoversClass(PushDevice::class)]
#[CoversClass(PushEndpoint::class)]
#[UsesClass(RequestFields::class)]
#[UsesClass(ReservationRefused::class)]
class PushDeviceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function services(): iterable
    {
        yield 'Chrome' => ['https://fcm.googleapis.com/fcm/send/dQw4w9:APA91b-_x', 'fcm.googleapis.com'];
        yield 'Chrome, VAPID' => ['https://fcm.googleapis.com/wp/dQw4w9:APA91b-_x', 'fcm.googleapis.com'];
        yield 'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/gAAAA-_x==', 'updates.push.services.mozilla.com'];
        yield 'Safari' => ['https://web.push.apple.com/QOXx-_', 'web.push.apple.com'];
        yield 'Edge' => ['https://wns2-par02p.notify.windows.com/w/?token=BQYAAAB%2b%2f', 'wns2-par02p.notify.windows.com'];
        yield 'with the port' => ['https://fcm.googleapis.com:443/wp/x', 'fcm.googleapis.com'];
    }

    #[DataProvider('services')]
    public function testThePushServicesOfTheBrowsers(string $endpoint, string $service): void
    {
        self::assertTrue(PushEndpoint::isKnown($endpoint));
        self::assertSame($service, PushEndpoint::service($endpoint));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function elsewhere(): iterable
    {
        foreach ([
            'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x', 'https://fcm.googleapis.com:80/x', 'https://fcm.googleapis.com', 'https://fcm.googleapis.com:0443/x',
            'https://example.com/x', 'https://127.0.0.1/x', 'https://[::1]/x', 'https://localhost/x', 'https://2130706433/x',
            'https://evil-fcm.googleapis.com/x', 'https://x.fcm.googleapis.com/x', 'https://fcm.googleapis.com.example.com/x', 'https://push.apple.com/x', 'https://evilpush.apple.com/x', 'https://notify.windows.com.example.com/x',
            'https://fcm.googleapis.com@example.com/x', 'https://example.com@fcm.googleapis.com/x', 'https://user:pass@fcm.googleapis.com/x', 'https://example.com#.push.apple.com/x', 'https://example.com/.push.apple.com/', 'https://example.com?.push.apple.com/x', 'https://example.com\\.push.apple.com/x',
            'https://fcm.googleapis.com./x', 'https://FCM.googleapis.com/x', 'https://fcm.googleapis.com/x#y', "https://fcm.googleapis.com/x\n", "https://fcm.googleapis.com/x\r\nHost: y", 'https://fcm.googleapis.com/ x', ' https://fcm.googleapis.com/x', "https://fcm.googleapis.com/\u{fc}",
            'file:///etc/passwd', '//fcm.googleapis.com/x', 'gopher://fcm.googleapis.com/x', '', 'https://fcm.googleapis.com/' . str_repeat('x', 2048),
        ] as $endpoint) {
            yield [$endpoint];
        }
    }

    #[DataProvider('elsewhere')]
    public function testEveryOtherAddressIsRefused(string $endpoint): void
    {
        self::assertFalse(PushEndpoint::isKnown($endpoint));
        self::assertRefused('endpoint', ['endpoint' => $endpoint]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function wrong(): iterable
    {
        $key = new Phone()->publicKey;
        yield 'no endpoint' => ['endpoint', ['endpoint' => null]];
        yield 'endpoint is a list' => ['endpoint', ['endpoint' => ['https://fcm.googleapis.com/x']]];
        yield 'no key' => ['p256dh', ['p256dh' => null]];
        yield 'a short key' => ['p256dh', ['p256dh' => Phone::base64url(substr($key, 0, 64))]];
        yield 'a compressed key' => ['p256dh', ['p256dh' => Phone::base64url("\2" . substr($key, 1, 32))]];
        yield 'not a point of the curve' => ['p256dh', ['p256dh' => Phone::base64url("\4" . str_repeat("\1", 64))]];
        yield 'nothing but zeros' => ['p256dh', ['p256dh' => Phone::base64url("\4" . str_repeat("\0", 64))]];
        yield 'no base64url' => ['p256dh', ['p256dh' => str_repeat('+', 87)]];
        yield 'a short secret' => ['auth', ['auth' => Phone::base64url(str_repeat('x', 15))]];
        yield 'another language' => ['language', ['language' => 'fr']];
        yield 'no key of the restaurant' => ['publicKey', ['publicKey' => '']];
        yield 'a field that is not known' => ['*', ['name' => 'Anna']];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrong')]
    public function testWrongFieldsAreNamedAndNotRepeated(string $field, array $body): void
    {
        self::assertRefused($field, $body);
    }

    public function testADevice(): void
    {
        $phone = new Phone();
        $device = $phone->device('key', 'en');

        self::assertSame([$phone->endpoint, $phone->publicKey, $phone->auth, 'en', 'key'], [$device->endpoint, $device->publicKey, $device->auth, $device->language, $device->restaurantKey]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function assertRefused(string $field, array $body): void
    {
        $phone = new Phone();

        try {
            PushDevice::fromFields(new RequestFields([...$phone->body('key'), ...$body], PushDevice::FIELDS));
            self::fail('Taken.');
        } catch (ReservationRefused $refused) {
            $answer = (string) $refused->toResponse()->getContent();
            self::assertSame([ReservationRefused::INVALID, $field], [$refused->errorCode, json_decode($answer, true)['errors'][0]['meta']['field']]);
            foreach ($body as $value) {
                if (\is_string($value) && \strlen($value) > 4) {
                    self::assertStringNotContainsString((string) json_encode($value), $answer);
                }
            }
        }
    }
}
