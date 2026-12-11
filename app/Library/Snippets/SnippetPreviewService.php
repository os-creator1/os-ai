<?php

namespace App\Library\Snippets;

use App\Library\Contacts\ContactDirectory;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\MessageSnippet;

/**
 * The JSON the web composer and the Settings preview show: the same render the
 * automation executors use, shaped for the page. It decides nothing itself.
 *
 * Contacts are authorized exactly as the rest of the app does it
 * (ContactDirectory::findForBusiness: this Business, a Location the actor can
 * reach); a contact that does not pass renders as ABSENT, so no value of
 * another Business or an unreachable Location ever appears.
 */
class SnippetPreviewService
{
    public function __construct(
        private readonly SnippetRenderer $renderer,
        private readonly ContactDirectory $contacts,
    ) {
    }

    public function authorizedContact(Business $business, ?string $contactUid, int $actorUserId): ?Contacts
    {
        if ($contactUid === null || $contactUid === '') {
            return null;
        }

        return $this->contacts->findForBusiness($business, $contactUid, $actorUserId);
    }

    /** @return array<string, mixed> */
    public function describe(SnippetRender $render, SnippetContext $context): array
    {
        $unresolved = [];

        foreach ($render->missing as $token) {
            $unresolved[] = ['token' => $token, 'label' => SnippetCatalog::has($token) ? SnippetCatalog::label($token) : $token, 'reason' => 'missing'];
        }

        foreach ($render->ambiguous as $token) {
            $unresolved[] = ['token' => $token, 'label' => SnippetCatalog::has($token) ? SnippetCatalog::label($token) : $token, 'reason' => 'ambiguous'];
        }

        foreach ($render->unknown as $token) {
            $unresolved[] = ['token' => $token, 'label' => $token, 'reason' => 'unknown'];
        }

        $selection = $context->booking();

        return [
            'text' => $render->text,
            'segments' => $render->segments,
            'filled' => $render->filled,
            'unresolved' => $unresolved,
            'complete' => $render->isComplete(),
            'booking_status' => $selection->status,
            'booking' => $selection->appointment === null ? null : $this->bookingRow($selection->appointment, $context),
            'bookings' => count($selection->candidates) > 1 || $selection->status === BookingSelection::AMBIGUOUS
                ? array_map(fn ($a): array => $this->bookingRow($a, $context), $selection->candidates)
                : [],
        ];
    }

    /** @return array{uid: string, label: string} */
    private function bookingRow($appointment, SnippetContext $context): array
    {
        $timezone = (string) ($context->business->timezone ?: config('app.timezone', 'UTC'));
        $local = $appointment->start_at->copy()->utc()->setTimezone($timezone);

        return ['uid' => (string) $appointment->uid, 'label' => $local->format('D, M j g:i A') . ' · ' . ($appointment->bookingType?->name ?? 'Booking')];
    }

    /** @return array<string, mixed> */
    public function renderSnippet(MessageSnippet $snippet, string $channel, SnippetContext $context): array
    {
        $content = $snippet->contentFor($channel);

        if ($content === null) {
            return ['complete' => false, 'text' => '', 'segments' => [], 'filled' => [], 'unresolved' => [], 'booking_status' => 'none', 'booking' => null, 'bookings' => []];
        }

        $body = $this->renderer->render($content['body'], $context, $snippet->first_name_fallback);
        $out = $this->describe($body, $context);

        if ($content['subject'] !== null) {
            $subject = $this->renderer->render($content['subject'], $context, $snippet->first_name_fallback);
            $out['subject'] = $this->describe($subject, $context);
            $out['complete'] = $out['complete'] && $subject->isComplete();
        }

        return $out;
    }
}
