<?php

namespace App\Library\Crm;

use App\Enums\Documents\DocumentStatus;
use App\Library\Catalog\CatalogItemPricingResolver;
use App\Library\Catalog\Exceptions\CatalogRuleException;
use App\Library\Documents\DocumentManager;
use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\BusinessLocation;
use App\Models\CatalogItem;
use App\Models\CrmOpportunity;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Opportunity detail "Send quote": prefills a NEW draft proposal from the deal.
 *
 * EXACTLY ONE priced line, so the deal's worth is never counted twice:
 *   - the deal's package at its canonical fixed price (the deal's own value is
 *     then NOT added: the package price is the catalog's, not a guess);
 *   - a quote-only package priced at the deal's value (the catalog requires an
 *     explicit price for those, and the deal's value is the only one we hold);
 *   - with no usable package, one custom line carrying the deal's value.
 * With neither, the draft stays empty. A line the Documents domain refuses
 * (archived item, not offered at this Location, currency mismatch) is skipped,
 * never forced: the person still gets an editable draft.
 *
 * Every line goes through DocumentManager, which freezes the catalog snapshot
 * and recomputes the version total. Nothing is sent.
 *
 * The event date is offered in the editor as a date CANDIDATE (see
 * DocumentContactDates), not written into the document.
 */
final class CrmOpportunityQuotePrefill
{
    public const BLOCK_ID = 'opportunity-products';

    public function __construct(
        private readonly DocumentManager $documents,
        private readonly CatalogItemPricingResolver $pricing,
    ) {
    }

    /**
     * The newest draft proposal already started for this deal, so a second
     * click reopens the person's own edits instead of creating a duplicate.
     */
    public function existingDraft(Business $business, BusinessLocation $location, CrmOpportunity $opportunity): ?BusinessDocument
    {
        return BusinessDocument::query()
            ->where('business_id', $business->id)
            ->where('business_location_id', $location->id)
            ->where('contact_id', $opportunity->contact_id)
            ->where('crm_opportunity_id', $opportunity->id)
            ->where('kind', 'proposal')
            ->where('status', DocumentStatus::Draft->value)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Adds the one line to a freshly created editor draft. Returns whether a
     * line was added (the caller then shows it with a product block).
     */
    public function apply(BusinessDocument $document, CrmOpportunity $opportunity, User $actor): bool
    {
        $business = Business::query()->findOrFail($document->business_id);
        $location = BusinessLocation::query()->where('business_id', $business->id)->findOrFail($document->business_location_id);

        $value = $opportunity->value_minor !== null && (int) $opportunity->value_minor > 0
            && ($opportunity->currency_code === null || $opportunity->currency_code === $document->currency_code)
            ? (int) $opportunity->value_minor
            : null;

        $item = $opportunity->catalog_item_id === null ? null : CatalogItem::query()
            ->where('business_id', $business->id)
            ->where('lifecycle_state', 'active')
            ->find($opportunity->catalog_item_id);

        if ($item !== null) {
            try {
                $quoteOnly = $this->pricing->resolve($business, $item, $location)->isQuoteOnly;

                if (! $quoteOnly) {
                    $this->documents->addCatalogLine($document, $item, 1, $actor);

                    return true;
                }

                if ($value !== null) {
                    $this->documents->addCatalogLine($document, $item, 1, $actor, $value);

                    return true;
                }
            } catch (CatalogRuleException|ValidationException) {
                // Not usable for this document: fall through to the value line.
            }
        }

        if ($value === null) {
            return false;
        }

        try {
            $name = trim((string) $opportunity->title);
            $this->documents->addCustomLine($document, mb_substr($name !== '' ? $name : 'Quote', 0, 200), null, 1, $value);
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    /** @return array<int, array<string, mixed>> */
    public static function blocks(): array
    {
        return [['id' => self::BLOCK_ID, 'type' => 'product_list', 'data' => ['show_description' => true, 'show_quantity' => true]]];
    }
}
