<?php

declare(strict_types=1);

namespace ShopBite\Login;

use Doctrine\DBAL\Connection;
use Psl\Type;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A change of the context (PATCH /store-api/context) does not bring back a login that ended meanwhile.
 *
 * Shopware reads the context when the request starts and saves it at the end with the customer it read
 * then. A logout removes the row of the token or gives it a new token; a changed or reset password and a
 * deleted account take the customer out of the row or remove it. The save wrote the customer back.
 *
 * Every change of a login (`save()` with a customer) looks at the row of its token first and holds it
 * until the save is done, so a login ends either before the look or after the save:
 *
 * | Row of the token now           | Happened meanwhile                     | Saved                       |
 * |--------------------------------|----------------------------------------|-----------------------------|
 * | the same customer              | nothing, or another change             | as Shopware does            |
 * | the same customer, expired     | the lifetime ran out in this request   | as Shopware does (goes on)  |
 * | none, the customer has an      | nothing: the request came with that    | as Shopware does (that row  |
 * | expired one with another token | expired token and got a new one        | gets the new token)         |
 * | none otherwise                 | logout, new token, account deleted     | the change, without a login |
 * | no customer                    | password changed or reset              | the change, without a login |
 * | another customer               | does not happen: a login changes token | nothing                     |
 *
 * The third row: since Shopware's `load()` reads the customer from the column (6.7.17.1 does, 6.7.5.1
 * does not), a request with an expired token has a new token without a row, and still the customer. A
 * logout never looks like that: it writes `updated_at`. Of two such requests at once one keeps the
 * login, as in Shopware (there the last one, here the first).
 *
 * Not looked at, because they do not claim a login from before:
 * - saves without a customer: visitors, also their first context. They cost no extra query.
 * - saves that name the customer in the parameters: login and registration, which start a login.
 *
 * Shopware's class has no interface, so this extends it and passes every public method on
 * (EndedLoginContextPersisterTest finds a new one).
 *
 * @psalm-api
 */
final class EndedLoginContextPersister extends SalesChannelContextPersister
{
    public function __construct(
        private readonly SalesChannelContextPersister $inner,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $newParameters
     */
    #[\Override]
    public function save(string $token, array $newParameters, string $salesChannelId, ?string $customerId = null): void
    {
        if ($customerId === null || \array_key_exists(SalesChannelContextService::CUSTOMER_ID, $newParameters)) {
            $this->inner->save($token, $newParameters, $salesChannelId, $customerId);

            return;
        }

        RetryableTransaction::retryable($this->connection, function () use ($token, $newParameters, $salesChannelId, $customerId): void {
            $row = $this->lock($salesChannelId, 'token', $token);
            $current = $row === null
                ? $this->customerOfExpiredLogin($token, $salesChannelId, $customerId)
                : self::customerOf($row);

            if ($current === $customerId) {
                $this->inner->save($token, $newParameters, $salesChannelId, $customerId);
            } elseif ($current === null) {
                // The addresses belong to the customer.
                unset($newParameters[SalesChannelContextService::BILLING_ADDRESS_ID], $newParameters[SalesChannelContextService::SHIPPING_ADDRESS_ID]);
                $this->inner->save($token, $newParameters, $salesChannelId);
            }
        });
    }

    #[\Override]
    public function delete(string $token, string $salesChannelId, ?string $customerId = null): void
    {
        $this->inner->delete($token, $salesChannelId, $customerId);
    }

    #[\Override]
    public function replace(string $oldToken, SalesChannelContext $context): string
    {
        return $this->inner->replace($oldToken, $context);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function load(string $token, string $salesChannelId, ?string $customerId = null): array
    {
        return $this->inner->load($token, $salesChannelId, $customerId);
    }

    /**
     * This locks the key of the customer, then the row. A save holds the row and, before Shopware 6.7.14.0
     * (`REPLACE`), then needs the key: a deadlock, which the database ends by refusing this statement. Not
     * avoided by another order in `save()`, because `replace()` (logout, login) and `delete()` lock the row
     * first and would meet it instead. Tried again it is safe: one statement, the same result.
     * When every try fails, the error reaches the request: the new password is already stored then and the
     * old login still lives, so the guest has to repeat the reset.
     */
    #[\Override]
    public function revokeAllCustomerTokens(string $customerId, string ...$preserveTokens): void
    {
        RetryableQuery::retryable($this->connection, function () use ($customerId, $preserveTokens): void {
            $this->inner->revokeAllCustomerTokens($customerId, ...$preserveTokens);
        });
    }

    private function customerOfExpiredLogin(string $token, string $salesChannelId, string $customerId): ?string
    {
        if ($this->lock($salesChannelId, 'customer_id', Uuid::fromHexToBytes($customerId)) === null) {
            return null;
        }

        // The token has no row, so this reads the customer's.
        $login = $this->inner->load($token, $salesChannelId, $customerId);

        return ($login['expired'] ?? false) === true ? $customerId : null;
    }

    /**
     * The token is the primary key, sales channel and customer are a unique key: never more than one row.
     *
     * @param 'token'|'customer_id' $column
     *
     * @return array{customer_id: string|null, payload: string}|null
     */
    private function lock(string $salesChannelId, string $column, string $value): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT customer_id, payload FROM sales_channel_api_context
             WHERE sales_channel_id = :salesChannelId AND ' . $column . ' = :value FOR UPDATE',
            ['salesChannelId' => Uuid::fromHexToBytes($salesChannelId), 'value' => $value],
        );

        return $row === false
            ? null
            : Type\shape(['customer_id' => Type\nullable(Type\string()), 'payload' => Type\string()])->coerce($row);
    }

    /**
     * The customer is in the column, or only in the payload (a context that the Administration or a
     * restored token made), as in Shopware's `load()`.
     *
     * @param array{customer_id: string|null, payload: string} $row
     */
    private static function customerOf(array $row): ?string
    {
        if ($row['customer_id'] !== null) {
            return Uuid::fromBytesToHex($row['customer_id']);
        }

        $payload = json_decode($row['payload'], true, 512, \JSON_THROW_ON_ERROR);
        $customerId = \is_array($payload) ? $payload[SalesChannelContextService::CUSTOMER_ID] ?? null : null;

        return \is_string($customerId) ? $customerId : null;
    }
}
