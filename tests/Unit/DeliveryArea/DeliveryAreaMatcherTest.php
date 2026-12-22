<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\DeliveryArea;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreaMatcher;

#[CoversClass(DeliveryAreaMatcher::class)]
#[UsesClass(DeliveryAreaCollection::class)]
#[UsesClass(DeliveryAreaEntity::class)]
class DeliveryAreaMatcherTest extends TestCase
{
    #[DataProvider('postalCodes')]
    public function testPostalCodesIgnoreBlanksAndCase(string $configured, string $address, bool $served): void
    {
        $areas = new DeliveryAreaCollection([self::area('a', [[$configured, null]])]);

        $this->assertSame($served, DeliveryAreaMatcher::match($areas, $address, 'Musterstadt') !== null);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function postalCodes(): iterable
    {
        yield 'equal' => ['12345', '12345', true];
        yield 'blanks in the address' => ['12345', " 12 345\u{a0}", true];
        yield 'blanks and case in the area' => ['1234 ab', '1234AB', true];
        yield 'other code' => ['12345', '12346', false];
        yield 'prefix only' => ['12345', '1234', false];
        yield 'address without code' => ['12345', ' ', false];
        yield 'empty entry never matches' => [' ', '', false];
        yield 'country prefix is part of the code' => ['12345', 'D-12345', false];
        yield 'invalid UTF-8' => ['12345', "12345\xff", false];
    }

    #[DataProvider('localities')]
    public function testLocalitiesIgnoreCaseAccentsAndPunctuation(string $configured, string $address, bool $served): void
    {
        $areas = new DeliveryAreaCollection([self::area('a', [['12345', $configured]])]);

        $this->assertSame($served, DeliveryAreaMatcher::match($areas, '12345', $address) !== null);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function localities(): iterable
    {
        yield 'equal' => ['Müsterdorf', 'Müsterdorf', true];
        yield 'case' => ['Müsterdorf', ' MÜSTERDORF ', true];
        yield 'umlaut spelled out' => ['Müsterdorf', 'Muesterdorf', true];
        yield 'umlaut dropped' => ['Müsterdorf', 'Musterdorf', true];
        yield 'umlaut decomposed' => ['Müsterdorf', "Mu\u{308}sterdorf", true];
        yield 'sharp s' => ['Großmuster', 'GROSSMUSTER', true];
        yield 'accent' => ['Mustér', 'muster', true];
        yield 'hyphen and blanks' => ['Musterstadt-Nord', 'Musterstadt  Nord', true];
        yield 'other place' => ['Müsterdorf', 'Musterstadt', false];
        yield 'part of a longer name' => ['Musterstadt', 'Musterstadt-Nord', false];
        yield 'no locality in the address' => ['Müsterdorf', '', false];
        yield 'abbreviations are not resolved' => ['Sankt Muster', 'St. Muster', false];
    }

    public function testAreaThatNamesTheLocalityWinsOverTheWholePostalCode(): void
    {
        $areas = new DeliveryAreaCollection([
            self::area('whole', [['12345', null]]),
            self::area('village', [['12345', 'Müsterdorf']]),
        ]);

        $this->assertSame('village', DeliveryAreaMatcher::match($areas, '12345', 'Musterdorf')?->getId());
        $this->assertSame('whole', DeliveryAreaMatcher::match($areas, '12345', 'Musterstadt')?->getId());
        $this->assertSame('whole', DeliveryAreaMatcher::match($areas, '12345', '')?->getId());
    }

    public function testTheFirstOfOverlappingAreasWins(): void
    {
        $first = self::area('first', [['12345', null], ['12346', 'Musterdorf']]);
        $second = self::area('second', [['12345', null], ['12346', 'Musterdorf']]);

        $this->assertSame('first', DeliveryAreaMatcher::match(new DeliveryAreaCollection([$first, $second]), '12345', 'Musterstadt')?->getId());
        $this->assertSame('second', DeliveryAreaMatcher::match(new DeliveryAreaCollection([$second, $first]), '12345', 'Musterstadt')?->getId());
        $this->assertSame('first', DeliveryAreaMatcher::match(new DeliveryAreaCollection([$first, $second]), '12346', 'Musterdorf')?->getId());
    }

    public function testBlankLocalityMeansTheWholePostalCode(): void
    {
        $areas = new DeliveryAreaCollection([self::area('a', [['12345', ' ']])]);

        $this->assertSame('a', DeliveryAreaMatcher::match($areas, '12345', 'Musterstadt')?->getId());
        $this->assertFalse(DeliveryAreaMatcher::dependsOnLocality($areas, '12345'));
    }

    public function testUnusableLocalityMatchesNothing(): void
    {
        foreach (['-', ' - ', '...', "\u{301}"] as $locality) {
            $area = self::area('a', [['12345', $locality]]);
            $areas = new DeliveryAreaCollection([$area]);

            $this->assertNull(DeliveryAreaMatcher::match($areas, '12345', 'Musterstadt'));
            $this->assertNull(DeliveryAreaMatcher::match($areas, '12345', $locality));
            $this->assertNull(DeliveryAreaMatcher::match($areas, '12345', ''));
            $this->assertFalse(DeliveryAreaMatcher::dependsOnLocality($areas, '12345'));
            $this->assertFalse(DeliveryAreaMatcher::isUsable($area));
        }
    }

    public function testAreaIsUsableWithOneUsableEntry(): void
    {
        $this->assertFalse(DeliveryAreaMatcher::isUsable(self::area('a', [])));
        foreach ([' ', '-', "\u{200b}"] as $postalCode) {
            $area = self::area('a', [[$postalCode, null]]);
            $this->assertFalse(DeliveryAreaMatcher::isUsable($area));
            $this->assertNull(DeliveryAreaMatcher::match(new DeliveryAreaCollection([$area]), $postalCode, 'Musterstadt'));
        }
        $this->assertTrue(DeliveryAreaMatcher::isUsable(self::area('a', [['12345', '-'], ['12345', null]])));
    }

    public function testDependsOnLocality(): void
    {
        $areas = new DeliveryAreaCollection([self::area('a', [['12345', null], ['12346', 'Musterdorf']])]);

        $this->assertTrue(DeliveryAreaMatcher::dependsOnLocality($areas, '12 346'));
        $this->assertFalse(DeliveryAreaMatcher::dependsOnLocality($areas, '12345'));
        $this->assertFalse(DeliveryAreaMatcher::dependsOnLocality($areas, '99999'));
    }

    /**
     * @param list<array{string, string|null}> $postalCodes
     */
    public static function area(string $id, array $postalCodes, float $minimum = 0.0, float $fee = 0.0): DeliveryAreaEntity
    {
        $area = new DeliveryAreaEntity();
        $area->assign([
            'id' => $id,
            'name' => 'Area ' . $id,
            'active' => true,
            'position' => 0,
            'postalCodes' => array_map(static fn (array $entry): array => ['postalCode' => $entry[0], 'locality' => $entry[1]], $postalCodes),
            'minimumOrderValue' => $minimum,
            'deliveryFee' => $fee,
        ]);
        $area->setUniqueIdentifier($id);

        return $area;
    }
}
