<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Reservation;

use Doctrine\DBAL\Connection;

/**
 * Writes down every statement in its order, with BEGIN, COMMIT and ROLLBACK, and answers reads
 * from a function. Statements are kept on one line.
 */
final class FakeConnection extends Connection
{
    /** @var list<string> */
    public array $statements = [];

    /** @var list<array<array-key, mixed>> by the index of $statements */
    public array $parameters = [];

    /** As DBAL leaves it after a deadlock in a nested transaction. */
    public int $levelAfterFailure = 0;

    private int $level = 0;

    /**
     * @param \Closure(string, array<array-key, mixed>): mixed $answer for reads, null = nothing found
     */
    public function __construct(private readonly \Closure $answer)
    {
    }

    /**
     * The index of the first statement with this text.
     */
    public function position(string $text): ?int
    {
        return array_find_key($this->statements, static fn (string $statement): bool => str_contains($statement, $text));
    }

    #[\Override]
    public function transactional(\Closure $func): mixed
    {
        $this->note('BEGIN');
        $this->level = 1;

        try {
            $result = $func($this);
        } catch (\Throwable $exception) {
            $this->note('ROLLBACK');
            $this->level = $this->levelAfterFailure;

            throw $exception;
        }
        $this->level = 0;
        $this->note('COMMIT');

        return $result;
    }

    #[\Override]
    public function getTransactionNestingLevel(): int
    {
        return $this->level;
    }

    #[\Override]
    public function close(): void
    {
        $this->note('CLOSE');
        $this->level = 0;
    }

    #[\Override]
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->note($sql, $params);
        ($this->answer)($sql, $params);

        return 1;
    }

    #[\Override]
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return $this->read($query, $params) ?? false;
    }

    #[\Override]
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        return $this->read($query, $params) ?? false;
    }

    #[\Override]
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        return $this->read($query, $params) ?? [];
    }

    #[\Override]
    public function fetchAllAssociativeIndexed(string $query, array $params = [], array $types = []): array
    {
        return $this->read($query, $params) ?? [];
    }

    #[\Override]
    public function fetchAllKeyValue(string $query, array $params = [], array $types = []): array
    {
        return $this->read($query, $params) ?? [];
    }

    #[\Override]
    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array
    {
        return $this->read($query, $params) ?? [];
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function read(string $sql, array $params): mixed
    {
        $this->note($sql, $params);

        return ($this->answer)($sql, $params);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function note(string $sql, array $params = []): void
    {
        $this->statements[] = trim((string) preg_replace('/\s+/', ' ', $sql));
        $this->parameters[] = $params;
    }
}
