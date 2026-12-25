<?php

namespace App\Library\Assistant\Tools\Money;

use App\Enums\Documents\DocumentStatus;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Catalog\CatalogMoney;
use App\Library\Documents\DocumentManager;
use App\Models\BusinessDocument;
use Illuminate\Validation\ValidationException;

/** Send an existing draft invoice, proposal or contract, through DocumentManager::send (which delivers after commit). */
final class SendDocumentTool extends BaseAction
{
    use RefusesInDemo;
    use SelectsLocations;

    protected const KEY = 'send_document';

    protected const TITLE = 'Send a quote, invoice or contract';

    protected const MODULE = 'money';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['payments_contracts', 'view_contact'];

    protected const FEATURES = ['payments_contracts'];

    public function __construct(private readonly DocumentManager $documents)
    {
    }

    public function description(): string
    {
        return 'SEND an existing draft invoice, proposal or contract to its recipient. args: document (title), channel (email|sms, default email).';
    }

    public function rules(): array
    {
        return ['document' => ['required', 'string', 'max:200'], 'channel' => ['nullable', 'in:email,sms']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $needle = mb_strtolower(trim((string) $args['document']));
        // Match in the query, so an old draft is never cut off by the list limit.
        $query = fn () => $this->reachable($context)->where('status', DocumentStatus::Draft->value)->orderByDesc('id');
        $matches = $query()->whereRaw('LOWER(title) = ?', [$needle])->limit(8)->get();
        $matches = $matches->isNotEmpty() ? $matches : $query()->whereRaw('LOWER(title) LIKE ?', ['%' . addcslashes($needle, '%_\\') . '%'])->limit(8)->get();
        $drafts = $matches->isNotEmpty() ? $matches : $query()->limit(8)->get();

        if ($matches->count() !== 1) {
            throw new AssistantMissingInformation(['Which draft do you want to send?'], ($matches->isEmpty() ? $drafts : $matches)->pluck('title')->take(8)->values()->all());
        }

        $document = $matches->first();
        $channel = $args['channel'] ?? 'email';
        $recipient = $this->recipient($context, $document);
        $to = $channel === 'sms' ? $recipient['recipient_phone_snapshot'] : $recipient['recipient_email_snapshot'];

        if ((string) $to === '') {
            throw new AssistantActionRefused('no_recipient', 'That document has no ' . ($channel === 'sms' ? 'phone number' : 'email address') . ' for the recipient. Add one on the document.');
        }

        [$total, $currency] = $this->total($document);

        $terms = $document->versions()->orderByDesc('version_number')->first()?->paymentScheduleItems()->count() ?? 0;

        return new ActionPreview(
            title: 'Send document',
            lines: [
                $this->line('Document', (string) $document->title), $this->line('To', trim($recipient['recipient_name_snapshot'] . ' <' . $to . '>')),
                $this->line('By', $channel === 'sms' ? 'Text message' : 'Email'), $this->line('Total', $total === 0 ? '—' : CatalogMoney::toInput($total, $currency) . ' ' . $currency),
                $this->line('Payment', $terms > 0 ? 'As set on the document' : 'The full amount in one payment'),
            ],
            effects: ['The recipient gets a secure link. The sent version can no longer be edited, only revised.'],
            recipients: [(string) ($recipient['recipient_name_snapshot'] ?: $to)],
            cost: null,
            resolved: ['document_uid' => (string) $document->uid, 'channel' => $channel],
            confirmLabel: 'Send',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $document = $this->draft($context, (string) $resolved['document_uid']);

        return [$this->total($document), $this->recipient($context, $document), (string) $document->updated_at, $document->versions()->max('lock_version')];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        try {
            $document = $this->draft($context, (string) $resolved['document_uid']);
            $missing = array_filter($this->recipient($context, $document), fn (string $value, string $field): bool => $value !== '' && trim((string) $document->{$field}) === '', ARRAY_FILTER_USE_BOTH);

            if ($missing !== []) {
                $document = $this->documents->edit($document, $missing);
            }

            $version = $document->versions()->orderByDesc('version_number')->first();

            // No terms were chosen on the document: one payment in full, as the preview said.
            if ($version !== null && (int) $version->total_minor > 0 && ! $version->paymentScheduleItems()->exists()) {
                $this->documents->setSchedule($document, [['kind' => 'full', 'amount_minor' => (int) $version->total_minor, 'currency_code' => (string) $document->currency_code]]);
            }

            $this->documents->send($document, [$resolved['channel']]);
        } catch (ValidationException $e) {
            throw new AssistantActionRefused('document_refused', (string) collect($e->errors())->flatten()->first());
        } catch (\App\Exceptions\Documents\DocumentDraftConflictException|\App\Exceptions\Documents\InvalidDocumentBlocksException $e) {
            throw new AssistantActionRefused('document_refused', $e->getMessage());
        }

        $url = $this->url($context, 'customer.workspaces.businesses.documents.index');

        return new ActionOutcome('The document was sent.', $url === null ? null : rtrim($url, '/') . '/' . $resolved['document_uid']);
    }

    /**
     * Who it goes to: what the document already says, else the contact's own details (as the editor's Send does).
     *
     * @return array{recipient_name_snapshot: string, recipient_email_snapshot: string, recipient_phone_snapshot: string}
     */
    private function recipient(AssistantContext $context, BusinessDocument $document): array
    {
        $contact = $document->contact_id === null ? null
            : \App\Models\Contacts::query()->where('business_id', $context->business->id)->find($document->contact_id);

        $or = fn (?string $stored, ?string $fallback): string => trim((string) $stored) !== '' ? trim((string) $stored) : mb_substr(trim((string) $fallback), 0, 191);

        return [
            'recipient_name_snapshot' => $or($document->recipient_name_snapshot, $contact?->getFullName('')),
            'recipient_email_snapshot' => $or($document->recipient_email_snapshot, $contact === null ? null : app(\App\Library\Contacts\ContactEmailIdentity::class)->status($contact)['email']),
            'recipient_phone_snapshot' => $or($document->recipient_phone_snapshot, $contact === null ? null : (string) $contact->phone),
        ];
    }

    private function reachable(AssistantContext $context): \Illuminate\Database\Eloquent\Builder
    {
        return BusinessDocument::query()->where('business_id', $context->business->id)
            ->whereIn('business_location_id', $this->reachableLocations($context)->pluck('id'));
    }

    private function draft(AssistantContext $context, string $uid): BusinessDocument
    {
        return $this->reachable($context)->where('uid', $uid)->where('status', DocumentStatus::Draft->value)->first()
            ?? throw new AssistantActionRefused('not_draft', 'That document is no longer a draft, so nothing was sent.');
    }

    /** @return array{0: int, 1: string} */
    private function total(BusinessDocument $document): array
    {
        return [(int) $document->versions()->orderByDesc('version_number')->value('total_minor'), (string) $document->currency_code];
    }
}
