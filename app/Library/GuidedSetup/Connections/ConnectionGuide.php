<?php

namespace App\Library\GuidedSetup\Connections;

use App\Enums\Calendar\ExternalCalendarConnectionState;
use App\Enums\Documents\StripeConnectionStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Library\Entitlement\EntitlementManager;
use App\Models\BusinessEmailAccount;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessMessagingNumber;
use App\Models\BusinessStripeConnection;
use App\Models\ExternalCalendarConnection;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\WebsiteDomain;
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
        'phone' => ['Phone and texting', 'A business number for calls and text messages.', '/\b(phone|calls?|calling|text(ing)?|sms|messaging|number)\b/i', 'Numbers, calls and texts are paid from your plan and usage balance. Nothing is bought until you confirm it on that screen.'],
        'domain' => ['Your domain', 'Use your own web address for your website.', '/\b(domain|web address)\b/i', 'Domain names have a yearly price, shown before you buy.'],
    ];

    public function __construct(private readonly EntitlementManager $entitlements)
    {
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
        $card = ['key' => $key, 'title' => $title, 'about' => $about, 'cost' => $cost, 'status' => 'needs_business', 'url' => null,
            'message' => "Let's build your account first, then you can connect {$title}."];
        $business = $session->business;

        if ($business === null || $business->workspace === null) {
            return $card;
        }

        $params = ['workspaceUid' => $business->workspace->uid, 'businessUid' => $business->uid];
        $to = fn (string $route, array $p = []) => Route::has($route) ? route($route, $p) : null;
        $entitled = fn (string $feature) => $this->entitlements->decide($business->workspace, $business, $feature, (int) $actor->id)->allowed;

        [$connected, $url] = match ($key) {
            'email' => [
                BusinessEmailAccount::query()->where('business_id', $business->id)->get()->contains(fn ($a) => $a->state?->value === 'active'),
                $to('customer.workspaces.businesses.email.show', $params),
            ],
            'calendar' => [
                ExternalCalendarConnection::query()->where('user_id', $actor->id)->where('state', ExternalCalendarConnectionState::Active->value)->exists(),
                $to('customer.calendar-connection.show'),
            ],
            'google_profile' => [
                BusinessGoogleConnection::query()->where('business_id', $business->id)->where('state', GoogleConnectionState::Active->value)->exists(),
                $entitled(PlatformFeature::GoogleBusinessProfileModule->value) ? $to('customer.workspaces.businesses.gbp.index', $params) : null,
            ],
            'payments' => [
                BusinessStripeConnection::query()->where('business_id', $business->id)->where('status', StripeConnectionStatus::Active->value)->exists(),
                $entitled(PlatformFeature::PaymentsContracts->value) ? $to('customer.workspaces.businesses.payments.connect.show', $params) : null,
            ],
            'phone' => [
                BusinessMessagingNumber::query()->whereHas('identity', fn ($q) => $q->where('business_id', $business->id))->where('status', 'active')->exists(),
                $to('customer.workspaces.businesses.text-messaging.show', $params),
            ],
            'domain' => [
                WebsiteDomain::query()->whereHas('website', fn ($q) => $q->where('business_id', $business->id))->where('status', 'active')->exists(),
                $to('customer.workspaces.businesses.website.domains.index', $params),
            ],
            // There is no owner-facing Google connection for these yet; the website's tracking screen is what exists.
            'analytics', 'search_console' => [false, $to('customer.workspaces.businesses.website.tracking.index', $params)],
        };

        $card['url'] = $url;
        $card['status'] = $connected ? 'connected' : ($url === null ? 'unavailable' : 'not_connected');
        $card['message'] = match (true) {
            $connected => "{$title} is already connected.",
            $url === null => "{$title} isn't part of your current plan.",
            $key === 'analytics' => 'You can add your Google Analytics ID on your website\'s tracking screen. A direct Google sign-in for Analytics is not available yet.',
            $key === 'search_console' => 'Search Console can\'t be connected by your own sign-in yet. If an agency manages your SEO, they connect it for you.',
            default => "Open the secure {$title} screen to connect. Come back here when you're done.",
        };

        return $card;
    }
}
