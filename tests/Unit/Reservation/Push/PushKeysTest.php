<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\Push\PushKey;
use ShopBite\Reservation\Push\PushKeys;
use ShopBite\Reservation\Push\PushKind;

#[CoversClass(PushKeys::class)]
#[CoversClass(PushKey::class)]
class PushKeysTest extends TestCase
{
    private const string CHANNEL = '0190000000007000800000000000b001';
    private const string OTHER = '0190000000007000800000000000b002';

    public function testEachRestaurantHasOneKeyThatStays(): void
    {
        $key = new PushKeys('secret')->of(self::CHANNEL);

        self::assertEquals($key, new PushKeys('secret')->of(self::CHANNEL));
        self::assertNotSame($key->public, new PushKeys('secret')->of(self::OTHER)->public);
        self::assertSame([65, "\4"], [\strlen(Phone::bytes($key->public)), Phone::bytes($key->public)[0]]);
        self::assertSame(32, \strlen(Phone::bytes($key->private)));
        self::assertNotFalse(openssl_pkey_get_public(Phone::pem(Phone::bytes($key->public))));
        self::assertSame(new Phone(private: Phone::bytes($key->private))->publicKey, Phone::bytes($key->public));
    }

    /**
     * Written down: an update of the plugin that changes it ends every subscription.
     */
    public function testTheKeyIsTheSameInEveryVersionOfThePlugin(): void
    {
        self::assertSame('BPqsBdyOSDRXWZMAws9M5gtnzldDDsgtB2CN2epWbM3qJ-Q1wbPdhrwYgTK8VR66IJ1F2__H-upbDE2yWHZxPL0', new PushKeys('secret')->of(self::CHANNEL)->public);
    }

    public function testANewSecretIsANewKey(): void
    {
        $before = new PushKeys('secret')->of(self::CHANNEL);
        $after = new PushKeys('another')->of(self::CHANNEL);

        self::assertNotSame($before->public, $after->public);
        self::assertNotSame($before->fingerprint(), $after->fingerprint());
        self::assertSame(8, \strlen($before->fingerprint()));
    }

    public function testWithoutASecretThereIsNone(): void
    {
        $this->expectException(\LogicException::class);
        new PushKeys('')->of(self::CHANNEL);
    }

    public function testThePrivateHalfIsNotPrinted(): void
    {
        $key = new PushKeys('secret')->of(self::CHANNEL);

        self::assertStringNotContainsString($key->private, print_r($key, true));
    }

    /**
     * By the table "waiting" in PushPlan, and within the 32 characters of RFC 8030.
     */
    public function testAReminderReplacesNoAnswer(): void
    {
        $topics = [];
        foreach (PushKind::cases() as $kind) {
            $topics[$kind->value] = new PushKeys('secret')->topic(self::CHANNEL, $kind);
        }

        self::assertSame($topics['confirmed'], $topics['declined']);
        self::assertSame($topics['confirmed'], $topics['moved']);
        self::assertSame($topics['reminder24'], $topics['reminder2']);
        self::assertNotSame($topics['confirmed'], $topics['reminder24']);
        self::assertNotSame($topics['confirmed'], new PushKeys('secret')->topic(self::OTHER, PushKind::Confirmed));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32} [A-Za-z0-9_-]{32}$/D', $topics['confirmed'] . ' ' . $topics['reminder24']);
    }

    public function testAReferenceIsNotTheId(): void
    {
        $reference = new PushKeys('secret')->reference(self::CHANNEL);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/D', $reference);
        self::assertNotSame($reference, new PushKeys('secret')->reference(self::OTHER));
        self::assertNotSame($reference, new PushKeys('another')->reference(self::CHANNEL));
    }
}
