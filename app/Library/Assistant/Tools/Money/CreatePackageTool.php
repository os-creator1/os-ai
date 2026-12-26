<?php

namespace App\Library\Assistant\Tools\Money;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Catalog\CatalogItemManager;
use App\Library\Catalog\CatalogMoney;
use App\Library\Catalog\Exceptions\CatalogRuleException;
use App\Models\CatalogItem;

final class CreatePackageTool extends BaseAction
{
    protected const KEY = 'create_package';

    protected const TITLE = 'Create a package or product';

    protected const MODULE = 'money';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['packages_products'];

    protected const FEATURES = ['packages_products'];

    public function __construct(private readonly CatalogItemManager $catalog)
    {
    }

    public function description(): string
    {
        return 'Add a package or product to the catalogue. args: name, price (plain number; omit for quote-only), description (optional), type (package|product, default package).';
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:90000000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['nullable', 'in:package,product'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $currency = (string) $context->business->currency_code;
        $minor = null;

        if (isset($args['price'])) {
            if ($currency === '') {
                throw new AssistantMissingInformation(['Set your business currency in business details first.']);
            }

            try {
                $minor = CatalogMoney::toMinor((string) $args['price'], $currency);
            } catch (CatalogRuleException $e) {
                throw new AssistantActionRefused('bad_price', $e->getMessage());
            }
        }

        $type = (string) ($args['type'] ?? 'package');
        $name = trim((string) $args['name']);

        return new ActionPreview(
            title: 'Create ' . $type,
            lines: [
                $this->line('Name', $name),
                $this->line('Price', $minor === null ? 'Quote on request' : CatalogMoney::toInput($minor, $currency) . ' ' . $currency),
                $this->line('Description', (string) ($args['description'] ?? '(none)')),
            ],
            effects: ['It is added to your catalogue. Nobody is charged and nothing is sent.'],
            recipients: [],
            cost: null,
            resolved: ['type' => $type, 'name' => $name, 'description' => $args['description'] ?? null, 'price_minor' => $minor, 'currency_code' => $minor === null ? null : $currency],
            confirmLabel: 'Create it',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['same_name' => CatalogItem::query()->where('business_id', $context->business->id)->where('name', $resolved['name'])->count()];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        try {
            $item = $this->catalog->create($context->business, $resolved, (int) $context->user->id);
        } catch (CatalogRuleException $e) {
            throw new AssistantActionRefused('catalog_refused', $e->getMessage());
        }

        return new ActionOutcome('"' . $item->name . '" was added to your catalogue.', $this->url($context, 'customer.workspaces.businesses.catalog.index'));
    }
}
