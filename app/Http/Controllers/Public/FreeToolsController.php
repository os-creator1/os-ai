<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\FreeTools\BookingCheck;
use App\Library\FreeTools\BookingHandoff;
use App\Library\FreeTools\Context;
use App\Library\FreeTools\InstantTools;
use App\Library\FreeTools\ReviewIntakeUnavailable;
use App\Library\FreeTools\ReviewRequests;
use App\Library\Marketing\MarketingSite;
use App\Library\WebsiteAnalytics\AnalyticsClientConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Free Tools for small outreach niches (photo booth owners, photographers, ...): the hub, the Booking check and the two free
 * review requests. The same actions answer on the main marketing site (/free-tools) and on every niche domain (/free-tools), so
 * all entry points share one set of logic and forms; the wording comes from the request's niche (App\Library\Marketing\Niche). Public and unauthenticated; the only write is a review request (ReviewRequests).
 */
class FreeToolsController extends Controller
{
    public function __construct(
        private readonly MarketingSite $site,
        private readonly BookingHandoff $handoff,
        private readonly ReviewRequests $reviews,
        private readonly AnalyticsClientConfig $analytics,
    ) {}

    public function hub(Request $request): Response
    {
        $ft = $this->context($request);

        return $this->render($ft, 'free-tools.hub', 'free-tools', ['tools' => [
            'booking-check' => $ft->url('booking-check', 'hub'),
            'local-search-review' => $ft->url('local-search-review', 'hub'),
            'google-ads-review' => $ft->url('google-ads-review', 'hub'),
        ]]);
    }

    public function check(Request $request): Response
    {
        $ft = $this->context($request);

        return $this->render($ft, 'free-tools.booking-check', 'booking-check', [
            'questions' => BookingCheck::questions($ft->niche),
            'old' => ['a' => [], 'focus' => '', 'story' => ''],
            'errors' => [],
        ]);
    }

    /**
     * Stateless on purpose: every answer comes back with the request, so nothing about the owner's answers is stored. The
     * response is the tie-breaker question when two outcomes are too close to call, otherwise the result.
     */
    public function checkResult(Request $request): Response
    {
        $ft = $this->context($request);
        $answers = BookingCheck::normaliseAnswers((array) $request->input('a', []), $ft->niche);
        $focus = $this->text($request->input('focus'), 240);
        $story = $this->text($request->input('story'), 1200);

        if ($answers === null) {
            return $this->render($ft, 'free-tools.booking-check', 'booking-check', [
                'questions' => BookingCheck::questions($ft->niche),
                'old' => ['a' => (array) $request->input('a', []), 'focus' => $focus, 'story' => $story],
                'errors' => ['Please answer all four questions so the result is based on what is really going on.'],
            ], 422);
        }

        $tieInput = $request->input('tie');
        $tie = is_string($tieInput) && in_array($tieInput, ['0', '1'], true) ? (int) $tieInput : null;
        $diagnosis = BookingCheck::diagnose($answers, $story, $tie, $ft->niche);

        if ($diagnosis['key'] === 'tie') {
            return $this->render($ft, 'free-tools.booking-check-tie', 'booking-check', [
                'tiebreaker' => BookingCheck::tiebreaker(...[...$diagnosis['pair'], $ft->niche]),
                'answers' => $answers, 'focus' => $focus, 'story' => $story,
            ]);
        }

        $result = BookingCheck::result($diagnosis['key'], $answers, $focus, $story, $diagnosis, $ft->niche);
        $toolOpen = $request->boolean('open_tool');
        $tool = ['open' => $toolOpen, 'output' => null, 'input' => [], 'ticked' => []];
        if ($toolOpen) {
            $input = (array) $request->input('t', []);
            $tool['input'] = array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 160) : '', $input);
            $checklist = InstantTools::checklist($ft->niche);
            $tool['ticked'] = array_values(array_filter(array_map('intval', (array) $request->input('ck', [])), fn ($i) => isset($checklist[$i])));
            $tool['output'] = match ($result['tool']) {
                'quote' => InstantTools::quoteFollowUp($tool['input']['name'] ?? '', $tool['input']['event'] ?? '', $tool['input']['question'] ?? '', $ft->niche),
                'first' => InstantTools::firstReply($tool['input']['business'] ?? '', $focus, $ft->niche),
                'profit' => InstantTools::profit($tool['input']['price'] ?? null, $tool['input']['hours'] ?? null, $tool['input']['rate'] ?? null, $tool['input']['costs'] ?? null, $ft->niche),
                'page' => InstantTools::pageCheck($tool['ticked'], $focus, $ft->niche),
                default => null,
            };
        }

        return $this->render($ft, 'free-tools.booking-check-result', 'booking-check', [
            'result' => $result, 'answers' => $answers, 'focus' => $focus, 'story' => $story, 'tool' => $tool,
            'bookUrl' => $ft->book('diag_'.$result['key']),
            'localUrl' => $ft->url('local-search-review', 'result_'.$result['key']),
            'adsUrl' => $ft->url('google-ads-review', 'result_'.$result['key']),
            'checkUrl' => $ft->url('booking-check'),
        ]);
    }

    public function review(Request $request, string $slug): Response
    {
        $ft = $this->context($request);
        $type = ReviewRequests::typeForSlug($slug) ?? abort(404);

        return $this->render($ft, 'free-tools.review', $slug, $this->reviewData($ft, $type, $slug, [], []));
    }

    public function submitReview(Request $request, string $slug): Response
    {
        $ft = $this->context($request);
        $type = ReviewRequests::typeForSlug($slug) ?? abort(404);
        $input = $request->only(array_keys(ReviewRequests::TYPES[$type]['rules']));

        // A bot that fills the hidden field is told it worked; nothing is written.
        if (trim((string) $request->input(ReviewRequests::HONEYPOT)) !== '') {
            return $this->render($ft, 'free-tools.review', $slug, $this->reviewData($ft, $type, $slug, [], [], true));
        }

        try {
            $outcome = $this->reviews->submit($type, array_map(fn ($v) => is_string($v) ? trim($v) : $v, $input), $this->source($ft, $slug), $ft->niche);
        } catch (ReviewIntakeUnavailable $e) {
            report($e);

            return $this->render($ft, 'free-tools.review', $slug, $this->reviewData($ft, $type, $slug, $input, ['form' => ['We could not save your request just now. Please try again in a little while, or book a call instead.']]), 503);
        }

        if (isset($outcome['errors'])) {
            return $this->render($ft, 'free-tools.review', $slug, $this->reviewData($ft, $type, $slug, $input, $outcome['errors']), 422);
        }

        return $this->render($ft, 'free-tools.review', $slug, array_merge($this->reviewData($ft, $type, $slug, [], [], true), ['savedEmail' => (string) ($input['email'] ?? '')]));
    }

    /** @return array<string, mixed> */
    private function reviewData(Context $ft, string $type, string $slug, array $old, array $errors, bool $saved = false): array
    {
        return [
            'type' => $type, 'config' => ReviewRequests::TYPES[$type], 'old' => $old, 'errors' => $errors, 'saved' => $saved,
            'action' => $ft->url($slug), 'honeypot' => ReviewRequests::HONEYPOT,
            'checkUrl' => $ft->url('booking-check', 'review_'.$type),
            'bookUrl' => $ft->book('review_'.$type), 'savedEmail' => '',
        ];
    }

    /** Where the request came from: the entry point inside the tools, the host, and the supported attribution tags. */
    private function source(Context $ft, string $slug): array
    {
        return array_filter([
            'entry' => $ft->entry() ?? 'direct',
            'tool' => $slug,
            'host' => strtolower($ft->request->getHost()),
            'photo_booth_domain' => $ft->onLandingHost,
            // Which niche website and domain the request came through, for attribution (the host is the originating domain).
            'niche' => $ft->niche->key,
            'domain' => $this->domain($ft->request),
        ] + $this->handoff->incoming($ft->request), fn ($v) => $v !== null && $v !== '');
    }

    private function context(Request $request): Context
    {
        abort_unless(Context::serves($request, $this->site), 404);

        return new Context($request, $this->handoff, Context::isLandingHost($request));
    }

    /** @param  array<string, mixed>  $data */
    private function render(Context $ft, string $view, string $page, array $data, int $status = 200): Response
    {
        $meta = $this->site->meta('free-tools');
        $meta['canonical'] = $ft->onLandingHost ? $ft->canonical('/'.$ft->request->path(), $ft->url('')) : $meta['canonical'];
        if ($ft->onLandingHost) {
            // A niche domain's pages carry that niche's title and description (the photo booth text equals the configured one).
            $meta['title'] = $ft->niche['seo.hub_title'];
            $meta['description'] = $ft->niche['seo.hub_description'];
        }

        return response()->view($view, $data + [
            'ft' => $ft,
            'n' => $ft->niche,
            'mg' => $this->site,
            'page' => $page === 'free-tools' && ! $ft->onLandingHost ? 'free-tools' : 'free-tool',
            'meta' => $meta,
            'analytics' => $this->analytics->forFreeTools($ft->book('cta')),
            'noindex' => $page !== 'free-tools' || $ft->onLandingHost,
        ], $status);
    }

    /** The visitor's own domain without www ("motiongrovephotos.com"): the originating domain recorded with a request. */
    private function domain(Request $request): string
    {
        return preg_replace('/\Awww\./', '', strtolower($request->getHost())) ?? '';
    }

    private function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }
}
