<?php

namespace App\Library\GuidedSetup\Connections;

use App\Enums\Calendar\ExternalCalendarConnectionState;
use App\Enums\Documents\StripeConnectionStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Library\AgencySeo\Google\GoogleSeoClient;
use App\Library\Entitlement\EntitlementManager;
use App\Models\Business;
use App\Models\BusinessEmailAccount;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessMessagingNumber;
use App\Models\BusinessStripeConnection;
use App\Models\ExternalCalendarConnection;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\WebsiteDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Points to MotionGrove's existing authorized connection screens and reports what they say is connected. It never
 * collects a credential, never starts an authorization itself and never buys anything.
 */
final class ConnectionGuide
{
    /** key => [title, what it is for, words that mean it, costs money?] */
    public const CONNECTIONS = [
        'email' => ['Email', 'Send and receive customer email from your own address (Gmail or Microsoft).', '/\b(e-?mail|gmail|outlook|inbox)\b/i', null],
        'calendar' => ['Calendar', 'Keep your Google Calendar or Outlook in step so you are never double-booked.', '/\b(calendar|gcal)\b/i', null],
        'google_profile' => ['Google Business Profile', 'Show your hours, reviews and posts on Google.', '/\b(google (business )?profile|gbp|google business|google maps|google listing)\b/i', null],
        'analytics' => ['Google Analytics', 'See how many people visit your website.', '/\b(analytics|ga4)\b/i', null],
        'search_console' => ['Search Console', 'See the searches that bring people to your website.', '/\b(search console)\b/i', null],
        'payments' => ['Stripe payments', 'Take deposits and invoice payments online.', '/\b(stripe|payments?|take (card|money)|get paid)\b/i', 'Stripe charges a fee on each payment.'],
        'phone' => ['Business phone and calling', 'A business number people can call, and calls from your contacts screen.', '/\b(phone|calls?|calling|number)\b/i', 'Numbers and calls are paid from your plan and usage balance. Nothing is bought until you confirm it on that screen.'],
        'sms' => ['Text messaging', 'Send and receive texts from your business number.', '/\b(text(s|ing)?|sms|messaging)\b/i', 'Texts are paid from your plan and usage balance. Nothing is bought until you confirm it on that screen.'],
        'domain' => ['Your domain', 'Use your own web address for your website.', '/\b(domain|web address)\b/i', 'Domain names have a yearly price, shown before you buy.'],
    ];

    public function __construct(private readonly EntitlementManager $entitlements, private readonly GoogleSeoClient $google,
        private readonly \App\Library\AgencySeo\AgencySeoContext $agencies,)
    {
    }

    /**
     * Search Console and Analytics use the same Google connector an agency uses. Connected means signed in and a
     * property chosen; without the platform's Google client the old tracking screen is all there is.
     *
     * @return array{0: bool, 1: bool, 2: ?string}
     */
    private function googleData(Business $business, string $product, int $actorId, \Closure $to, array $params, bool &$selfServe): array
    {
        // An agency signs in with its own Google account for its clients. That account's property list is the
        // agency's, so a linked client never sees or uses it here.
        if ($this->agencies->agencyFor($business) !== null) {
            $reading = DB::table('seo_google_properties')->where('business_id', $business->id)->where('product', $product)->exists();

            return [$reading, false, null];
        }

        $connection = BusinessGoogleConnection::query()->where('business_id', $business->id)->where('product', $product)
            ->where('state', GoogleConnectionState::Active->value)->first();
        $chosen = $connection !== null && DB::table('seo_google_properties')->where('business_id', $business->id)->where('product', $product)->exists();
        // Only the person who signed in may pick from what their account can see; anyone else signs in themselves.
        $signedIn = $connection !== null && ($chosen || (int) $connection->connected_by_user_id === $actorId);
        $selfServe = $this->google->configured();

        return [$chosen, $signedIn && ! $chosen, $to('customer.workspaces.businesses.website.tracking.index', $params)];
    }

    /** @return list<string> the connections a message asks for, for example "Connect my email" */
    public function match(string $text): array
    {
        // Only a request to connect something, never a statement that merely mentions it ("our email is ...").
        if (preg_match('/^\s*(?:please\s+|can you\s+|i want to\s+|let\'?s\s+|help me\s+)*(connect|link|set ?up|hook up|add|use|integrate)\b/i', $text) !== 1
            || str_contains($text, '@') || mb_strlen($text) > 90) {
            return [];
        }

        if (preg_match('/google (calendar)/i', $text) === 1) {
            return ['calendar'];
        }

        $keys = [];

        foreach (self::CONNECTIONS as $key => [, , $pattern]) {
            if (preg_match($pattern, $text) === 1) {
                $keys[] = $key;
            }
        }

        return array_slice($keys, 0, 2);
    }

    /** @return list<array<string, mixed>> */
    public function cards(User $actor, GuidedSetupSession $session): array
    {
        return array_map(fn (string $key) => $this->card($actor, $session, $key), array_keys(self::CONNECTIONS));
    }

    /** @return array{key: string, title: string, about: string, cost: ?string, status: string, url: ?string, message: string} */
    public function card(User $actor, GuidedSetupSession $session, string $key): array
    {
        [$title, $about, , $cost] = self::CONNECTIONS[$key];
        $card = ['key' => $key, 'title' => $title, 'about' => $about, 'cost' => $cost, 'status' => 'needs_business', 'url' => null, 'self_serve' => false,
            'message' => "Let's build your account first, then you can connect {$title}."];
        $business = $session->business;

        if ($business === null || $business->workspace === null) {
            return $card;
        }

        $params = ['workspaceUid' => $business->workspace->uid, 'businessUid' => $business->uid];
        $to = fn (string $route, array $p = []) => Route::has($route) ? route($route, $p) : null;
        $entitled = fn (string $feature) => $this->entitlements->decide($business->workspace, $business, $feature, (int) $actor->id)->allowed;
        // [connected, started but not finished, where to do it]
        $rows = fn (\Illuminate\Support\Collection $rows, \Closure $active) => [$rows->contains($active), $rows->isNotEmpty()];
        $numbers = fn () => BusinessMessagingNumber::query()->whereHas('identity', fn ($q) => $q->where('business_id', $business->id))->get();
        $note = null;
        $selfServe = false;

        [$connected, $partial, $url] = match ($key) {
            'email' => [...$rows(BusinessEmailAccount::query()->where('business_id', $business->id)->get(), fn ($a) => $a->state?->value === 'active'),
                $to('customer.workspaces.businesses.email.show', $params)],
            'calendar' => [...$rows(ExternalCalendarConnection::query()->where('user_id', $actor->id)->get(), fn ($c) => $c->state === ExternalCalendarConnectionState::Active),
                $to('customer.calendar-connection.show')],
            'google_profile' => [...$rows(BusinessGoogleConnection::query()->where('business_id', $business->id)->where('product', GoogleConnectionProduct::BusinessProfile->value)->get(), fn ($c) => $c->state === GoogleConnectionState::Active),
                $entitled(PlatformFeature::GoogleBusinessProfileModule->value) ? $to('customer.workspaces.businesses.gbp.index', $params) : null],
            'payments' => [...$rows(BusinessStripeConnection::query()->where('business_id', $business->id)->get(), fn ($c) => $c->status === StripeConnectionStatus::Active),
                $entitled(PlatformFeature::PaymentsContracts->value) ? $to('customer.workspaces.businesses.payments.connect.show', $params) : null],
            'phone', 'sms' => [...$rows($numbers(), fn ($n) => ($n->status->value ?? $n->status) === 'active'),
                $to('customer.workspaces.businesses.text-messaging.show', $params)],
            'domain' => [...$rows(WebsiteDomain::query()->whereHas('website', fn ($q) => $q->where('business_id', $business->id))->get(), fn ($d) => ($d->status->value ?? $d->status) === 'active'),
                $to('customer.workspaces.businesses.website.domains.index', $params)],
            'analytics', 'search_console' => $this->googleData($business, $key, (int) $actor->id, $to, $params, $selfServe),
        };

        if ($key === 'phone' && ! config('messaging.voice.customer_calls.enabled') && ! config('messaging.voice.inbound.enabled')) {
            $note = 'Calling isn\'t switched on for this platform yet.';
            $url = $connected ? $url : null;
        }

        $card['url'] = $url;
        $card['self_serve'] = $selfServe;
        $card['status'] = match (true) {
            $connected => 'connected',
            $url === null => 'unavailable',
            $partial => 'partial',
            default => 'not_connected',
        };
        $card['message'] = match (true) {
            $note !== null => $note,
            $connected => "{$title} is already connected.",
            $url === null && in_array($key, ['analytics', 'search_console'], true) && $this->agencies->agencyFor($business) !== null => "Your agency looks after {$title} for you.",
            $url === null => "{$title} isn't part of your current plan.",
            $partial && $selfServe => 'Signed in. Choose which '.($key === 'analytics' ? 'property' : 'site').' to use.',
            $partial => "{$title} was started but isn't finished.",
            ! $selfServe && $key === 'analytics' => 'You can add your Google Analytics ID on your website\'s tracking screen. Google sign-in for Analytics isn\'t set up on this platform yet.',
            ! $selfServe && $key === 'search_console' => 'Google sign-in for Search Console isn\'t set up on this platform yet.',
            default => "Sign in on the secure {$title} screen. You'll be brought back here.",
        };

        return $card;
    }
}
