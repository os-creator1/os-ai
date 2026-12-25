<?php

namespace App\Library\Assistant\Tools\Money;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Documents\DocumentManager;
use App\Models\BusinessDocument;

/** Void a proposal or invoice. The document service keeps its own rules (paid money must be refunded first). */
final class VoidDocumentTool extends BaseAction
{
    use RefusesInDemo;
    use SelectsLocations;

    protected const KEY = 'void_document';

    protected const TITLE = 'Void a proposal or invoice';

    protected const MODULE = 'money';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['payments_contracts'];

    protected const FEATURES = ['payments_contracts'];

    public function __construct(private readonly DocumentManager $documents)
    {
    }

    public function description(): string
    {
        return 'Void a proposal or invoice so it can no longer be signed or paid. args: document (title), reason.';
    }

    public function rules(): array
    {
        return ['document' => ['required', 'string', 'max:200'], 'reason' => ['required', 'string', 'max:255']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $matches = $this->documentsQuery($context)->whereNotIn('status', ['void'])->whereRaw('LOWER(title) = ?', [mb_strtolower(trim((string) $args['document']))])->limit(2)->get();

        if ($matches->count() !== 1) {
            throw new AssistantMissingInformation([$matches->isEmpty() ? 'I could not find that document. What is its exact title?' : 'More than one document has that title. Void it from its own page.']);
        }

        $document = $matches->first();

        return new ActionPreview(
            title: 'Void document',
            lines: [$this->line('Document', (string) $document->title), $this->line('Now', ucfirst($document->status->value)), $this->line('Reason', trim((string) $args['reason']))],
            effects: ['It can no longer be signed or paid, and this cannot be undone.'],
            recipients: [],
            cost: null,
            resolved: ['document_uid' => (string) $document->uid, 'reason' => trim((string) $args['reason'])],
            confirmLabel: 'Void',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $document = $this->document($context, (string) $resolved['document_uid']);

        return [$document->status->value, (string) $document->updated_at];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $document = $this->document($context, (string) $resolved['document_uid']);

        try {
            $this->documents->void($document, (string) $resolved['reason']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new AssistantActionRefused('void_refused', (string) collect($e->errors())->flatten()->first());
        } catch (\DomainException|\InvalidArgumentException|\RuntimeException $e) {
            throw new AssistantActionRefused('void_refused', $e->getMessage());
        }

        return new ActionOutcome('The document was voided.', $this->url($context, 'customer.workspaces.businesses.documents.show', [$document->uid]));
    }

    private function documentsQuery(AssistantContext $context)
    {
        return BusinessDocument::query()->where('business_id', $context->business->id)->whereIn('business_location_id', $this->reachableLocations($context)->pluck('id'));
    }

    private function document(AssistantContext $context, string $uid): BusinessDocument
    {
        return $this->documentsQuery($context)->where('uid', $uid)->first()
            ?? throw new AssistantActionRefused('document_gone', 'That document is no longer available, so nothing was changed.');
    }
}
