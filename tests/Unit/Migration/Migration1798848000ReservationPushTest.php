<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ShopBite\Migration\Migration1798848000ReservationPush;
use ShopBite\Tests\Unit\Reservation\FakeConnection;

#[CoversClass(Migration1798848000ReservationPush::class)]
class Migration1798848000ReservationPushTest extends TestCase
{
    /**
     * A second run adds nothing. In real databases: tests/EndToEnd/reservations.mjs.
     */
    #[TestWith([false, 1])]
    #[TestWith([true, 0])]
    public function testAddsOnlyWhatIsMissing(bool $isThere, int $alterations): void
    {
        $connection = new FakeConnection(static fn (): ?array => $isThere ? ['Field' => 'guest_push'] : null);
        new Migration1798848000ReservationPush()->update($connection);

        self::assertCount($alterations, array_filter($connection->statements, static fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
        $created = array_filter($connection->statements, static fn (string $sql): bool => str_starts_with($sql, 'CREATE TABLE'));
        self::assertCount(2, $created);
        foreach ($created as $sql) {
            self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS', $sql);
            self::assertStringContainsString('ON DELETE CASCADE', $sql);
        }
    }
}
