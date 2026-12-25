<?php

namespace App\Library\Newsletters;

use App\DTO\BusinessEmail\BusinessEmailOutbound;
use App\DTO\BusinessEmail\BusinessEmailSendRequest;
use App\Enums\BusinessEmail\BusinessEmailMessageStatus;
use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Exceptions\BusinessEmail\BusinessEmailProviderException;
use App\Exceptions\BusinessEmail\BusinessEmailSendRefusedException;
use App\Enums\BusinessEmail\BusinessEmailProviderType;
use App\Library\BusinessEmail\BusinessEmailAccountManager;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Library\BusinessEmail\BusinessEmailLocationScope;
use App\Library\BusinessEmail\BusinessEmailProviderRegistry;
use App\Library\BusinessEmail\BusinessEmailSender;
use App\Library\BusinessEmail\BusinessEmailSenderResolver;
use App\Library\Merge\MergeContext;
use App\Models\Business;
use App\Models\BusinessEmailMessage;
use App\Models\BusinessEmailAccount;
use App\Models\Contacts;
use App\Models\Newsletter;
use App\Models\NewsletterRecipient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Confirm → freeze → dispatch → retry. Everything that makes a send safe lives here.
 *
 * FREEZE. confirm() copies the issue into frozen_* and schedules it. From then on the
 * issue is read-only and dispatch renders ONLY the frozen copy, so editing the draft
 * (or a template, or an automation) cannot change a scheduled or in-progress send.
 *
 * NO DUPLICATES. A recipient row is unique per (issue, address) and carries a
 * deterministic operation key. That key is handed to BusinessEmailSender, whose ledger is
 * unique on (business, key): a retry of the same recipient — after a crash, a queue
 * retry or a manual "retry failed" — is answered from the recorded row and never makes
 * a second provider call. Accepted and unconfirmed rows are never re-sent.
 *
 * CONSENT AT SEND TIME. The suppression table is read again for each recipient
 * immediately before its send, so an unsubscribe between scheduling and dispatch wins.
 */
final class NewsletterService
{
    public function __construct(
        private readonly EmailRenderer $renderer,
        private readonly AudienceResolver $audience,
        private readonly BusinessEmailSender $sender,
        private readonly BusinessEmailSenderResolver $senders,
        private readonly BusinessEmailContactResolver $contacts,
        private readonly BusinessEmailAccountManager $accounts,
        private readonly BusinessEmailProviderRegistry $providers,
        private readonly EmailAssets $assets,
        private readonly BusinessEmailLocationScope $locations,
    ) {
    }

    /** What the owner sees before confirming. @return array<string, mixed> */
    public function summary(Newsletter $newsletter, Business $business, ?int $actorId = null): array
    {
        $account = $this->senders->defaultFor($business);
        $audience = $newsletter->contact_group_id === null
            ? ['stats' => ['eligible' => 0, 'contacts' => 0, 'no_email' => 0, 'duplicates' => 0, 'suppressed' => 0]]
            : $this->audience->resolve($business, (int) $newsletter->contact_group_id);

        return [
            'subject' => (string) $newsletter->subject,
            'sender' => $account === null ? null : trim(($account->display_name ? $account->display_name . ' ' : '') . '<' . $account->mailbox_email . '>'),
            'reply_to' => $newsletter->reply_to,
            'eligible_recipients' => $audience['stats']['eligible'],
            'audience' => $audience['stats'],
            'issues' => array_values(array_filter([...$this->problems($newsletter, $business), $this->lengthProblem($newsletter, $business, $actorId)])),
            'warnings' => $this->warnings($newsletter, $account),
            'sender_html' => $account === null ? null : $this->providers->for($account->provider)->capabilities()->htmlSend,
        ];
    }

    /**
     * Things the owner must SEE before confirming because the chosen mailbox will not do what the
     * editor shows. Never blocking, never silent.
     *
     * @return list<string>
     */
    public function warnings(Newsletter $newsletter, ?BusinessEmailAccount $account): array
    {
        if ($account === null) {
            return [];
        }

        $warnings = [];
        $capabilities = $this->providers->for($account->provider)->capabilities();

        if (! $capabilities->htmlSend && (($newsletter->content['mode'] ?? 'simple') === EmailContent::MODE_DESIGNED)) {
            $warnings[] = 'This mailbox sends plain text only. Your designed layout (images, columns, buttons and colours) will arrive as plain text.';
        }

        if ($account->provider === BusinessEmailProviderType::Imap && (string) config('business_email.smtp_gateway.url') !== '' && trim((string) $newsletter->reply_to) !== '') {
            $warnings[] = 'This mailbox sends through a mail gateway that does not pass on your reply-to address, so replies will go to the sender address. The unsubscribe link in the email still works.';
        }

        return $warnings;
    }

    /**
     * The transport refuses a message whose text exceeds the sender's bound, and the mandatory
     * unsubscribe footer counts. Checked on the RENDERED message before anything is frozen or tested.
     */
    public function lengthProblem(Newsletter $newsletter, Business $business, ?int $actorId = null): ?string
    {
        $max = (int) config('business_email.send.max_body_length', 20000);
        $out = $this->renderer->render(
            (array) $newsletter->content,
            (string) $newsletter->subject,
            $newsletter->preview_text,
            $this->previewContext($newsletter, $business, $actorId),
            EmailSuppression::url((int) $business->id, 'preview@example.com', (int) $newsletter->id),
            (string) $business->name,
        );

        return mb_strlen(trim($out['text'])) > $max
            ? sprintf('This email is too long to send: it is %s characters of text once the unsubscribe footer is added, and the limit is %s. Shorten it.', number_format(mb_strlen(trim($out['text']))), number_format($max))
            : null;
    }

    /** @return list<string> reasons this issue cannot be confirmed yet */
    public function problems(Newsletter $newsletter, Business $business): array
    {
        $problems = [];

        if (trim((string) $newsletter->subject) === '') {
            $problems[] = 'Add a subject.';
        }

        if (EmailContent::isEmpty((array) $newsletter->content)) {
            $problems[] = 'Write the email before sending.';
        }

        if ($newsletter->contact_group_id === null || $this->audience->ownedList($business, (int) $newsletter->contact_group_id) === null) {
            $problems[] = 'Choose a contact list.';
        }

        $account = $this->senders->defaultFor($business);

        if ($account === null || ($newsletter->business_email_account_id !== null && (int) $newsletter->business_email_account_id !== (int) $account->id)) {
            $problems[] = 'Connect or choose a sending email account.';
        }

        if ($newsletter->reply_to !== null && $newsletter->reply_to !== '' && BusinessEmailContactResolver::normalize($newsletter->reply_to) === null) {
            $problems[] = 'The reply-to address is not valid.';
        }

        return $problems;
    }

    /**
     * Freeze and schedule. `$sendAt` null = send now. Returns the updated issue.
     *
     * @throws InvalidArgumentException when the issue is not a complete draft
     */
    public function confirm(Newsletter $newsletter, Business $business, ?Carbon $sendAt, ?int $actorId = null): Newsletter
    {
        return DB::transaction(function () use ($newsletter, $business, $sendAt, $actorId): Newsletter {
            $locked = Newsletter::query()->where('business_id', $business->id)->whereKey($newsletter->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Newsletter::STATUS_DRAFT) {
                throw new InvalidArgumentException('Only a draft can be scheduled or sent.');
            }

            $problems = $this->problems($locked, $business);

            if ($problems !== []) {
                throw new InvalidArgumentException($problems[0]);
            }

            if (($tooLong = $this->lengthProblem($locked, $business, $actorId)) !== null) {
                throw new InvalidArgumentException($tooLong);
            }

            if ($sendAt !== null && $sendAt->lte(now()->addMinute()->subSeconds(5))) {
                throw new InvalidArgumentException('Choose a send time in the future, or send now.');
            }

            $account = $this->senders->defaultFor($business);

            $locked->forceFill([
                'status' => Newsletter::STATUS_SCHEDULED,
                // Frozen content is re-checked against THIS Business's image library, whatever path put it in `content`.
                'frozen_content' => $this->assets->enforceOwnership($business, EmailContent::normalize((array) $locked->content)),
                'frozen_subject' => (string) $locked->subject,
                'frozen_preview_text' => $locked->preview_text,
                'frozen_account_id' => $account?->id,
                'frozen_sender_email' => $account === null ? null : strtolower(trim((string) $account->mailbox_email)),
                'frozen_sender_provider' => $account === null ? null : ($account->provider instanceof \BackedEnum ? $account->provider->value : (string) $account->provider),
                'frozen_reply_to' => $locked->reply_to,
                'confirmed_at' => now(),
                'scheduled_at' => $sendAt?->copy()->utc() ?? now(),
                'timezone' => $locked->timezone ?: (string) ($business->timezone ?: config('app.timezone', 'UTC')),
            ])->save();

            return $locked;
        });
    }

    /**
     * Issues that need a worker: confirmed issues whose time has come, plus issues stuck mid-send
     * (a job that was killed by its timeout never queues its continuation) — recognised by no
     * progress for a few minutes while recipients are still waiting.
     *
     * @return list<int>
     */
    public function dueIds(): array
    {
        $due = Newsletter::query()
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit(50)
            ->pluck('id')
            ->all();

        $stalled = Newsletter::query()
            ->where('status', Newsletter::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes(3))
            ->where(function ($q): void {
                $q->whereNull('audience_materialized_at')
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('newsletter_recipients as nr')
                        ->whereColumn('nr.newsletter_id', 'newsletters.id')->where('nr.status', NewsletterRecipient::PENDING));
            })
            ->limit(50)
            ->pluck('id')
            ->all();

        return array_values(array_unique(array_merge($due, $stalled)));
    }

    /**
     * Claim a due issue exactly once, materialize its recipients from the audience AS IT IS
     * NOW (so suppression is current) and send. Safe to call again for the same issue.
     */
    public function dispatch(int $newsletterId): ?Newsletter
    {
        $claimed = Newsletter::query()
            ->whereKey($newsletterId)
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->update(['status' => Newsletter::STATUS_SENDING, 'dispatch_started_at' => now(), 'updated_at' => now()]);

        $newsletter = Newsletter::query()->find($newsletterId);

        if ($newsletter === null) {
            return null;
        }

        // A second worker (or a re-run after a crash) finds the issue already sending: it
        // only continues recipients that are still open.
        if ($claimed !== 1 && $newsletter->status !== Newsletter::STATUS_SENDING) {
            return $newsletter;
        }

        if ($newsletter->frozen_content === null) {
            // Never send an issue that was not confirmed (frozen).
            return $newsletter;
        }

        $business = Business::query()->find($newsletter->business_id);

        if ($business === null) {
            return $newsletter;
        }

        // The audience is built ONCE. insertOrIgnore makes a crash between the inserts and the marker safe to redo.
        if ($newsletter->audience_materialized_at === null) {
            $this->materialize($newsletter, $business);
            Newsletter::query()->whereKey($newsletter->id)->update(['audience_materialized_at' => now()]);
        }

        // Heartbeat: a worker that dies leaves this stale, which is how dueIds() finds the issue again.
        Newsletter::query()->whereKey($newsletter->id)->update(['updated_at' => now()]);

        $this->sendOpenRecipients($newsletter, $business, [NewsletterRecipient::PENDING], self::BATCH);

        return $this->refreshStatus($newsletter);
    }

    /** Recipients handled per queue job, so one job stays well inside the worker timeout. */
    public const BATCH = 100;

    /** True while recipients are still waiting for their first attempt. */
    public function hasPending(Newsletter $newsletter): bool
    {
        return NewsletterRecipient::query()->where('newsletter_id', $newsletter->id)->where('status', NewsletterRecipient::PENDING)->exists();
    }

    /**
     * Re-queue recipients that failed. They go back to pending and are sent by the same time-budgeted
     * queue job as the first pass; the ledger's operation key still guarantees nobody who already
     * received the issue (accepted) or may have (unconfirmed) is sent to again.
     */
    public function retry(Newsletter $newsletter, Business $business): Newsletter
    {
        if (! in_array($newsletter->status, [Newsletter::STATUS_SENDING, Newsletter::STATUS_SENT, Newsletter::STATUS_FAILED], true)) {
            return $newsletter;
        }

        NewsletterRecipient::query()->where('newsletter_id', $newsletter->id)->where('status', NewsletterRecipient::FAILED)
            ->update(['status' => NewsletterRecipient::PENDING, 'updated_at' => now()]);

        $newsletter->forceFill(['status' => Newsletter::STATUS_SENDING])->save();

        return $newsletter->fresh();
    }

    private function materialize(Newsletter $newsletter, Business $business): void
    {
        $resolved = $this->audience->resolve($business, (int) $newsletter->contact_group_id, true);

        foreach ($resolved['recipients'] as $r) {
            // insertOrIgnore on UNIQUE(newsletter_id,email): a re-run adds nothing twice.
            NewsletterRecipient::query()->insertOrIgnore([
                'newsletter_id' => $newsletter->id,
                'business_id' => $business->id,
                'contact_id' => $r['contact_id'],
                'email' => $r['email'],
                'status' => ($r['suppressed'] ?? false) ? NewsletterRecipient::SKIPPED_SUPPRESSED : NewsletterRecipient::PENDING,
                'outcome_detail' => ($r['suppressed'] ?? false) ? 'unsubscribed' : null,
                'operation_key' => 'newsletter:' . $newsletter->id . ':' . sha1($r['email']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** @param list<string> $statuses */
    private function sendOpenRecipients(Newsletter $newsletter, Business $business, array $statuses, int $limit): void
    {
        $rows = NewsletterRecipient::query()
            ->where('newsletter_id', $newsletter->id)
            ->whereIn('status', $statuses)
            ->orderBy('id')
            ->limit(min($limit, 100000))
            ->get();

        // A batch also stops on a time budget (one provider call can take ~20s, Microsoft needs two), so
        // the job always has room left to queue its continuation. At least one recipient is always handled.
        $budget = (float) config('business_email.send.newsletter_batch_seconds', 60);
        $started = microtime(true);

        foreach ($rows as $i => $recipient) {
            if ($i > 0 && (microtime(true) - $started) >= $budget) {
                break;
            }

            $this->sendRecipient($newsletter, $business, $recipient);
        }
    }

    private function sendRecipient(Newsletter $newsletter, Business $business, NewsletterRecipient $recipient): void
    {
        $recipient->refresh();

        if (! in_array($recipient->status, [NewsletterRecipient::PENDING, NewsletterRecipient::FAILED], true)) {
            return;
        }

        // Consent, re-read right now.
        if (EmailSuppression::isSuppressed((int) $business->id, (string) $recipient->email)) {
            $recipient->forceFill(['status' => NewsletterRecipient::SKIPPED_SUPPRESSED, 'outcome_detail' => 'unsubscribed'])->save();

            return;
        }

        $contact = Contacts::query()->where('business_id', $business->id)->find($recipient->contact_id);

        if ($contact === null || $this->contacts->singleAddressFor($contact) !== $recipient->email) {
            $recipient->forceFill(['status' => NewsletterRecipient::SKIPPED_INVALID, 'outcome_detail' => 'contact_changed'])->save();

            return;
        }

        $account = $this->senders->defaultFor($business);

        $providerNow = $account === null ? null : ($account->provider instanceof \BackedEnum ? $account->provider->value : (string) $account->provider);

        if ($account === null || (int) $account->id !== (int) $newsletter->frozen_account_id) {
            $recipient->forceFill(['status' => NewsletterRecipient::FAILED, 'outcome_detail' => 'sender_unavailable'])->save();

            return;
        }

        // The account ROW can be reconnected to a different mailbox. Send only from the mailbox the owner reviewed;
        // a changed identity fails closed (and is visible in the results) rather than sending from another address.
        if (strtolower(trim((string) $account->mailbox_email)) !== (string) $newsletter->frozen_sender_email || $providerNow !== $newsletter->frozen_sender_provider) {
            $recipient->forceFill(['status' => NewsletterRecipient::FAILED, 'outcome_detail' => 'sender_changed'])->save();

            return;
        }

        // RETRY: if this operation already has a ledger row, the message is whatever was recorded then. Rebuilding
        // it from contact/Business data that may have changed since would differ from the row and the sender would
        // refuse it as an idempotency conflict, so a recipient who never received it could never be retried.
        // (Consent was re-read above and still wins: a recipient who unsubscribed in between is skipped.)
        $recorded = BusinessEmailMessage::query()
            ->where('business_id', $business->id)
            ->where('operation_key', (string) $recipient->operation_key)
            ->first();

        if ($recorded !== null) {
            $rendered = ['subject' => (string) $recorded->subject, 'text' => (string) $recorded->body_text, 'html' => $recorded->body_html];
            $unsubscribe = $recorded->list_unsubscribe_url ?: EmailSuppression::url((int) $business->id, (string) $recipient->email, (int) $newsletter->id);
            $replyTo = $recorded->reply_to ?: null;
        } else {
            $unsubscribe = EmailSuppression::url((int) $business->id, (string) $recipient->email, (int) $newsletter->id);
            $rendered = $this->renderer->render(
                (array) $newsletter->frozen_content,
                (string) $newsletter->frozen_subject,
                $newsletter->frozen_preview_text,
                MergeContext::forContact($contact, $business),
                $unsubscribe,
                (string) $business->name,
            );
            $replyTo = $newsletter->frozen_reply_to ?: null;
        }

        if (trim($rendered['subject']) === '' || trim($rendered['text']) === '') {
            $recipient->forceFill(['status' => NewsletterRecipient::SKIPPED_INVALID, 'outcome_detail' => 'rendered_empty'])->save();

            return;
        }

        try {
            $message = $this->sender->send(new BusinessEmailSendRequest(
                business: $business,
                contact: $contact,
                subject: $rendered['subject'],
                bodyText: $rendered['text'],
                operationKey: (string) $recipient->operation_key,
                source: BusinessEmailSource::Newsletter,
                bodyHtml: $rendered['html'],
                replyTo: $replyTo,
                listUnsubscribeUrl: $unsubscribe,
            ));
        } catch (BusinessEmailSendRefusedException $e) {
            $recipient->forceFill(['status' => NewsletterRecipient::FAILED, 'outcome_detail' => 'refused: ' . $e->category->value])->save();

            return;
        } catch (\Throwable $e) {
            $recipient->forceFill(['status' => NewsletterRecipient::UNCONFIRMED, 'outcome_detail' => 'exception: ' . class_basename($e)])->save();

            return;
        }

        $recipient->forceFill([
            'business_email_message_id' => $message->id,
            'status' => match ($message->status) {
                BusinessEmailMessageStatus::Accepted => NewsletterRecipient::ACCEPTED,
                BusinessEmailMessageStatus::Unconfirmed => NewsletterRecipient::UNCONFIRMED,
                BusinessEmailMessageStatus::Failed => NewsletterRecipient::FAILED,
                default => NewsletterRecipient::PENDING,
            },
            'outcome_detail' => $message->failure_category?->value,
        ])->save();
    }

    /** Sent once nothing is open; failed only if nothing at all was accepted. */
    public function refreshStatus(Newsletter $newsletter): Newsletter
    {
        $counts = $this->outcomes($newsletter);
        $open = $counts['pending'] + $counts['failed'];

        if ($newsletter->status === Newsletter::STATUS_SENDING || $newsletter->status === Newsletter::STATUS_FAILED || $newsletter->status === Newsletter::STATUS_SENT) {
            if ($counts['pending'] === 0) {
                $accepted = $counts['accepted'] + $counts['unconfirmed'];
                $status = ($open > 0 && $accepted === 0) ? Newsletter::STATUS_FAILED : Newsletter::STATUS_SENT;
                $newsletter->forceFill(['status' => $status, 'sent_at' => $newsletter->sent_at ?? now()])->save();
            }
        }

        return $newsletter->fresh();
    }

    /**
     * Real outcomes from the ledger. `accepted` means the provider accepted the request;
     * nothing here ever claims delivery, opens or clicks — the transport reports none.
     *
     * @return array<string, int>
     */
    public function outcomes(Newsletter $newsletter): array
    {
        $rows = NewsletterRecipient::query()
            ->where('newsletter_id', $newsletter->id)
            ->selectRaw('status, COUNT(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return [
            'accepted' => (int) ($rows[NewsletterRecipient::ACCEPTED] ?? 0),
            'failed' => (int) ($rows[NewsletterRecipient::FAILED] ?? 0),
            'unconfirmed' => (int) ($rows[NewsletterRecipient::UNCONFIRMED] ?? 0),
            'pending' => (int) ($rows[NewsletterRecipient::PENDING] ?? 0),
            'skipped_suppressed' => (int) ($rows[NewsletterRecipient::SKIPPED_SUPPRESSED] ?? 0),
            'skipped_invalid' => (int) ($rows[NewsletterRecipient::SKIPPED_INVALID] ?? 0),
        ];
    }

    /**
     * A test send goes ONLY to the entered address, through the configured transport, and
     * never changes the issue. It uses the same renderer as the real send. It is not a
     * ledger row (the address is not a Contact), so it is throttled per issue instead.
     *
     * @return array{status: string, detail: ?string}
     */
    public function sendTest(Newsletter $newsletter, Business $business, string $address, ?int $actorId = null): array
    {
        $address = BusinessEmailContactResolver::normalize($address);

        if ($address === null) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }

        $problem = $this->problems($newsletter, $business);
        $problem = array_values(array_filter($problem, static fn ($p) => ! str_contains($p, 'contact list')));

        if ($problem !== []) {
            throw new InvalidArgumentException($problem[0]);
        }

        // The same transport bound as a real send, so a test cannot "succeed" on a message the send would refuse.
        if (($tooLong = $this->lengthProblem($newsletter, $business, $actorId)) !== null) {
            throw new InvalidArgumentException($tooLong);
        }

        // The real send goes through BusinessEmailSender, which checks this; the test send does not go through it.
        if (\App\Library\PlatformOwner\ServiceSwitches::blocked((int) $business->workspace_id, \App\Library\PlatformOwner\ServiceSwitches::EMAIL)) {
            throw new InvalidArgumentException('Email sending is switched off for this account.');
        }

        $account = $this->senders->defaultFor($business);
        $key = 'newsletter-test:' . $newsletter->id;

        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, 10)) {
            throw new InvalidArgumentException('Too many test sends. Try again in a few minutes.');
        }

        \Illuminate\Support\Facades\RateLimiter::hit($key, 600);

        $rendered = $this->renderer->render(
            (array) $newsletter->content,
            (string) $newsletter->subject,
            $newsletter->preview_text,
            $this->previewContext($newsletter, $business, $actorId),
            EmailSuppression::url((int) $business->id, $address, (int) $newsletter->id),
            (string) $business->name,
        );

        try {
            $provider = $this->providers->for($account->provider);
            $provider->send($this->accounts->accessTokenFor($account), new BusinessEmailOutbound(
                fromEmail: (string) $account->mailbox_email,
                fromName: $account->display_name,
                toEmail: $address,
                subject: '[Test] ' . $rendered['subject'],
                bodyText: $rendered['text'],
                bodyHtml: $provider->capabilities()->htmlSend ? $rendered['html'] : null,
                replyTo: $newsletter->reply_to ?: null,
                listUnsubscribeUrl: EmailSuppression::url((int) $business->id, $address, (int) $newsletter->id),
            ));
        } catch (BusinessEmailProviderException $e) {
            return ['status' => 'failed', 'detail' => $e->category->value];
        }

        return ['status' => 'accepted', 'detail' => null];
    }

    /**
     * Preview/test context: the first Contact of the chosen list THIS ACTOR may see (the same Location ACL the
     * email surface applies), else a neutral, contact-free context so merge fields show their fallbacks. With
     * no actor (system paths) it is always neutral: preview never exposes a contact the viewer cannot access.
     */
    public function previewContext(Newsletter $newsletter, Business $business, ?int $actorId = null): ?MergeContext
    {
        $neutral = new MergeContext($business, null);

        if ($actorId === null || $newsletter->contact_group_id === null) {
            return $neutral;
        }

        $candidates = Contacts::query()
            ->where('business_id', $business->id)
            ->where('group_id', $newsletter->contact_group_id)
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($candidates as $contact) {
            if ($this->locations->contactAccessible($actorId, $contact)) {
                return MergeContext::forContact($contact, $business) ?? $neutral;
            }
        }

        return $neutral;
    }
}
