<?php

namespace Noop\Eupago\Actions;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Noop\Eupago\Enums\EventStatus;
use Noop\Eupago\Enums\FailureType;
use Noop\Eupago\Exceptions\EupagoException;
use Noop\Eupago\Models\PaymentWebhookEvent;

/**
 * Closes a rejected or orphaned webhook event without processing it, with a note saying why
 * (e.g. money of another amount refunded outside the application). Dismissed is final: the event
 * is never processed or reprocessed again. Its attempt, error_message and processed_at are kept.
 *
 * Calls no API, so it may run inside the caller's transaction. It locks only the event: do not
 * hold a lock on its attempt or payable first (ProcessWebhookEvent locks the event, then the attempt).
 */
class DismissWebhookEvent
{
    public const STATUSES = [EventStatus::Rejected, EventStatus::Orphaned];

    public const NOTE_MAX_LENGTH = 1000;

    /**
     * True when the event was dismissed now; false when it was already dismissed (nothing changes,
     * the first note and author are kept). The given model is refreshed.
     *
     * @param  Model|null  $author  who dismissed it, stored as its morph class and key; null for none
     *
     * @throws InvalidArgumentException when the trimmed note is empty or longer than NOTE_MAX_LENGTH, or the author is not saved
     * @throws EupagoException (Rejected) when the event no longer exists or is not in STATUSES
     */
    public static function run(PaymentWebhookEvent $event, string $note, ?Model $author = null): bool
    {
        $note = trim($note);

        if ($note === '' || mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            throw new InvalidArgumentException('The note to dismiss a webhook event must have between 1 and '.self::NOTE_MAX_LENGTH.' characters.');
        }

        if ($author !== null && $author->getKey() === null) {
            throw new InvalidArgumentException('The author of a dismissal must be a saved model.');
        }

        $dismissed = $event->getConnection()->transaction(function () use ($event, $note, $author): bool {
            $locked = $event->newQuery()->whereKey($event->getKey())->lockForUpdate()->first();

            if ($locked?->status === EventStatus::Dismissed) {
                return false;
            }

            if ($locked === null || ! in_array($locked->status, self::STATUSES, true)) {
                throw new EupagoException('Only a rejected or orphaned webhook event can be dismissed.', FailureType::Rejected);
            }

            $locked->update([
                'status' => EventStatus::Dismissed,
                'dismissed_at' => now(),
                'dismissal_note' => $note,
                'dismissed_by_type' => $author?->getMorphClass(),
                'dismissed_by_id' => $author === null ? null : (string) $author->getKey(),
            ]);

            return true;
        });

        $event->refresh();

        return $dismissed;
    }
}
