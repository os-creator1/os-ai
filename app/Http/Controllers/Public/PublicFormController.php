<?php

namespace App\Http\Controllers\Public;

use App\Enums\Forms\FormDeploymentSource;
use App\Enums\GoogleAds\LeadAttributionEntrySurface;
use App\Enums\GoogleAds\LeadAttributionSubjectType;
use App\Http\Controllers\Controller;
use App\Library\GoogleAds\Attribution\LeadAttributionRecorder;
use App\Library\Forms\Embed\EmbedAppearance;
use App\Library\Forms\Embed\EmbedConfirmation;
use App\Library\Forms\Exceptions\FormUnavailableException;
use App\Library\Forms\FormDeploymentContext;
use App\Library\Forms\FormDeploymentResolver;
use App\Library\Forms\FormOperationToken;
use App\Library\Forms\FormSessionStore;
use App\Library\Forms\FormSubmissionService;
use App\Models\FormSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Forms V1 — the form's own public link: a guest adapter into
 * FormSubmissionService, the canonical writer.
 *
 * The URL carries a DEPLOYMENT uid, which is the deterministic evidence of the
 * Location (FormDeploymentResolver). Every action re-runs the identical
 * authority stack before it renders or reads a single guest value, and EVERY
 * refusal — unknown link, switched-off form, archived Location, unentitled or
 * locked account — is the same 404, so a visitor learns nothing about why.
 *
 * ONE FLOW, ONE VERSION. Starting a form issues ONE operation token, pinned to
 * the version shown (FormOperationToken). A one-page form is a single GET and
 * POST. A questionnaire carries the same token through every page: the page URL
 * embeds it, the server holds the answers in a session (FormSessionStore) rather
 * than trusting the browser to carry them, and next/back never switch version
 * even if the owner publishes a newer one meanwhile. Moving between pages creates
 * no Contact, Opportunity, event or submission — only the final POST does.
 *
 * A stale, forged or out-of-order page address is a 404; a token that does not
 * verify, belongs to another deployment, or names a version that is not a version
 * of this Form is a 404 on GET and a validation refusal on POST.
 *
 * A filled honeypot is answered exactly like a success and stores nothing: a
 * bot is told nothing it can adapt to, and no row, Contact or event exists to
 * pollute the Business.
 */
class PublicFormController extends Controller
{
    public function __construct(
        private readonly FormDeploymentResolver $resolver,
        private readonly FormSubmissionService $submissions,
        private readonly FormSessionStore $sessions,
        private readonly LeadAttributionRecorder $attribution,
    ) {
    }

    /** The start of a form or questionnaire: issues the token, shows the FIRST page. */
    public function show(string $deploymentUid): View
    {
        $context = $this->resolveOrNotFound($deploymentUid);

        return $this->renderPage($context, FormOperationToken::issue($context->deployment, $context->version), $context->version->pageKeys()[0], []);
    }

    /** A later (or revisited) page of a questionnaire. */
    public function page(string $deploymentUid, string $token, string $pageKey): View
    {
        $context = $this->pinnedOrNotFound($deploymentUid, $token);

        if (! $context->version->isMultiPage()) {
            abort(404);
        }

        $claims = FormOperationToken::claims($context->deployment, $token);
        $session = $this->sessions->find($context, $claims['nonce']);

        // Opening a page needs every earlier page completed: a stale, skipped or
        // invented page address fails closed.
        abort_unless($this->sessions->canOpen($context, $session, $pageKey), 404);

        return $this->renderPage($context, $token, $pageKey, $session?->answers ?? []);
    }

    public function submit(Request $request, string $deploymentUid): RedirectResponse|Response
    {
        // Authority first, before any guest input is inspected.
        $this->resolveOrNotFound($deploymentUid);

        if (trim((string) $request->input(FormSubmissionService::HONEYPOT_FIELD)) !== '') {
            return redirect()->route('public.forms.thanks', ['deploymentUid' => $deploymentUid] + $this->embedQuery($request));
        }

        try {
            $result = $this->submissions->submit($deploymentUid, $request->all());
        } catch (FormUnavailableException) {
            abort(404);
        } catch (ValidationException $e) {
            return $this->invalid($request, $deploymentUid, $e);
        }

        if (! $result->isFinal()) {
            return redirect()->route('public.forms.page', [
                'deploymentUid' => $deploymentUid, 'token' => (string) $request->input(FormSubmissionService::TOKEN_FIELD), 'pageKey' => $result->nextPage,
            ] + $this->embedQuery($request));
        }

        // Google Ads contract §10 — after commit, never able to fail the submission.
        if (! $result->replayed) {
            $this->attribution->record(
                (int) $result->submission->business_id,
                (int) $result->submission->business_location_id,
                $result->submission->contact_id === null ? null : (int) $result->submission->contact_id,
                LeadAttributionSubjectType::FormSubmission,
                (int) $result->submission->id,
                LeadAttributionEntrySurface::PublicForm,
                $request,
            );
        }

        if ($request->query('embed') === '1') {
            // The embedded confirmation echoes this visitor's own answers, so its address is a short-lived signed one (the
            // same 15 minutes as the conversion announcement). A refresh keeps working; a guessed, edited, expired or
            // shared-later address shows no answers. Relative, so it verifies behind any proxy or custom domain.
            return redirect()->to(URL::temporarySignedRoute(
                'public.forms.thanks', now()->addMinutes(15), ['deploymentUid' => $deploymentUid, 's' => $result->submission->uid, 'embed' => 1], false,
            ));
        }

        return redirect()->route('public.forms.thanks', ['deploymentUid' => $deploymentUid, 's' => $result->submission->uid]);
    }

    public function thanks(Request $request, string $deploymentUid): Response
    {
        $context = $this->resolveOrNotFound($deploymentUid);

        // Show the thank-you of the version the visitor actually completed, when
        // the submission is named and genuinely belongs to this deployment.
        $submitted = $request->query('s');
        $submission = is_string($submitted) && Str::isUuid($submitted)
            ? FormSubmission::query()->where('uid', $submitted)->where('form_deployment_id', $context->deployment->id)->first()
            : null;

        // Conversion bridge: ONLY a stored submission of a Website-source deployment is announced to the embedding page. A
        // spam (honeypot) redirect, an unknown or forged `s`, or a direct-link form carries nothing to announce.
        // A thank-you reloaded or bookmarked long after the submission announces nothing (no late, repeated conversions).
        $announce = $submission !== null
            && $context->deployment->source === FormDeploymentSource::Website->value
            && $submission->created_at !== null && $submission->created_at->gt(now()->subMinutes(15));

        $embed = $this->embedFor($request, $context);
        $version = $submission?->version ?? $context->version;
        $extras = null;

        // Answers are shown only for THIS deployment's own submission AND an unexpired signature minted for this visitor's
        // redirect. Anything else (a bare ?s=, a forged or other-deployment id, an old link) gets the compact message.
        if ($embed !== null && $submission !== null && $request->hasValidRelativeSignature()) {
            $config = EmbedConfirmation::from($context->deployment->embed_confirmation);
            $extras = [
                'name' => EmbedConfirmation::firstName($version, $submission),
                'rows' => $config->rows($version, $submission),
                'steps' => $config->steps,
                'actions' => $config->visibleActions(),
            ];
        } elseif ($embed !== null) {
            $config = EmbedConfirmation::from($context->deployment->embed_confirmation);
            $extras = ['name' => null, 'rows' => [], 'steps' => $config->steps, 'actions' => $config->visibleActions()];
        }

        $response = response()->view('public.forms.thanks', [
            'embed' => $embed,
            'extras' => $extras,
            'context' => $context,
            'version' => $version,
            'announce' => $announce ? [
                'submission_uid' => (string) $submission->uid,
                'deployment_uid' => (string) $context->deployment->uid,
            ] : null,
        ]);

        // A page that may echo one visitor's answers is never stored by a shared cache.
        return $extras !== null && $extras['rows'] !== [] ? $response->header('Cache-Control', 'no-store, private') : $response;
    }

    /**
     * @param  array<string, mixed>  $answers  the server-held answers to pre-fill
     */
    private function renderPage(FormDeploymentContext $context, string $token, string $pageKey, array $answers): View
    {
        $version = $context->version;
        $index = $version->pageIndex($pageKey) ?? abort(404);
        $pages = $version->pages();

        $embed = $this->embedFor(request(), $context);

        return view('public.forms.show', [
            'embed' => $embed,
            'context' => $context,
            'version' => $version,
            'token' => $token,
            'tokenField' => FormSubmissionService::TOKEN_FIELD,
            'pageField' => FormSubmissionService::PAGE_FIELD,
            'honeypot' => FormSubmissionService::HONEYPOT_FIELD,
            'pageKey' => $pageKey,
            'page' => $pages[$index],
            'pageNumber' => $index + 1,
            'pageCount' => count($pages),
            'isLast' => $index === count($pages) - 1,
            'fields' => $version->fieldsOnPage($pageKey),
            'answers' => $answers,
            'backUrl' => $index > 0
                ? route('public.forms.page', ['deploymentUid' => $context->deployment->uid, 'token' => $token, 'pageKey' => $pages[$index - 1]['key']] + $this->embedQuery(request()))
                : null,
        ]);
    }

    /**
     * A refused submission is answered with the form itself (422), the visitor's answers and the messages in the body.
     * The public form is framed by the customer's own site, where the browser withholds the session cookie, so the
     * usual redirect-back-with-flashed-errors would show a fresh, silent form. Nothing here depends on a session, and
     * the same signed token (or a new one when it no longer verifies) carries the flow on.
     */
    private function invalid(Request $request, string $deploymentUid, ValidationException $e): Response
    {
        $context = $this->resolveOrNotFound($deploymentUid);
        $token = $request->input(FormSubmissionService::TOKEN_FIELD);
        $claims = FormOperationToken::claims($context->deployment, $token);

        try {
            $context = $claims === null ? $context : $this->resolver->pin($context, $claims['version_id']);
        } catch (FormUnavailableException) {
            $claims = null;
        }

        if ($claims === null) {
            $token = FormOperationToken::issue($context->deployment, $context->version);
        }

        $pageKey = (string) $request->input(FormSubmissionService::PAGE_FIELD);
        $pageKey = $context->version->pageIndex($pageKey) !== null ? $pageKey : $context->version->pageKeys()[0];

        $answers = collect($request->except([
            FormSubmissionService::TOKEN_FIELD, FormSubmissionService::PAGE_FIELD, FormSubmissionService::HONEYPOT_FIELD, '_token',
        ]))->filter(fn ($value) => is_string($value) || is_array($value))->all();

        $view = $this->renderPage($context, (string) $token, $pageKey, $answers)->withErrors($e->errors());

        return response($view->render(), 422);
    }

    /**
     * The saved embedded appearance, but ONLY for a frame the owner's snippet marked `?embed=1`. Standalone links and
     * snippets copied before this feature carry no marker and keep the current look. The appearance is read from the
     * authoritative deployment, never from the request, so a visitor cannot restyle a form by editing the URL.
     */
    private function embedFor(Request $request, FormDeploymentContext $context): ?EmbedAppearance
    {
        return $request->query('embed') === '1' ? EmbedAppearance::from($context->deployment->embed_appearance) : null;
    }

    /** @return array<string, int> the marker that keeps an embedded flow embedded across redirects */
    private function embedQuery(Request $request): array
    {
        return $request->query('embed') === '1' ? ['embed' => 1] : [];
    }

    private function resolveOrNotFound(string $deploymentUid): FormDeploymentContext
    {
        try {
            return $this->resolver->resolve($deploymentUid);
        } catch (FormUnavailableException) {
            abort(404);
        }
    }

    /** Current authority AND a token that verifies for a version of this Form; otherwise 404. */
    private function pinnedOrNotFound(string $deploymentUid, string $token): FormDeploymentContext
    {
        $context = $this->resolveOrNotFound($deploymentUid);
        $claims = FormOperationToken::claims($context->deployment, $token) ?? abort(404);

        try {
            return $this->resolver->pin($context, $claims['version_id']);
        } catch (FormUnavailableException) {
            abort(404);
        }
    }
}
