<?php

namespace Noop\Eupago;

use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use LogicException;
use Noop\Eupago\Actions\ReprocessWebhookEvent;
use Noop\Eupago\Enums\AttemptStatus;
use Noop\Eupago\Enums\EventStatus;
use Noop\Eupago\Enums\FailureType;
use Noop\Eupago\Enums\PaymentMethod;
use Noop\Eupago\Exceptions\EupagoException;
use Noop\Eupago\Models\PaymentAttempt;
use Noop\Eupago\Models\PaymentWebhookEvent;
use SensitiveParameter;
use Throwable;

/**
 * Requests Multibanco references and MB WAY payments for a payable. Returns the attempt only once it
 * is pending; otherwise throws an EupagoException that says whether it is safe to try again.
 */
class Eupago
{
    private const COUNT_WINDOW_HOURS = 24;

    public function __construct(private readonly EupagoClient $client) {}

    /**
     * $expiresOn is a date (time and timezone ignored): the reference is valid until the end of that day in
     * Lisbon. Without it, eupago.multibanco_days applies; when that is null the reference has no deadline.
     * A valid pending reference of the same amount is returned unchanged (read $attempt->expires_at), except
     * that a request without a deadline only takes one without a deadline.
     */
    public function multibanco(Model $payable, int $amountCents, ?CarbonInterface $expiresOn = null): PaymentAttempt
    {
        $this->validate($amountCents);

        $days = config('eupago.multibanco_days');

        $until = match (true) {
            $expiresOn !== null => Date::parse($expiresOn->toDateString(), 'Europe/Lisbon')->endOfDay(),
            $days !== null => now('Europe/Lisbon')->addDays((int) $days)->endOfDay(),
            default => null,
        };

        if ($until !== null && $until->toDateString() < now('Europe/Lisbon')->toDateString()) {
            throw new EupagoException('The Multibanco expiry date is in the past.', FailureType::Rejected);
        }

        return $this->request(
            $payable,
            PaymentMethod::Multibanco,
            $amountCents,
            // Eloquent stores a date as formatted, without converting it: store it in the app's timezone.
            $until?->copy()->setTimezone(now()->getTimezone()),
            fn (PaymentAttempt $attempt) => $this->client->multibanco($attempt->identifier, $amountCents, $until),
        );
    }

    public function mbway(Model $payable, int $amountCents, #[SensitiveParameter] string $phone): PaymentAttempt
    {
        $this->validate($amountCents);

        if (! preg_match('/^(?:(?:\+|00)?351)?(\d{9})$/', (string) preg_replace('/\s+/', '', $phone), $matches)) {
            throw new EupagoException('The phone number is not a valid Portuguese number.', FailureType::Rejected);
        }

        $phone = $matches[1];

        return $this->request(
            $payable,
            PaymentMethod::Mbway,
            $amountCents,
            now()->addMinutes((int) config('eupago.mbway_minutes')),
            fn (PaymentAttempt $attempt) => $this->client->mbway($attempt->identifier, $amountCents, $phone),
        );
    }

    /**
     * Records an existing EuPago Multibanco reference as a pending attempt of $payable, without calling
     * EuPago. $identifier must be the `id` the reference was created with (the webhook finds attempts by
     * it) and $amountCents the amount it was created with. $expiresOn is a date (time and timezone
     * ignored): the reference is treated as valid until the end of that day in Lisbon; a past day is
     * accepted (eupago:expire closes it, a later payment still marks it paid); null is a reference without
     * a deadline. Idempotent by identifier.
     * When the row is new, webhook events already received for the identifier (orphaned) are processed again.
     */
    public function adoptMultibanco(Model $payable, string $identifier, string $entity, string $reference, int $amountCents, ?CarbonInterface $expiresOn): PaymentAttempt
    {
        $identifier = trim($identifier);
        $entity = (string) preg_replace('/\s+/', '', $entity);
        $reference = (string) preg_replace('/\s+/', '', $reference);

        if ($identifier === '' || mb_strlen($identifier) > 255 || ! preg_match('/^\d{5}$/', $entity) || ! preg_match('/^\d{9}$/', $reference) || $amountCents <= 0) {
            throw new EupagoException('The identifier, entity, reference or amount of the Multibanco reference is not valid.', FailureType::Rejected);
        }

        $open = PaymentAttempt::query()
            ->where('entity', $entity)
            ->where('reference', $reference)
            ->where('identifier', '!=', $identifier)
            ->whereIn('status', [AttemptStatus::Pending, AttemptStatus::Creating, AttemptStatus::Unknown])
            ->exists();

        if ($open) {
            throw new EupagoException('This Multibanco reference is already recorded under another identifier.', FailureType::Rejected);
        }

        $attempt = PaymentAttempt::createOrFirst(['identifier' => $identifier], [
            'payable_type' => $payable->getMorphClass(),
            'payable_id' => $payable->getKey(),
            'method' => PaymentMethod::Multibanco,
            'amount_cents' => $amountCents,
            'entity' => $entity,
            'reference' => $reference,
            'status' => AttemptStatus::Pending,
            // Eloquent stores a date as formatted, without converting it: store it in the app's timezone.
            'expires_at' => $expiresOn === null ? null : Date::parse($expiresOn->toDateString(), 'Europe/Lisbon')->endOfDay()->setTimezone(now()->getTimezone()),
        ]);

        // A payment of a legacy reference may have arrived before it was adopted.
        if ($attempt->wasRecentlyCreated) {
            PaymentWebhookEvent::query()
                ->where('identifier', $identifier)
                ->where('status', EventStatus::Orphaned)
                ->lazyById()
                ->each(fn (PaymentWebhookEvent $event) => ReprocessWebhookEvent::run($event));
        }

        // An existing row is never changed: it is returned only when it records this same reference.
        $same = $attempt->payable_type === $payable->getMorphClass()
            && (string) $attempt->payable_id === (string) $payable->getKey()
            && $attempt->method === PaymentMethod::Multibanco
            && $attempt->entity === $entity
            && $attempt->reference === $reference
            && $attempt->amount_cents === $amountCents;

        if (! $same) {
            throw new EupagoException('This identifier is already used by another attempt.', FailureType::Rejected);
        }

        return $attempt;
    }

    private function validate(int $amountCents): void
    {
        $this->client->assertConfigured();

        if ($amountCents <= 0) {
            throw new EupagoException('The amount must be greater than zero.', FailureType::Rejected);
        }
    }

    /**
     * @param  Closure(PaymentAttempt): array{entity: string|null, reference: string, transaction_id: string|null}  $send
     */
    private function request(Model $payable, PaymentMethod $method, int $amountCents, ?DateTimeInterface $expiresAt, Closure $send): PaymentAttempt
    {
        // A caller's rollback would erase the creating/unknown row that prevents a second payable reference.
        // Tests are exempt unless allow_transactions_in_tests is false; then only the test's own wrapper is.
        if (! (app()->runningUnitTests() && (bool) config('eupago.allow_transactions_in_tests')) && $this->insideTransaction()) {
            throw new LogicException('Eupago requests must not run inside a database transaction: a rollback would erase the attempt record and allow a duplicate payable reference.');
        }

        try {
            return Cache::lock("eupago:payable:{$payable->getMorphClass()}:{$payable->getKey()}", 30)
                ->block(10, fn () => $this->locked($payable, $method, $amountCents, $expiresAt, $send));
        } catch (LockTimeoutException) {
            throw new EupagoException('Another payment request for this payable is in progress.', FailureType::Blocked);
        }
    }

    /**
     * @param  Closure(PaymentAttempt): array{entity: string|null, reference: string, transaction_id: string|null}  $send
     */
    private function locked(Model $payable, PaymentMethod $method, int $amountCents, ?DateTimeInterface $expiresAt, Closure $send): PaymentAttempt
    {
        $unresolved = $this->attempts($payable)->whereIn('status', [AttemptStatus::Creating, AttemptStatus::Unknown])->latest('id')->first();

        if ($unresolved !== null) {
            throw new EupagoException('An earlier payment request for this payable has an unknown outcome.', FailureType::Blocked, $unresolved);
        }

        if ($method === PaymentMethod::Multibanco) {
            $pending = $this->attempts($payable)
                ->where('method', PaymentMethod::Multibanco)
                ->where('status', AttemptStatus::Pending)
                ->where('amount_cents', $amountCents)
                // Without a deadline asked for, one that will expire is not enough: a new reference is created.
                ->where(fn (Builder $query) => $query->whereNull('expires_at')
                    ->when($expiresAt !== null, fn (Builder $query) => $query->orWhere('expires_at', '>', now())))
                ->latest('id')
                ->first();

            if ($pending !== null) {
                return $pending;
            }
        }

        // An attempt counts for 24 hours after it was created: a burst is capped, but old references still
        // payable (of earlier amounts, or without a deadline) never block the payable. Refusals without a
        // reference count for 15 minutes only.
        $counted = $this->attempts($payable)->where(
            fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('created_at', '>=', now()->subHours(self::COUNT_WINDOW_HOURS))
                    ->where(fn (Builder $query) => $query->where('status', '!=', AttemptStatus::Failed)->orWhereNotNull('reference')))
                ->orWhere('created_at', '>=', now()->subMinutes(15))
        );

        if ($counted->count() >= (int) config('eupago.max_attempts')) {
            throw new EupagoException('This payable reached the maximum number of payment attempts.', FailureType::Blocked);
        }

        $prefix = config('eupago.prefix');

        $attempt = PaymentAttempt::create([
            'payable_type' => $payable->getMorphClass(),
            'payable_id' => $payable->getKey(),
            'identifier' => (is_string($prefix) && $prefix !== '' ? $prefix.'-' : '').Str::ulid(),
            'method' => $method,
            'amount_cents' => $amountCents,
            'status' => AttemptStatus::Creating,
            'expires_at' => $expiresAt,
        ]);

        try {
            $result = $send($attempt);
        } catch (EupagoException $e) {
            $this->settle($attempt, [AttemptStatus::Creating], [
                'status' => $e->type === FailureType::Rejected ? AttemptStatus::Failed : AttemptStatus::Unknown,
                'error_message' => $e->getMessage(),
            ]);

            throw new EupagoException($e->getMessage(), $e->type, $attempt);
        } catch (Throwable) {
            // Not chained and not echoed: the original could carry the request body or the API key.
            $message = 'The payment request failed unexpectedly; a payable reference may exist.';
            $this->settle($attempt, [AttemptStatus::Creating], ['status' => AttemptStatus::Unknown, 'error_message' => $message]);

            throw new EupagoException($message, FailureType::Unknown, $attempt);
        }

        // Also from unknown: eupago:recover may have given up on a request that was only slow.
        $this->settle($attempt, [AttemptStatus::Creating, AttemptStatus::Unknown], [
            'status' => AttemptStatus::Pending,
            'entity' => $result['entity'],
            'reference' => $result['reference'],
            'transaction_id' => $result['transaction_id'],
            'error_message' => null,
        ]);

        return $attempt;
    }

    /**
     * Whether the caller opened a transaction on the attempt's connection. The testing manager of
     * RefreshDatabase and DatabaseTransactions leaves its wrapping transaction out of callbackApplicableTransactions().
     */
    private function insideTransaction(): bool
    {
        $connection = (new PaymentAttempt)->getConnection();
        $name = $connection->getName();
        /** @var DatabaseTransactionsManager $manager */
        $manager = app('db.transactions');
        $wrapping = $manager->getPendingTransactions()->where('connection', $name)->count()
            - $manager->callbackApplicableTransactions()->where('connection', $name)->count();

        return $connection->transactionLevel() > $wrapping;
    }

    /**
     * Applies the outcome of the request only while the attempt is still in one of $from: a request
     * that took long may have been resolved meanwhile (eupago:recover, a webhook). Refreshes the attempt.
     *
     * @param  list<AttemptStatus>  $from
     * @param  array<string, mixed>  $values
     */
    private function settle(PaymentAttempt $attempt, array $from, array $values): void
    {
        PaymentAttempt::query()->whereKey($attempt->id)->whereIn('status', $from)->update($values);
        $attempt->refresh();
    }

    /**
     * @return Builder<PaymentAttempt>
     */
    private function attempts(Model $payable): Builder
    {
        return PaymentAttempt::query()
            ->where('payable_type', $payable->getMorphClass())
            ->where('payable_id', $payable->getKey());
    }
}
