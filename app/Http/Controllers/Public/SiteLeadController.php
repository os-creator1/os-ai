<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\Forms\Exceptions\FormUnavailableException;
use App\Library\Forms\FormOperationToken;
use App\Library\Forms\FormSubmissionService;
use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadFieldCatalog;
use App\Library\SiteLeads\SiteLeadFormProvisioner;
use App\Library\SiteLeads\SiteLeadRegistry;
use App\Library\SiteLeads\SiteLeadSite;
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
 * like a success and stores nothing. Every answer is kept: the standard questions (SiteLeadFieldCatalog) go to their
 * own question, and so to the contact's matching custom field before any automation runs, and anything else is kept,
 * labelled, in "Other answers". A 422 carries only errors on the page's own fields. Refusals the visitor cannot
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
            $answers = $this->answers($request, $site);

            // The form normally asks every standard question (the provisioner adds any missing). If that repair could
            // not be made, an answer the live version does not ask would be silently dropped: fall back to email
            // rather than acknowledge a partly lost inquiry.
            $asked = collect($deployment->form?->currentVersion()?->fields ?? [])->pluck('key')->all();

            if (array_diff(array_keys($answers), $asked) !== []) {
                throw new SiteLeadUnavailableException('form_incompatible');
            }

            $result = $this->submissions->submit((string) $deployment->uid, $answers + [
                FormSubmissionService::TOKEN_FIELD => FormOperationToken::issue($deployment),
            ]);

            // The owner turned the form into a questionnaire: the static page cannot answer later pages, and nothing
            // was recorded. Treat it as unavailable so the page falls back to email instead of reporting success.
            if (! $result->isFinal()) {
                throw new SiteLeadUnavailableException('form_incompatible');
            }
        } catch (ValidationException $e) {
            // Only errors on fields the page actually posted are the visitor's to fix. An error on any other question
            // (the owner made one required that this page does not show, standard or not) can never be answered here:
            // fall back to email rather than lose the lead.
            if (array_diff(array_keys($e->errors()), $this->postedKeys($request, $site)) !== []) {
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

    /** Names that are never answers: the honeypot, the form token and Laravel's own. */
    private const NOT_ANSWERS = [self::HONEYPOT, FormSubmissionService::TOKEN_FIELD, FormSubmissionService::HONEYPOT_FIELD, '_token', 'location_uid', 'page'];

    private const TEXT_MAX = 200;

    private const TEXTAREA_MAX = 2000;

    /**
     * Every posted answer, under the standard question it belongs to (SiteLeadFieldCatalog, after the site's own
     * field_aliases). Nothing the visitor typed is dropped: an answer posted under a name no standard question has, a
     * second answer for the same question, an event date that is not a date, and the full text of an over-long answer
     * are all kept, labelled, in "Other answers" on the submission.
     *
     * @return array<string, string>
     */
    private function answers(Request $request, SiteLeadSite $site): array
    {
        $answers = [];
        $other = [];
        $standard = SiteLeadFieldCatalog::keys();

        foreach ($request->post() as $name => $raw) {
            $name = (string) $name;
            $value = $this->text($raw);

            if ($value === '' || in_array($name, self::NOT_ANSWERS, true) || $name === SiteLeadFieldCatalog::OTHER_ANSWERS) {
                continue;
            }

            // An alias only translates a page published before it used the standard name: a page that also posts the
            // standard name itself (even blank) is a newer page, and its field means what it says.
            $key = $site->standardKey($name);
            $key = $key !== $name && $request->exists($key) ? $name : $key;
            $field = in_array($key, $standard, true) ? SiteLeadFieldCatalog::field($key) : null;

            if ($field === null || isset($answers[$key])) {
                $other[] = $this->labelFor($name).': '.$value;

                continue;
            }

            if ($key === 'event_date') {
                $date = self::eventDate($value);

                if ($date === null) {
                    $other[] = 'Event date: '.$value;

                    continue;
                }

                $value = $date;
            }

            $max = $field['type'] === 'textarea' ? self::TEXTAREA_MAX : self::TEXT_MAX;

            if (mb_strlen($value) > $max) {
                $other[] = $field['label'].' (full text): '.$value;
                $value = mb_substr($value, 0, $max);
            }

            $answers[$key] = $value;
        }

        $posted = $this->text($request->post(SiteLeadFieldCatalog::OTHER_ANSWERS));
        $lines = array_values(array_filter(array_merge([$posted], $other), fn (string $line) => $line !== ''));

        if ($lines !== []) {
            $joined = implode("\n", $lines);

            if (mb_strlen($joined) > self::TEXTAREA_MAX) {
                Log::warning('site_leads.other_answers_truncated', ['site' => $site->key, 'length' => mb_strlen($joined)]);
                $joined = mb_substr($joined, 0, self::TEXTAREA_MAX - 1).'…';
            }

            $answers[SiteLeadFieldCatalog::OTHER_ANSWERS] = $joined;
        }

        return $answers;
    }

    /**
     * The standard questions this page posted a field for, answered or left blank (after the site's aliases).
     *
     * @return list<string>
     */
    private function postedKeys(Request $request, SiteLeadSite $site): array
    {
        $keys = [];

        foreach (array_keys($request->post()) as $name) {
            $name = (string) $name;
            $key = $site->standardKey($name);
            $keys[] = $key !== $name && $request->exists($key) ? $name : $key;
        }

        return array_values(array_intersect(array_unique($keys), SiteLeadFieldCatalog::keys()));
    }

    /** A posted value as trimmed text; a multi-choice answer (name[]) is joined with commas. */
    private function text(mixed $raw): string
    {
        if (is_array($raw)) {
            return implode(', ', array_filter(array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', $raw), fn (string $item) => $item !== ''));
        }

        return is_scalar($raw) ? trim((string) $raw) : '';
    }

    private function labelFor(string $name): string
    {
        $label = trim(str_replace(['_', '-'], ' ', Str::limit($name, 40, '')));

        return $label === '' ? 'Answer' : Str::ucfirst($label);
    }

    /**
     * The event date as Y-m-d: a date picker already posts that; a typed US date ("6/12/2027", "June 12, 2027") is
     * converted. Anything else (a range, "next spring") is not guessed at, and returns null.
     */
    public static function eventDate(string $value): ?string
    {
        foreach (['!Y-m-d', '!n/j/Y', '!n-j-Y', '!F j, Y', '!F j Y', '!M j, Y', '!M j Y', '!j F Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value);
            $errors = \DateTimeImmutable::getLastErrors();

            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
