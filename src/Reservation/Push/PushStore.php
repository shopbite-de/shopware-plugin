<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Push;

use Doctrine\DBAL\Connection;

use function Psl\Type\int;
use function Psl\Type\nullable;
use function Psl\Type\string;

use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\ReservationStates;
use ShopBite\Reservation\ReservationStore;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The devices of the guests and what is planned for them, in plain SQL and no entity: no API of
 * Shopware shows or writes them.
 *
 * Every write runs under the lock of the book (ReservationStore::locked()), as the steps that plan
 * messages do. Without it a step fails when a worker takes a message it has just read: a deadlock, or
 * error 1020 of MariaDB (innodb_snapshot_isolation).
 *
 * A message is open while `claimed_at` is empty. A claimed one stays as the note that it was sent,
 * until its subscription is deleted; one that is not right any more is deleted.
 */
final readonly class PushStore
{
    private const string OPEN = 'm.claimed_at IS NULL AND m.due_at <= :now AND m.valid_until > :now';

    /** @psalm-suppress PossiblyUnusedMethod Constructed by the container */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<string> the latest one first
     */
    public function subscriptionIds(string $reservationId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM shopbite_reservation_push_subscription WHERE reservation_id = :reservation ORDER BY COALESCE(updated_at, created_at) DESC, id',
            ['reservation' => Uuid::fromHexToBytes($reservationId)],
        );

        return $ids;
    }

    /**
     * The subscription of a device for a reservation.
     *
     * @return array{id: string, isCurrent: bool, isSame: bool}|null whether it was made with this key, and has the same keys and language as the device
     */
    public function subscription(string $reservationId, #[\SensitiveParameter] string $endpoint, string $keyFingerprint, ?PushDevice $device = null): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(id)) AS id, p256dh, auth, language, key_fingerprint
             FROM shopbite_reservation_push_subscription WHERE reservation_id = :reservation AND endpoint_hash = :hash',
            ['reservation' => Uuid::fromHexToBytes($reservationId), 'hash' => hash('sha256', $endpoint, true)],
        );
        if ($row === false) {
            return null;
        }
        $isCurrent = $row['key_fingerprint'] === $keyFingerprint;

        return [
            'id' => string()->coerce($row['id']),
            'isCurrent' => $isCurrent,
            'isSame' => $isCurrent && $device !== null && [$row['p256dh'], $row['auth'], $row['language']] === [$device->publicKey, $device->auth, $device->language],
        ];
    }

    /**
     * @param ?string $id of the subscription it has already
     */
    public function save(string $reservationId, ?string $id, PushDevice $device, string $keyFingerprint, \DateTimeImmutable $now): string
    {
        $values = ['p256dh' => $device->publicKey, 'auth' => $device->auth, 'language' => $device->language, 'fingerprint' => $keyFingerprint, 'now' => self::stored($now)];
        if ($id !== null) {
            $this->connection->executeStatement(
                'UPDATE shopbite_reservation_push_subscription SET p256dh = :p256dh, auth = :auth, language = :language, key_fingerprint = :fingerprint, updated_at = :now WHERE id = :id',
                [...$values, 'id' => Uuid::fromHexToBytes($id)],
            );

            return $id;
        }
        $id = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO shopbite_reservation_push_subscription (id, reservation_id, endpoint_hash, endpoint, p256dh, auth, language, key_fingerprint, created_at)
             VALUES (:id, :reservation, :hash, :endpoint, :p256dh, :auth, :language, :fingerprint, :now)',
            [
                ...$values,
                'id' => Uuid::fromHexToBytes($id),
                'reservation' => Uuid::fromHexToBytes($reservationId),
                'hash' => hash('sha256', $device->endpoint, true),
                'endpoint' => $device->endpoint,
            ],
        );

        return $id;
    }

    /**
     * With everything planned for them (foreign key).
     *
     * @param list<string> $ids
     */
    public function remove(array $ids): void
    {
        foreach ($ids as $id) {
            $this->connection->executeStatement('DELETE FROM shopbite_reservation_push_subscription WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]);
        }
    }

    public function removeAll(string $salesChannelId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM shopbite_reservation_push_subscription WHERE reservation_id IN (SELECT id FROM shopbite_reservation WHERE sales_channel_id = :channel)',
            ['channel' => Uuid::fromHexToBytes($salesChannelId)],
        );
    }

    /**
     * Plans a message once: one with the same kind and occasion, sent or not, stays as it is.
     *
     * @param int  $occasion what tells it from others of its kind
     * @param bool $isKnown  the guest knows it already: only noted
     */
    public function plan(string $subscriptionId, PushKind $kind, int $occasion, \DateTimeImmutable $startsAt, \DateTimeImmutable $dueAt, \DateTimeImmutable $now, bool $isKnown = false): ?string
    {
        $key = ['subscription' => Uuid::fromHexToBytes($subscriptionId), 'kind' => $kind->value, 'occasion' => $occasion];
        if ($this->connection->fetchOne('SELECT 1 FROM shopbite_reservation_push_message WHERE subscription_id = :subscription AND kind = :kind AND occasion = :occasion', $key) !== false) {
            return null;
        }
        $id = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO shopbite_reservation_push_message (id, subscription_id, kind, occasion, starts_at, due_at, valid_until, claimed_at, attempts, created_at)
             VALUES (:id, :subscription, :kind, :occasion, :startsAt, :dueAt, :validUntil, :claimedAt, 0, :now)',
            [
                ...$key,
                'id' => Uuid::fromHexToBytes($id),
                'startsAt' => self::stored($startsAt),
                'dueAt' => self::stored($dueAt),
                'validUntil' => self::stored(PushPlan::validUntil($kind, $dueAt, $startsAt)),
                'claimedAt' => $isKnown ? self::stored($now) : null,
                'now' => self::stored($now),
            ],
        );

        return $id;
    }

    /**
     * Takes back `moved` that is not sent: there is a newer one.
     */
    public function unplanMoved(string $subscriptionId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM shopbite_reservation_push_message WHERE subscription_id = :subscription AND kind = :kind AND claimed_at IS NULL',
            ['subscription' => Uuid::fromHexToBytes($subscriptionId), 'kind' => PushKind::Moved->value],
        );
    }

    /**
     * Takes back every answer that is not sent. The reminders stay.
     */
    public function unplanAnswers(string $subscriptionId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM shopbite_reservation_push_message WHERE subscription_id = :subscription AND kind NOT IN (:day, :hours) AND claimed_at IS NULL',
            ['subscription' => Uuid::fromHexToBytes($subscriptionId), 'day' => PushKind::ReminderDay->value, 'hours' => PushKind::ReminderHours->value],
        );
    }

    /**
     * The newest message that was sent, or noted as known. Two in one millisecond: the later occasion.
     */
    public function lastHeard(string $subscriptionId): ?LastHeard
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT kind, starts_at FROM shopbite_reservation_push_message
             WHERE subscription_id = :subscription AND claimed_at IS NOT NULL ORDER BY claimed_at DESC, occasion DESC',
            ['subscription' => Uuid::fromHexToBytes($subscriptionId)],
        );

        return $rows === [] ? null : new LastHeard(
            PushKind::from(string()->coerce($rows[0]['kind'])),
            self::required($rows[0]['starts_at']),
            \in_array(PushKind::Confirmed->value, array_column($rows, 'kind'), true),
        );
    }

    /**
     * The start a claimed message names, when it is not the one it was planned for.
     */
    public function noteStart(string $messageId, \DateTimeImmutable $startsAt): void
    {
        $this->connection->executeStatement(
            'UPDATE shopbite_reservation_push_message SET starts_at = :startsAt WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($messageId), 'startsAt' => self::stored($startsAt)],
        );
    }

    /**
     * Whose message it is, null when it is gone. Without the lock, to know which one to take.
     */
    public function salesChannelId(string $messageId): ?string
    {
        return nullable(string())->coerce($this->connection->fetchOne(
            'SELECT LOWER(HEX(r.sales_channel_id)) FROM shopbite_reservation_push_message m
             INNER JOIN shopbite_reservation_push_subscription p ON p.id = m.subscription_id
             INNER JOIN shopbite_reservation r ON r.id = p.reservation_id
             WHERE m.id = :id',
            ['id' => Uuid::fromHexToBytes($messageId)],
        ) ?: null);
    }

    /**
     * True for the one caller that may send it now.
     */
    public function claim(string $messageId, \DateTimeImmutable $now): bool
    {
        return (int) $this->connection->executeStatement(
            'UPDATE shopbite_reservation_push_message SET claimed_at = :now, attempts = attempts + 1 WHERE id = :id AND claimed_at IS NULL AND due_at <= :now',
            ['id' => Uuid::fromHexToBytes($messageId), 'now' => self::stored($now)],
        ) === 1;
    }

    /**
     * Open again, from this moment on.
     */
    public function open(string $messageId, \DateTimeImmutable $dueAt): void
    {
        $this->connection->executeStatement(
            'UPDATE shopbite_reservation_push_message SET claimed_at = NULL, due_at = :dueAt WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($messageId), 'dueAt' => self::stored($dueAt)],
        );
    }

    public function drop(string $messageId): void
    {
        $this->connection->executeStatement('DELETE FROM shopbite_reservation_push_message WHERE id = :id', ['id' => Uuid::fromHexToBytes($messageId)]);
    }

    /**
     * Null when it is gone. A restaurant that has switched the messages off has none (removeAll()).
     */
    public function job(string $messageId, \DateTimeImmutable $now): ?PushJob
    {
        $row = $this->connection->fetchAssociative(
            'SELECT m.kind, m.starts_at AS planned_for, m.valid_until, m.attempts, LOWER(HEX(p.id)) AS subscription_id, p.endpoint, p.p256dh, p.auth, p.language, p.key_fingerprint,
                LOWER(HEX(r.id)) AS reservation_id, r.starts_at, r.hold_until, s.technical_name AS state
             FROM shopbite_reservation_push_message m
             INNER JOIN shopbite_reservation_push_subscription p ON p.id = m.subscription_id
             INNER JOIN shopbite_reservation r ON r.id = p.reservation_id
             INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE m.id = :id',
            ['id' => Uuid::fromHexToBytes($messageId)],
        );
        if ($row === false) {
            return null;
        }
        $state = string()->coerce($row['state']);

        return new PushJob(
            PushKind::from(string()->coerce($row['kind'])),
            self::required($row['planned_for']),
            self::required($row['valid_until']),
            int()->coerce($row['attempts']),
            string()->coerce($row['subscription_id']),
            string()->coerce($row['endpoint']),
            string()->coerce($row['p256dh']),
            string()->coerce($row['auth']),
            string()->coerce($row['language']),
            string()->coerce($row['key_fingerprint']),
            string()->coerce($row['reservation_id']),
            // As everywhere: the end of the hold time counts, not whether the task has written it down.
            $state === ReservationStates::REQUESTED && ReservationStore::moment($row['hold_until']) <= $now ? ReservationStates::EXPIRED : $state,
            self::required($row['starts_at']),
        );
    }

    /**
     * @return list<string> the sales channels that send messages
     */
    public function salesChannelIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(sales_channel_id)) FROM shopbite_reservation_settings WHERE guest_push = 1 AND mode <> :off',
            ['off' => ReservationSettings::OFF],
        );

        return $ids;
    }

    /**
     * The scheduled task runs only while a restaurant sends messages. Shopware registers it as active,
     * so its first run ends here; it leaves an inactive one alone.
     *
     * Somebody may switch the messages on at this moment, and then calls resumeTask(). Either that
     * comes after the task is inactive, or the setting is seen here the second time.
     */
    public function restTask(\DateTimeImmutable $now): void
    {
        if ($this->salesChannelIds() !== []) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE scheduled_task SET status = :inactive WHERE name = :name AND status = :scheduled',
            ['name' => PushRoundsTask::getTaskName(), 'inactive' => ScheduledTaskDefinition::STATUS_INACTIVE, 'scheduled' => ScheduledTaskDefinition::STATUS_SCHEDULED],
        );
        if ($this->salesChannelIds() !== []) {
            $this->resumeTask($now);
        }
    }

    public function resumeTask(\DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE scheduled_task SET status = :scheduled, next_execution_time = :now WHERE name = :name AND status = :inactive',
            ['name' => PushRoundsTask::getTaskName(), 'inactive' => ScheduledTaskDefinition::STATUS_INACTIVE, 'scheduled' => ScheduledTaskDefinition::STATUS_SCHEDULED, 'now' => self::stored($now)],
        );
    }

    /**
     * @return list<string> what is due, the oldest first
     */
    public function dueIds(string $salesChannelId, \DateTimeImmutable $now, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(m.id)) FROM shopbite_reservation_push_message m
             INNER JOIN shopbite_reservation_push_subscription p ON p.id = m.subscription_id
             INNER JOIN shopbite_reservation r ON r.id = p.reservation_id
             WHERE ' . self::OPEN . ' AND r.sales_channel_id = :channel
             ORDER BY m.due_at LIMIT ' . $limit,
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'now' => self::stored($now)],
        );

        return $ids;
    }

    /**
     * @return list<string> the subscriptions of visits that are over, or declined with nothing left to say
     */
    public function endedIds(string $salesChannelId, \DateTimeImmutable $now, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(p.id)) FROM shopbite_reservation_push_subscription p
             INNER JOIN shopbite_reservation r ON r.id = p.reservation_id
             INNER JOIN state_machine_state s ON s.id = r.state_id
             WHERE r.sales_channel_id = :channel AND (r.ends_at <= :now OR (s.technical_name = :declined
                AND NOT EXISTS (SELECT 1 FROM shopbite_reservation_push_message m WHERE m.subscription_id = p.id AND m.kind = :kind AND (m.claimed_at IS NULL OR m.claimed_at > :recently))))
             LIMIT ' . $limit,
            [
                'channel' => Uuid::fromHexToBytes($salesChannelId),
                'now' => self::stored($now),
                'declined' => ReservationStates::DECLINED,
                'kind' => PushKind::Declined->value,
                // It may be on its way, or the push service asks to wait.
                'recently' => self::stored($now->modify('-15 minutes')),
            ],
        );

        return $ids;
    }

    /**
     * The address of the shop, to which the operator of a push service can turn.
     */
    public function shopUrl(string $salesChannelId): ?string
    {
        $url = nullable(string())->coerce($this->connection->fetchOne(
            "SELECT url FROM sales_channel_domain WHERE sales_channel_id = :channel AND url LIKE 'https://%' ORDER BY created_at, url LIMIT 1",
            ['channel' => Uuid::fromHexToBytes($salesChannelId)],
        ) ?: null);

        return $url !== null && preg_match('#^https://[A-Za-z0-9.-]+#', $url, $origin) === 1 ? $origin[0] : null;
    }

    private static function required(mixed $stored): \DateTimeImmutable
    {
        return new \DateTimeImmutable(string()->coerce($stored), new \DateTimeZone('UTC'));
    }

    private static function stored(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
