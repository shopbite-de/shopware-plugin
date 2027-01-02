<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use WebPush\Base64Url;
use WebPush\ExtensionManager;
use WebPush\Notification;
use WebPush\Payload\AES128GCM;
use WebPush\Payload\PayloadExtension;
use WebPush\Subscription;
use WebPush\TopicExtension;
use WebPush\TTLExtension;
use WebPush\UrgencyExtension;
use WebPush\VAPID\LcobucciProvider;
use WebPush\VAPID\VAPIDExtension;

/**
 * Sends one message to the push service of a browser (RFC 8030), encrypted for the browser (RFC
 * 8291) and signed by the restaurant (RFC 8292). The library makes the request; it is sent here and
 * not by the library, whose exceptions and logs have the address of the device.
 */
final readonly class PushService
{
    private const int IDLE_SECONDS = 5;
    private const int MAX_SECONDS = 10;

    /**
     * Every message is filled up to this many bytes before it is encrypted, so its length says nothing;
     * the body has 102 more. A payload has about 200. The library's own 3052 are too many for Firefox on
     * Android: Mozilla passes the body on to Google in base64 and answers 413 above about 3000 bytes,
     * its documentation promises 2744. A payload of 1024 bytes and more would still go out, with a
     * length of its own.
     */
    private const int PADDED_BYTES = 1024;

    /** What the push services keep a message for at most (Firebase: 28 days). */
    private const int MAX_TTL = 2419200;

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private HttpClientInterface $client, private ClockInterface $clock = new NativeClock())
    {
    }

    /**
     * A client of its own: Shopware's writes every address into the log. It reaches no internal
     * address, also when the name of a push service leads there.
     *
     * @psalm-suppress PossiblyUnusedMethod Factory in services.xml
     */
    public static function client(): HttpClientInterface
    {
        return new NoPrivateNetworkHttpClient(HttpClient::create());
    }

    /**
     * @param string $payload what the service worker gets
     * @param string $topic   a message the device has not got yet is replaced by the next one with this topic
     * @param string $contact address of whoever sends it, for the operator of the push service
     */
    public function send(#[\SensitiveParameter] PushJob $job, PushKey $key, string $payload, \DateTimeImmutable $validUntil, string $topic, string $contact): PushAnswer
    {
        $request = ExtensionManager::create()
            ->add(TTLExtension::create())
            ->add(UrgencyExtension::create())
            ->add(TopicExtension::create())
            ->add(PayloadExtension::create()->addContentEncoding(AES128GCM::create($this->clock)->customPadding(self::PADDED_BYTES)))
            ->add(VAPIDExtension::create($contact, LcobucciProvider::create($key->public, $key->private), $this->clock))
            ->process(
                Notification::create()
                    ->withPayload($payload)
                    ->withTTL(max(0, min(self::MAX_TTL, $validUntil->getTimestamp() - $this->clock->now()->getTimestamp())))
                    ->withTopic($topic)
                    // A phone that sleeps gets it at once: all of them are about an hour or a moment.
                    ->highUrgency(),
                Subscription::create($job->endpoint)
                    ->withContentEncodings(['aes128gcm'])
                    ->setKey('p256dh', Base64Url::encode($job->publicKey))
                    ->setKey('auth', Base64Url::encode($job->auth)),
            );

        $response = null;

        try {
            $response = $this->client->request('POST', $job->endpoint, [
                'headers' => $request->getHeaders(),
                'body' => (string) $request->getBody(),
                'max_redirects' => 0,
                'timeout' => self::IDLE_SECONDS,
                'max_duration' => self::MAX_SECONDS,
                'buffer' => false,
            ]);
            $answer = new PushAnswer($response->getStatusCode(), $response->getHeaders(false)['retry-after'][0] ?? null);
            // Nobody needs the body, however long it is.
            $response->cancel();

            return $answer;
        } catch (ExceptionInterface) {
            // Its text has the address of the device. Curl counts the bytes of the request: without one
            // there was no connection (address, TCP, TLS). Who does not count may have sent it.
            return new PushAnswer(0, null, $response !== null && $response->getInfo('request_size') !== 0);
        }
    }
}
