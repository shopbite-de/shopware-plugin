<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation\Push;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * SQLite without what it does not know: it has one writer, so there is nothing to lock.
 */
final class SqliteConnection extends Connection
{
    /** @var list<string> */
    public array $statements = [];

    #[\Override]
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->statements[] = trim($sql);

        if (preg_match('/ON DUPLICATE KEY UPDATE (\w+) = \1$/', $sql) === 1) {
            $sql = (string) preg_replace(['/^\s*INSERT/', '/ON DUPLICATE KEY .*$/'], ['INSERT OR IGNORE', ''], $sql);
        }

        return str_starts_with($sql, 'SET SESSION') ? 0 : parent::executeStatement($sql, $params, $types);
    }

    #[\Override]
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $this->statements[] = trim($query);

        return parent::fetchAssociative(str_replace(' FOR UPDATE', '', $query), $params, $types);
    }

    /**
     * SQLite tells text from bytes, and single ids are bound as text.
     */
    #[\Override]
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        return parent::fetchAllAssociative($query, $params, array_map(static fn (mixed $type): mixed => $type === ArrayParameterType::BINARY ? ArrayParameterType::STRING : $type, $types));
    }
}
