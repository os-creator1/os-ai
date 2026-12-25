<?php

namespace App\Http\Controllers\Customer\GuidedSetup;

use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessDocuments;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Documents\DocumentManager;
use App\Library\Entitlement\EntitlementManager;
use App\Library\GuidedSetup\Finance\PaymentPreferences;
use App\Library\Workspace\LocationAccessGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** "Use my saved payment terms" on a draft document, behind the same checks as every other document action. */
class DocumentTermsController extends CustomerBaseController
{
    use ResolvesBusinessDocuments;

    public function __construct(
        private readonly EntitlementManager $entitlements,
        private readonly LocationAccessGuard $locations,
    ) {
    }

    public function apply(Request $request, string $workspaceUid, string $businessUid, string $documentUid, PaymentPreferences $preferences, DocumentManager $documents): RedirectResponse
    {
        $document = $this->document($workspaceUid, $businessUid, $documentUid);
        $input = $request->validate(['event_date' => ['nullable', 'date_format:Y-m-d'], 'expected_lock_version' => ['nullable', 'integer', 'min:1']]);
        $version = $document->versions()->where('state', 'draft')->first() ?? abort(404);

        if (! empty($version->content['payment_plan']) && ! $request->boolean('replace')) {
            return back()->with(['status' => 'error', 'message' => 'This draft already has a payment plan. Tick "Replace it" to use your saved terms instead.']);
        }

        try {
            $preferences->applyToDocument($documents, $document, (int) $version->total_minor, $input['event_date'] ?? null, isset($input['expected_lock_version']) ? (int) $input['expected_lock_version'] : null);
        } catch (ValidationException $e) {
            return back()->with(['status' => 'error', 'message' => collect($e->errors())->flatten()->first()]);
        } catch (InvalidArgumentException|\DomainException|\RuntimeException $e) {
            return back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        $plan = $version->refresh()->content['payment_plan'] ?? [];
        $note = isset($plan['deposit_minor'])
            ? ' The deposit is '.number_format($plan['deposit_minor'] / 100, 2).' '.$document->currency_code.'. If you change the lines, apply your terms again.'
            : '';

        return back()->with(['status' => 'success', 'message' => 'Your saved payment terms were added to this draft.'.$note]);
    }
}
