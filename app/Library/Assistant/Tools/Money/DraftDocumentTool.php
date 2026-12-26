<?php

namespace App\Library\Assistant\Tools\Money;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsLocations;
use App\Library\Catalog\CatalogMoney;
use App\Library\Catalog\Exceptions\CatalogRuleException;
use App\Library\Documents\DocumentManager;
use App\Library\Documents\Templates\DocumentTemplateService;
use App\Models\DocumentTemplate;

/**
 * A draft invoice, or a draft proposal/contract, for one contact. It is only ever a draft: sending it, taking a payment
 * and signature are separate steps the customer takes on the document itself.
 */
final class DraftDocumentTool extends BaseAction
{
    use SelectsLocations;

    protected const KEY = 'draft_document';

    protected const TITLE = 'Draft a quote, invoice or contract';

    protected const MODULE = 'money';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['payments_contracts', 'view_contact'];

    protected const FEATURES = ['payments_contracts'];

    public function __construct(private readonly DocumentManager $documents, private readonly DocumentTemplateService $templates)
    {
    }

    public function description(): string
    {
        return 'Prepare a DRAFT invoice, or a draft proposal (also used for quotes and contracts). args: kind (invoice|proposal), contact, title, items (list of {name, quantity, price}), template (existing template name, proposals only), location (only if asked).';
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:invoice,proposal'],
            'contact' => ['required', 'string', 'max:120'],
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'items' => ['nullable', 'array', 'max:30'],
            'items.*.name' => ['required', 'string', 'max:150'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'items.*.price' => ['required', 'numeric', 'min:0', 'max:90000000'],
            'template' => ['nullable', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $found = $this->oneContact($context, (string) $args['contact']);
        $contact = $this->contactOrRefuse($context, (string) $found['uid']);
        $currency = (string) $context->business->currency_code;

        if ($currency === '') {
            throw new AssistantMissingInformation(['Set your business currency in business details first.']);
        }

        $reachable = $this->reachableLocations($context);
        $location = $reachable->firstWhere('id', $contact->location_id);
        $location = isset($args['location']) || $location === null ? $this->oneLocation($context, $args['location'] ?? null) : $location;
        $items = [];
        $total = 0;
        $lines = [];

        foreach ((array) ($args['items'] ?? []) as $item) {
            try {
                $price = (int) CatalogMoney::toMinor((string) $item['price'], $currency);
            } catch (CatalogRuleException $e) {
                throw new AssistantActionRefused('bad_price', $e->getMessage());
            }

            $quantity = (int) ($item['quantity'] ?? 1);
            $items[] = ['name' => trim((string) $item['name']), 'quantity' => $quantity, 'price_minor' => $price];
            $total += $price * $quantity;
            $lines[] = $this->line(trim((string) $item['name']), $quantity . ' × ' . CatalogMoney::toInput($price, $currency) . ' ' . $currency);
        }

        $template = null;

        if (isset($args['template']) && trim((string) $args['template']) !== '') {
            if ($args['kind'] !== 'proposal') {
                throw new AssistantActionRefused('template_kind', 'Templates can only be used on proposals and contracts.');
            }

            $owned = DocumentTemplate::query()->where('business_id', $context->business->id)->orderByDesc('id')->limit(100)->get();
            $template = DocumentTemplate::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($args['template']))])->orderByDesc('id')->first()
                ?? throw new AssistantMissingInformation(["I couldn't find a template called \"{$args['template']}\". Which one?"], $owned->pluck('name')->take(8)->all());
        }

        $word = $args['kind'] === 'invoice' ? 'invoice' : 'proposal';

        return new ActionPreview(
            title: 'Draft ' . $word,
            lines: array_merge(
                [$this->line('For', $this->label($found)), $this->line('Title', (string) $args['title']), $this->line('Location', (string) $location->name)],
                $template ? [$this->line('Template', (string) $template->name)] : [],
                $lines,
                $items === [] ? [] : [$this->line('Total', CatalogMoney::toInput($total, $currency) . ' ' . $currency)],
            ),
            effects: ['Creates a draft only. Nothing is sent, signed or charged.'],
            recipients: [],
            cost: null,
            resolved: [
                'kind' => $args['kind'], 'contact_uid' => (string) $contact->uid, 'location_uid' => (string) $location->uid,
                'title' => trim((string) $args['title']), 'items' => $items, 'template_id' => $template?->id, 'currency' => $currency,
            ],
            confirmLabel: 'Create draft',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $this->locationByUid($context, (string) $resolved['location_uid']);
        $this->contactOrRefuse($context, (string) $resolved['contact_uid']);

        return ['currency' => (string) $context->business->currency_code];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $location = $this->locationByUid($context, (string) $resolved['location_uid']);
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);

        try {
            $document = \Illuminate\Support\Facades\DB::transaction(function () use ($context, $location, $contact, $resolved) {
                $document = $this->documents->create($context->business, $location, $contact, null, $resolved['kind'], $resolved['title'], $context->user);

                if ($resolved['template_id'] !== null) {
                    $template = DocumentTemplate::query()->findOrFail($resolved['template_id']);
                    $this->templates->instantiate($template, $document, $context->user);
                }

                foreach ($resolved['items'] as $item) {
                    $this->documents->addCustomLine($document, $item['name'], null, $item['quantity'], $item['price_minor']);
                }

                return $document;
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\DomainException|\InvalidArgumentException|\RuntimeException $e) {
            throw new AssistantActionRefused('document_refused', 'That draft could not be created.');
        }

        return new ActionOutcome(
            'The draft is ready for you to review and send.',
            $this->url($context, 'customer.workspaces.businesses.documents.show', [$document->uid]),
        );
    }
}
