<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\Forms\Exceptions\FormUnavailableException;
use App\Library\Forms\FormOperationToken;
use App\Library\Forms\FormSubmissionService;
use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadFormProvisioner;
use App\Library\SiteLeads\SiteLeadRegistry;
use App\Library\SiteLeads\SiteLeadUnavailableException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * POST /site-leads/{siteKey}: the quote form of a static site built under sites/<key>/ (registered in
 * sites/site-leads.json) files its lead into that site's MotionGrove business, as a submission of the business's
 * "Website quote request" form — so it gets the Contact, Opportunity, timeline entry and notifications every form
 * lead gets (FormSubmissionService).
 *
 * The page posts a plain urlencoded body with fetch() from its own origin, so there is no preflight; the reply carries
 * Access-Control-Allow-Origin for that origin only, and only when it is one the registry lists for the site. A post
 * from any other origin, or with none, is refused before anything is read. A filled honeypot (`website`) is answered
 * like a success and stores nothing. A 422 carries only errors on the page's own fields. Refusals the visitor cannot
 * fix (no business, form switched off, or edited by the owner into something the page cannot answer) answer 503
 * `{ok:false}`; the page then falls back to the visitor's email app, so a lead is never silently lost.
 */
class SiteLeadController extends Controller
{
    public const HONEYPOT = 'website';

    public function __construct(
        private readonly SiteLeadRegistry $registry,
        private readonly SiteLeadBusinessResolver $businesses,
        private readonly SiteLeadFormProvisioner $provisioner,
        private readonly FormSubmissionService $submissions,
    ) {
    }

    public function store(Request $request, string $siteKey): JsonResponse
    {
        $site = $this->registry->find($siteKey);

        if ($site === null) {
            return response()->json(['ok' => false], 404);
        }

        $origin = $request->headers->get('Origin');

        if (! $site->allowsOrigin($origin)) {
            return response()->json(['ok' => false], 403);
        }

        $reply = fn (array $body, int $status) => response()->json($body, $status)
            ->header('Access-Control-Allow-Origin', strtolower(rtrim((string) $origin, '/')))
            ->header('Vary', 'Origin')
            ->header('Cache-Control', 'no-store');

        if (trim((string) $request->input(self::HONEYPOT)) !== '') {
            return $reply(['ok' => true], 200);
        }

        try {
            [$business, $location] = $this->businesses->resolve($site);
            $deployment = $this->provisioner->deploymentFor($site, $business, $location);
            $result = $this->submissions->submit((string) $deployment->uid, $this->answers($request) + [
                FormSubmissionService::TOKEN_FIELD => FormOperationToken::issue($deployment),
            ]);

            // The owner turned the form into a questionnaire: the static page cannot answer later pages, and nothing
            // was recorded. Treat it as unavailable so the page falls back to email instead of reporting success.
            if (! $result->isFinal()) {
                throw new SiteLeadUnavailableException('form_incompatible');
            }
        } catch (ValidationException $e) {
            // Only errors on fields the page actually has are the visitor's to fix. An error on any other question
            // (the owner added a required one) can never be answered here: fall back to email rather than lose the lead.
            if (array_diff(array_keys($e->errors()), array_column(SiteLeadFormProvisioner::FIELDS, 'key')) !== []) {
                Log::warning('site_leads.refused', ['site' => $site->key, 'reason' => 'form_incompatible']);

                return $reply(['ok' => false], 503);
            }

            return $reply(['ok' => false, 'errors' => $e->errors()], 422);
        } catch (SiteLeadUnavailableException|FormUnavailableException $e) {
            Log::warning('site_leads.refused', ['site' => $site->key, 'reason' => $e->getMessage()]);

            return $reply(['ok' => false], 503);
        }

        return $reply(['ok' => true], 200);
    }

    /** Only the standard field keys are passed on; anything else posted is ignored. */
    private function answers(Request $request): array
    {
        $answers = [];

        foreach (SiteLeadFormProvisioner::FIELDS as $field) {
            $value = $request->input($field['key']);

            if (is_string($value)) {
                $answers[$field['key']] = $field['type'] === 'text' ? Str::limit(trim($value), 200, '') : trim($value);
            }
        }

        return $answers;
    }
}
