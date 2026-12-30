<?php

declare(strict_types=1);

namespace ShopBite\Reservation\Api;

use ShopBite\Reservation\Entry;
use ShopBite\Reservation\RequestFields;
use ShopBite\Reservation\ReservationBook;
use ShopBite\Reservation\ReservationRefused;
use ShopBite\Reservation\ReservationSettings;
use ShopBite\Reservation\RoomPlan;
use ShopBite\Reservation\Step;
use ShopBite\Reservation\StepRequest;
use ShopBite\Staff\BranchBinding;
use Shopware\Core\Framework\Context;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin API for the backoffice: the table reservations of one sales channel. Contract: README,
 * "Table reservations".
 *
 * The privileges are the plugin's own and named differently from the entity shopbite_reservation:
 * a role with a privilege on the entity could change states past the check of the free table. Users
 * bound to branches (BranchBinding) reach only these sales channels.
 *
 * @psalm-api Registered through routes.xml
 */
#[Route(
    path: '/api/_action/shopbite/reservations/{salesChannelId}',
    name: 'api.action.shopbite.reservations.',
    requirements: ['salesChannelId' => '[0-9a-f]{32}', 'id' => '[0-9a-f]{32}'],
    defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api']],
)]
final readonly class ReservationRoute
{
    public const string READ_PRIVILEGE = 'shopbite_reservation_desk:read';

    public const string UPDATE_PRIVILEGE = 'shopbite_reservation_desk:update';

    public const string SETUP_PRIVILEGE = 'shopbite_reservation_setup:update';

    /** With both ends. Enough to list what a long holiday affects. */
    private const int MAX_DAYS = 62;

    public function __construct(private ReservationBook $book, private BranchBinding $branchBinding)
    {
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/settings', name: 'settings.read', defaults: ['_acl' => [self::READ_PRIVILEGE]], methods: ['GET'])]
    public function settings(string $salesChannelId, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, fn (\DateTimeZone $timeZone): array => $this->book->settings($salesChannelId, $timeZone));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/settings', name: 'settings.update', defaults: ['_acl' => [self::SETUP_PRIVILEGE]], methods: ['PATCH'])]
    public function changeSettings(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, fn (\DateTimeZone $timeZone): array => $this->book->changeSettings($salesChannelId, $timeZone, $request->request->all()));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/tables', name: 'tables.read', defaults: ['_acl' => [self::READ_PRIVILEGE]], methods: ['GET'])]
    public function tables(string $salesChannelId, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, fn (): array => $this->book->tables($salesChannelId));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/tables', name: 'tables.replace', defaults: ['_acl' => [self::SETUP_PRIVILEGE]], methods: ['PUT'])]
    public function replaceTables(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, fn (): array => $this->book->replaceTables($salesChannelId, RoomPlan::fromBody($request->request->all())));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '', name: 'days', defaults: ['_acl' => [self::READ_PRIVILEGE]], methods: ['GET'])]
    public function days(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, function (\DateTimeZone $timeZone) use ($salesChannelId, $request, $context): array {
            $fields = new RequestFields($request->query->all(), ['day', 'until']);
            $day = $fields->day('day');
            $until = $fields->has('until') ? $fields->day('until') : $day;
            $utc = new \DateTimeZone('UTC');
            $more = (int) new \DateTimeImmutable($day, $utc)->diff(new \DateTimeImmutable($until, $utc))->format('%r%a');
            if ($more < 0 || $more >= self::MAX_DAYS) {
                throw $fields->invalid('until', \sprintf('must not be before day, and at most %d days in all.', self::MAX_DAYS));
            }

            return $this->book->days($salesChannelId, $timeZone, $day, $more + 1, $context);
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/requests', name: 'requests', defaults: ['_acl' => [self::READ_PRIVILEGE]], methods: ['GET'])]
    public function requests(string $salesChannelId, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, fn (\DateTimeZone $timeZone): array => $this->book->requests($salesChannelId, $timeZone));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/free-tables', name: 'free_tables', defaults: ['_acl' => [self::READ_PRIVILEGE]], methods: ['GET'])]
    public function freeTables(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, function (\DateTimeZone $timeZone) use ($salesChannelId, $request, $context): array {
            $fields = self::query($request, ['people', 'startsAt', 'reservationId', 'step']);
            $step = $fields->has('step') ? Step::from($fields->matching('step', '/^(seat|change)$/D', 'must be "seat" or "change".')) : null;

            return $this->book->freeTables(
                $salesChannelId,
                $timeZone,
                $fields->has('people') ? $fields->int('people', 1, ReservationSettings::MAX_PEOPLE) : null,
                $fields->has('startsAt') ? $fields->moment('startsAt') : null,
                $fields->has('reservationId') || $step !== null ? $fields->id('reservationId') : null,
                $step,
                $context,
            );
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/free-times', name: 'free_times', defaults: ['_acl' => [self::READ_PRIVILEGE]], methods: ['GET'])]
    public function freeTimes(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, function (\DateTimeZone $timeZone) use ($salesChannelId, $request, $context): array {
            $fields = self::query($request, ['day', 'people', 'reservationId']);

            return $this->book->freeTimes(
                $salesChannelId,
                $timeZone,
                $fields->day('day'),
                $fields->has('people') ? $fields->int('people', 1, ReservationSettings::MAX_PEOPLE) : null,
                $fields->has('reservationId') ? $fields->id('reservationId') : null,
                $context,
            );
        });
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '', name: 'enter', defaults: ['_acl' => [self::UPDATE_PRIVILEGE]], methods: ['POST'])]
    public function enter(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->created($salesChannelId, $context, fn (\DateTimeZone $timeZone): array => $this->book->enter($salesChannelId, $timeZone, Entry::fromBody($request->request->all()), $context));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/walk-in', name: 'walk_in', defaults: ['_acl' => [self::UPDATE_PRIVILEGE]], methods: ['POST'])]
    public function walkIn(string $salesChannelId, Request $request, Context $context): JsonResponse
    {
        return $this->created($salesChannelId, $context, fn (\DateTimeZone $timeZone): array => $this->book->walkIn($salesChannelId, $timeZone, $request->request->all(), $context));
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    #[Route(path: '/{id}/{step}', name: 'step', requirements: ['step' => 'confirm|decline|cancel|seat|no-show|free|move|change|restore|resume'], defaults: ['_acl' => [self::UPDATE_PRIVILEGE]], methods: ['POST'])]
    public function step(string $salesChannelId, string $id, string $step, Request $request, Context $context): JsonResponse
    {
        return $this->answer($salesChannelId, $context, fn (\DateTimeZone $timeZone): array => $this->book->step(
            $salesChannelId,
            $timeZone,
            $id,
            self::stepRequest(Step::from($step), $request->request->all()),
            $context,
        ));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function stepRequest(Step $step, array $body): StepRequest
    {
        $fields = new RequestFields($body, match ($step) {
            Step::Move => ['revision', 'startsAt', 'tableIds'],
            Step::Change => ['revision', 'people', 'name', 'phone', 'note', 'startsAt', 'tableIds'],
            Step::Confirm, Step::Seat, Step::Restore, Step::Resume => ['revision', 'tableIds'],
            default => ['revision'],
        });
        $request = new StepRequest(
            $step,
            $fields->int('revision', 1, \PHP_INT_MAX),
            $fields->has('startsAt') ? $fields->moment('startsAt') : null,
            $fields->has('tableIds') ? $fields->ids('tableIds', Entry::MAX_TABLES) : null,
            $step === Step::Change ? self::details($fields) : [],
        );
        if ($step === Step::Change && $request->startsAt === null && $request->tableIds === null && $request->details === []) {
            throw $fields->invalid('people', 'or another field to change is needed.');
        }
        if ($step === Step::Move && $request->startsAt === null && $request->tableIds === null) {
            throw $fields->invalid('startsAt', 'or tableIds is needed.');
        }

        return $request;
    }

    /**
     * @return array{people?: int, name?: string, phone?: ?string, note?: ?string}
     */
    private static function details(RequestFields $fields): array
    {
        $details = [];
        if ($fields->names('people')) {
            $details['people'] = $fields->int('people', 1, ReservationSettings::MAX_PEOPLE);
        }
        if ($fields->names('name')) {
            $details['name'] = $fields->text('name', Entry::MAX_NAME);
        }
        if ($fields->names('phone')) {
            $details['phone'] = $fields->optionalText('phone', Entry::MAX_PHONE);
        }
        if ($fields->names('note')) {
            $details['note'] = $fields->optionalText('note', Entry::MAX_NOTE);
        }

        return $details;
    }

    /**
     * A query string has no numbers.
     *
     * @param list<string> $allowed
     */
    private static function query(Request $request, array $allowed): RequestFields
    {
        $query = $request->query->all();
        if (\is_string($query['people'] ?? null) && preg_match('/^\d{1,3}$/D', $query['people']) === 1) {
            $query['people'] = (int) $query['people'];
        }

        return new RequestFields($query, $allowed);
    }

    /**
     * 201 when this request made the reservation, 200 when an earlier one did.
     *
     * @param callable(\DateTimeZone): array{array<string, mixed>, bool} $work
     */
    private function created(string $salesChannelId, Context $context, callable $work): JsonResponse
    {
        $isNew = false;
        $response = $this->answer($salesChannelId, $context, function (\DateTimeZone $timeZone) use ($work, &$isNew): array {
            [$reservation, $isNew] = $work($timeZone);

            return $reservation;
        });

        return $isNew ? $response->setStatusCode(Response::HTTP_CREATED) : $response;
    }

    /**
     * Branch and sales channel are checked first, before anything of the request is read.
     *
     * @param callable(\DateTimeZone): array<string, mixed> $work
     */
    private function answer(string $salesChannelId, Context $context, callable $work): JsonResponse
    {
        try {
            if (!$this->branchBinding->allows($context, $salesChannelId)) {
                throw new ReservationRefused(ReservationRefused::BRANCH);
            }
            $response = new JsonResponse($work($this->book->timeZone($salesChannelId)));
        } catch (ReservationRefused $refused) {
            $response = $refused->toResponse();
        }
        // Guest data: no cache in between keeps it.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
