<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ShopBite\Reservation\ReservationDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\ReadProtection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\WriteProtection;

#[CoversClass(ReservationDefinition::class)]
class ReservationDefinitionTest extends TestCase
{
    public function testNoApiClientReadsOrWritesTheEntity(): void
    {
        $protections = new ReservationDefinition()->getProtections();

        foreach ([ReadProtection::class, WriteProtection::class] as $class) {
            $protection = $protections->get($class);
            self::assertInstanceOf($class, $protection);
            self::assertSame([Context::SYSTEM_SCOPE], $protection->getAllowedScopes());
        }
    }
}
