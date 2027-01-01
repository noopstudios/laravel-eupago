<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Noop\Eupago\Actions\DismissWebhookEvent;
use Noop\Eupago\Enums\AttemptStatus;
use Noop\Eupago\Enums\EventStatus;
use Noop\Eupago\Facades\Eupago;
use Noop\Eupago\Models\PaymentAttempt;
use Noop\Eupago\Models\PaymentWebhookEvent;
use Noop\Eupago\Tests\Fixtures\Order;

use function Pest\Laravel\call;
use function Pest\Laravel\travelTo;

beforeEach(function () {
    handler();
    Http::preventStrayRequests();
    travelTo(now()->parse('2026-12-03 10:00:00', 'UTC'));
});

function adopt(Order $order, string $identifier = '1234', string $reference = '123456789', int $amountCents = 1250, ?string $expiresOn = '2026-12-10'): PaymentAttempt
{
    return Eupago::adoptMultibanco($order, $identifier, '12345', $reference, $amountCents, $expiresOn === null ? null : CarbonImmutable::parse($expiresOn));
}

it('returns the same attempt when the same reference is adopted again, also after it was paid', function () {
    $order = Order::create();

    $first = adopt($order);
    $again = adopt($order);
    PaymentAttempt::query()->update(['status' => AttemptStatus::Paid]);
    $paid = adopt($order);

    expect($again->id)->toBe($first->id)
        ->and($paid->id)->toBe($first->id)
        ->and($paid->status)->toBe(AttemptStatus::Paid)
        ->and(PaymentAttempt::count())->toBe(1);
});

it('refuses an identifier already used for other data and leaves the attempt untouched', function (Closure $adoptOther) {
    $order = Order::create();
    $original = adopt($order)->refresh()->getAttributes();

    expectRejected(fn () => $adoptOther($order));

    expect(PaymentAttempt::sole()->getAttributes())->toBe($original);
})->with([
    'other reference' => [fn (Order $order) => adopt($order, reference: '987654321')],
    'other amount' => [fn (Order $order) => adopt($order, amountCents: 1300)],
    'other payable' => [fn () => adopt(Order::create())],
]);

it('refuses a reference still open under another identifier, but not one that expired', function () {
    $order = Order::create();
    $other = PaymentAttempt::factory()->for($order, 'payable')->create(['entity' => '12345', 'reference' => '123456789']);

    expectRejected(fn () => adopt($order));
    expect(PaymentAttempt::count())->toBe(1);

    $other->update(['status' => AttemptStatus::Expired]);
    expect(adopt($order)->status)->toBe(AttemptStatus::Pending);
});

it('refuses invalid data without storing anything or calling EuPago', function (string $identifier, string $entity, string $reference, int $amountCents) {
    Http::fake();

    expectRejected(fn () => Eupago::adoptMultibanco(Order::create(), $identifier, $entity, $reference, $amountCents, CarbonImmutable::parse('2026-12-10')));

    expect(PaymentAttempt::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'empty identifier' => [' ', '12345', '123456789', 1250],
    'long identifier' => [str_repeat('1', 256), '12345', '123456789', 1250],
    'short entity' => ['1234', '1234', '123456789', 1250],
    'letters in the reference' => ['1234', '12345', '12345678A', 1250],
    'long reference' => ['1234', '12345', '1234567890', 1250],
    'zero amount' => ['1234', '12345', '123456789', 0],
]);

it('accepts a past day, keeping the reference until the end of that day in Lisbon', function () {
    $attempt = adopt(Order::create(), expiresOn: '2026-07-30');

    expect($attempt->status)->toBe(AttemptStatus::Pending)
        ->and(DB::table('payment_attempts')->value('expires_at'))->toBe('2026-07-30 22:59:59');
});

it('adopts a reference without a deadline, also over one adopted with a deadline before', function () {
    config(['eupago.multibanco_days' => null]);
    Http::fake();
    $order = Order::create();
    $adopted = adopt($order, expiresOn: null);

    expect($adopted->refresh()->expires_at)->toBeNull()
        ->and(Eupago::multibanco($order, 1250)->id)->toBe($adopted->id)
        ->and(adopt($order, expiresOn: '2099-12-31')->id)->toBe($adopted->id);
    Http::assertNothingSent();
});

it('returns the adopted reference when a Multibanco payment of the same amount is requested', function () {
    Http::fake();
    $order = Order::create();
    $adopted = adopt($order);

    expect(Eupago::multibanco($order, 1250)->id)->toBe($adopted->id);
    Http::assertNothingSent();
});

it('adopts inside an application transaction, also when the identifier already exists', function () {
    config(['eupago.allow_transactions_in_tests' => false]);
    $order = Order::create();

    $ids = DB::transaction(fn () => [adopt($order)->id, adopt($order)->id, PaymentAttempt::count()]);

    expect($ids[0])->toBe($ids[1])
        ->and($ids[2])->toBe(1)
        ->and(PaymentAttempt::count())->toBe(1);
});

it('processes the orphaned payment events of an identifier when its reference is adopted', function () {
    $paid = fn (string $identifier) => json_encode(['transaction' => [
        'identifier' => $identifier,
        'status' => 'Paid',
        'amount' => ['value' => '12.50', 'currency' => 'EUR'],
        'reference' => '123456789',
        'entity' => '12345',
        'trid' => '7654321',
        'date' => '2026-12-03 09:00:00',
    ]], JSON_THROW_ON_ERROR);
    $deliver = fn (string $body) => call('POST', '/eupago/webhook', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, 'fake-webhook-secret', true)),
    ], content: $body)->assertOk();
    $deliver($paid('1234'));
    $deliver($paid('5678'));
    expect(PaymentWebhookEvent::query()->where('status', EventStatus::Orphaned)->count())->toBe(2);

    $attempt = adopt(Order::create());

    expect($attempt->refresh()->status)->toBe(AttemptStatus::Paid)
        ->and(handler()->received)->toHaveCount(1)
        ->and(handler()->received[0][0])->toBe($attempt->id)
        ->and(PaymentWebhookEvent::query()->where('identifier', '1234')->sole()->status)->toBe(EventStatus::Processed)
        ->and(PaymentWebhookEvent::query()->where('identifier', '5678')->sole()->status)->toBe(EventStatus::Orphaned);
});

it('leaves a dismissed event of an adopted identifier alone', function () {
    $event = PaymentWebhookEvent::factory()->status(EventStatus::Orphaned)->create(['identifier' => '1234', 'payload' => ['transaction' => [
        'identifier' => '1234', 'status' => 'Paid', 'amount' => ['value' => '12.50'], 'reference' => '123456789', 'entity' => '12345',
    ]]]);
    DismissWebhookEvent::run($event, 'Refunded outside the application.');

    adopt(Order::create());

    expect($event->fresh()?->status)->toBe(EventStatus::Dismissed)
        ->and(handler()->received)->toBe([]);
});
