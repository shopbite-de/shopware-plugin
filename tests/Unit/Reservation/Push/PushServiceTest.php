<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Push\PushAnswer;
use ShopBite\Reservation\Push\PushJob;
use ShopBite\Reservation\Push\PushKey;
use ShopBite\Reservation\Push\PushKeys;
use ShopBite\Reservation\Push\PushKind;
use ShopBite\Reservation\Push\PushService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[CoversClass(PushService::class)]
#[CoversClass(PushAnswer::class)]
#[UsesNamespace('ShopBite')]
class PushServiceTest extends TestCase
{
    private const string CHANNEL = '0190000000007000800000000000b001';

    private \DateTimeImmutable $now;
    private PushKey $key;
    private Phone $phone;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2027-01-09T16:00:00Z');
        $this->key = new PushKeys('secret')->of(self::CHANNEL);
        $this->phone = new Phone();
    }

    /**
     * RFC 8291, appendix A: what the reader of these tests, which everything below relies on, makes
     * of the example.
     */
    public function testThePhoneReadsTheExampleOfTheRfc(): void
    {
        $phone = new Phone('', Phone::bytes('q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94'), Phone::bytes('BTBZMqHH6r4Tts7J_aSIgg'));

        self::assertSame('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', Phone::base64url($phone->publicKey));
        self::assertSame('When I grow up, I want to be a watermelon', $phone->read(Phone::bytes(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
        )));
    }

    /**
     * RFC 8292, 2.4: the token of the example is one that this check takes, and a changed one is not.
     */
    public function testTheCheckOfTheSignatureTakesTheExampleOfTheRfc(): void
    {
        $token = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJFUzI1NiJ9.eyJhdWQiOiJodHRwczovL3B1c2guZXhhbXBsZS5uZXQiLCJleHAiOjE0NTM1MjM3NjgsInN1YiI6Im1haWx0bzpwdXNoQGV4YW1wbGUuY29tIn0.i3CYb7t4xfxCDquptFOepC9GAu_HLGkMlMuCGSK2rpiUfnK9ojFwDXb1JrErtmysazNjjvW2L9OkSSHzvoD1oA';
        $key = 'BA1Hxzyi1RUM1b5wjxsn7nGxAszw2u61m164i3MrAIxHF6YK5h4SDYic-dRuU_RCPCfA5aq9ojSwk5Y2EmClBPs';

        self::assertTrue(self::isSigned($token, $key));
        self::assertFalse(self::isSigned($token, $this->key->public));
    }

    public function testWhatGoesOut(): void
    {
        $seen = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = [$method, $url, $options];

            return new MockResponse('', ['http_code' => 201]);
        });
        $answer = $this->send($client, $this->now->modify('+30 minutes'));
        [$method, $url, $options] = $seen;
        $headers = $options['normalized_headers'];

        self::assertTrue($answer->isAccepted());
        self::assertSame(['POST', $this->phone->endpoint], [$method, $url]);
        self::assertSame(['TTL: 1800', 'Urgency: high', 'Topic: topic', 'Content-Encoding: aes128gcm'], [$headers['ttl'][0], $headers['urgency'][0], $headers['topic'][0], $headers['content-encoding'][0]]);
        self::assertSame('{"kind":"confirmed"}', $this->phone->read($options['body']));
        self::assertSame([0, 5.0, 10.0], [$options['max_redirects'], (float) $options['timeout'], (float) $options['max_duration']]);

        self::assertSame(1, preg_match('/^Authorization: vapid t=([^,]+), ?k=(\S+)$/', $headers['authorization'][0], $parts), $headers['authorization'][0]);
        self::assertSame($this->key->public, $parts[2]);
        self::assertTrue(self::isSigned($parts[1], $this->key->public));
        $claims = json_decode(Phone::bytes(explode('.', $parts[1])[1]), true);
        self::assertSame(['https://fcm.googleapis.com', 'https://shop.example'], [$claims['aud'], $claims['sub']]);
        // RFC 8292: at most 24 hours.
        self::assertGreaterThan($this->now->getTimestamp(), $claims['exp']);
        self::assertLessThanOrEqual($this->now->getTimestamp() + 86400, $claims['exp']);
        self::assertStringNotContainsString($this->key->private, serialize([$url, $headers, $options['body']]));
    }

    /**
     * Each body is as long as the other, so nobody on the way can tell the kinds apart.
     */
    public function testTheLengthSaysNothing(): void
    {
        $lengths = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$lengths): MockResponse {
            $lengths[] = \strlen($options['body']);

            return new MockResponse('', ['http_code' => 201]);
        });
        $this->send($client, $this->now->modify('+1 hour'));
        $this->send($client, $this->now->modify('+1 hour'), '{"kind":"confirmed","time":"19:00"}');

        self::assertSame($lengths[0], $lengths[1]);
        self::assertLessThanOrEqual(4096, $lengths[0]);
    }

    /**
     * Nothing of it can be in an exception that somebody logs.
     */
    public function testAServiceThatDoesNotAnswerIsAnAnswer(): void
    {
        $answer = $this->send(new MockHttpClient(static fn (): never => throw new TransportException('fcm.googleapis.com/secret')), $this->now->modify('+1 hour'));

        self::assertSame([0, false, false, null], [$answer->status, $answer->isAccepted(), $answer->isGone(), $answer->waitSeconds($this->now)]);
    }

    public function testARedirectIsNotFollowed(): void
    {
        $asked = 0;
        $client = new MockHttpClient(static function () use (&$asked): MockResponse {
            ++$asked;

            return new MockResponse('', ['http_code' => 307, 'response_headers' => ['Location' => 'https://elsewhere.example/']]);
        });

        self::assertSame(307, $this->send($client, $this->now->modify('+1 hour'))->status);
        self::assertSame(1, $asked);
    }

    public function testTheClientOfTheShopReachesNoInternalAddress(): void
    {
        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, PushService::client());
        $this->phone = new Phone('https://127.0.0.1/x');

        self::assertSame(0, $this->send(PushService::client(), $this->now->modify('+1 hour'))->status);
    }

    #[TestWith([429, null, 60])]
    #[TestWith([429, '7', 7])]
    #[TestWith([429, '0', 1])]
    #[TestWith([429, 'soon', 60])]
    #[TestWith([503, '120', 120])]
    #[TestWith([503, 'Sat, 09 Jan 2027 16:02:00 GMT', 120])]
    #[TestWith([503, 'Sat, 09 Jan 2027 15:00:00 GMT', 1])]
    #[TestWith([503, null, null])]
    #[TestWith([500, '7', null])]
    #[TestWith([400, '7', null])]
    #[TestWith([410, '7', null])]
    public function testOnlyWhoAsksForItIsAskedAgain(int $status, ?string $retryAfter, ?int $seconds): void
    {
        self::assertSame($seconds, new PushAnswer($status, $retryAfter)->waitSeconds($this->now));
    }

    private function send(HttpClientInterface $client, \DateTimeImmutable $validUntil, string $payload = '{"kind":"confirmed"}'): PushAnswer
    {
        $job = new PushJob(PushKind::Confirmed, $this->now, $validUntil, 1, '', $this->phone->endpoint, $this->phone->publicKey, $this->phone->auth, 'de', $this->key->fingerprint(), self::CHANNEL, '', 'confirmed', $this->now);

        return new PushService($client, new MockClock($this->now))->send($job, $this->key, $payload, $validUntil, 'topic', 'https://shop.example');
    }

    private static function isSigned(string $token, string $publicKey): bool
    {
        [$header, $claims, $signature] = explode('.', $token);
        // JWT has both numbers one after the other, OpenSSL reads them as DER.
        $number = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");
            $bytes = \ord($bytes[0]) > 127 ? "\0" . $bytes : $bytes;

            return "\2" . \chr(\strlen($bytes)) . $bytes;
        };
        $der = $number(substr(Phone::bytes($signature), 0, 32)) . $number(substr(Phone::bytes($signature), 32));

        return openssl_verify($header . '.' . $claims, "\x30" . \chr(\strlen($der)) . $der, Phone::pem(Phone::bytes($publicKey)), \OPENSSL_ALGO_SHA256) === 1;
    }
}
