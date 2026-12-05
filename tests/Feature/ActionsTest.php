<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Noop\Eupago\Actions\AbandonAttempt;
use Noop\Eupago\Actions\DismissWebhookEvent;
use Noop\Eupago\Actions\ReprocessWebhookEvent;
use Noop\Eupago\Enums\AttemptStatus;
use Noop\Eupago\Enums\EventStatus;
use Noop\Eupago\Jobs\ProcessWebhookEvent;
use Noop\Eupago\Models\PaymentWebhookEvent;
use Noop\Eupago\Tests\Fixtures\User;

use function Pest\Laravel\travel;

beforeEach(fn () => handler());

it('never reprocesses a processed event', function () {
    Queue::fake();
    $event = PaymentWebhookEvent::factory()->status(EventStatus::Processed)->create(['processed_at' => now()]);

    expect(ReprocessWebhookEvent::run($event))->toBeFalse()
        ->and($event->fresh()?->status)->toBe(EventStatus::Processed);
    Queue::assertNothingPushed();
});

it('abandons only an unknown attempt', function (AttemptStatus $status) {
    $attempt = attempt(['status' => $status]);

    expect(AbandonAttempt::run($attempt))->toBeFalse()
        ->and($attempt->fresh()?->status)->toBe($status)
        ->and($attempt->fresh()?->error_message)->toBeNull()
        ->and(handler()->expired)->toBe([]);
})->with([AttemptStatus::Pending, AttemptStatus::Paid]);

it('dismisses a rejected or orphaned event with a note and its author', function (EventStatus $status) {
    $author = User::create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret']);
    $event = PaymentWebhookEvent::factory()->status($status)->create(['error_message' => 'The paid amount does not match the attempt.', 'processed_at' => now()->subHour()]);

    expect(DismissWebhookEvent::run($event, "  Refunded by bank transfer.\n", $author))->toBeTrue()
        ->and($event->status)->toBe(EventStatus::Dismissed)
        ->and($event->dismissed_at)->not->toBeNull()
        ->and($event->dismissal_note)->toBe('Refunded by bank transfer.')
        ->and($event->dismissedBy?->is($author))->toBeTrue()
        ->and($event->error_message)->toBe('The paid amount does not match the attempt.')
        ->and($event->processed_at)->not->toBeNull();
})->with([EventStatus::Rejected, EventStatus::Orphaned]);

it('dismisses an event without an author', function () {
    $event = PaymentWebhookEvent::factory()->status(EventStatus::Orphaned)->create();

    expect(DismissWebhookEvent::run($event, 'Not ours.'))->toBeTrue()
        ->and($event->status)->toBe(EventStatus::Dismissed)
        ->and($event->dismissed_by_type)->toBeNull()
        ->and($event->dismissed_by_id)->toBeNull();
});

it('refuses to dismiss a pending or processed event', function (EventStatus $status) {
    $event = PaymentWebhookEvent::factory()->status($status)->create();

    expectRejected(fn () => DismissWebhookEvent::run($event, 'Not ours.'));

    expect($event->fresh()?->status)->toBe($status)
        ->and($event->fresh()?->dismissed_at)->toBeNull();
})->with([EventStatus::Pending, EventStatus::Processed]);

it('refuses an empty or too long note', function (string $note) {
    $event = PaymentWebhookEvent::factory()->status(EventStatus::Rejected)->create();

    expect(fn () => DismissWebhookEvent::run($event, $note))->toThrow(InvalidArgumentException::class)
        ->and($event->fresh()?->status)->toBe(EventStatus::Rejected);
})->with(['empty' => '', 'blank' => "  \n ", 'too long' => str_repeat('a', DismissWebhookEvent::NOTE_MAX_LENGTH + 1)]);

it('keeps the first dismissal when an event is dismissed again', function () {
    $first = User::create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret']);
    $second = User::create(['name' => 'Rui', 'email' => 'rui@example.test', 'password' => 'secret']);
    $event = PaymentWebhookEvent::factory()->status(EventStatus::Rejected)->create();
    DismissWebhookEvent::run($event, 'Refunded.', $first);
    $dismissedAt = $event->dismissed_at?->toDateTimeString();

    travel(1)->minutes();

    expect(DismissWebhookEvent::run($event, 'Another note.', $second))->toBeFalse()
        ->and($event->dismissal_note)->toBe('Refunded.')
        ->and($event->dismissed_by_id)->toBe((string) $first->id)
        ->and($event->dismissed_at?->toDateTimeString())->toBe($dismissedAt);
});

it('never processes a dismissed event again', function () {
    Queue::fake();
    $event = PaymentWebhookEvent::factory()->status(EventStatus::Orphaned)->create(['updated_at' => now()->subDay()]);
    DismissWebhookEvent::run($event, 'Not ours.');
    attempt(['identifier' => $event->identifier]);
    travel(20)->minutes();

    expect(ReprocessWebhookEvent::run($event))->toBeFalse();
    Artisan::call('eupago:recover');
    Queue::assertNothingPushed();

    (new ProcessWebhookEvent($event))->handle();

    expect($event->fresh()?->status)->toBe(EventStatus::Dismissed)
        ->and(handler()->received)->toBe([]);
});

it('does not orphan an event dismissed while the job was reading it', function () {
    $event = PaymentWebhookEvent::factory()->create();
    // Dismissed by someone else right after the job's unlocked read.
    PaymentWebhookEvent::retrieved(function (PaymentWebhookEvent $read) {
        PaymentWebhookEvent::query()->whereKey($read->id)->update(['status' => EventStatus::Dismissed]);
    });

    (new ProcessWebhookEvent($event))->handle();

    expect(PaymentWebhookEvent::query()->toBase()->where('id', $event->id)->value('status'))->toBe('dismissed');
});
