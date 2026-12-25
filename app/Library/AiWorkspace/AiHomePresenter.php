<?php

namespace App\Library\AiWorkspace;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantService;
use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Dashboard\DashboardSnapshot;
use App\Library\Dashboard\Home\HomeActionRouter;
use App\Library\Dashboard\Home\HomeBookingReader;
use App\Library\Navigation\CustomerContext;
use App\Library\Navigation\CustomerShellComposer;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * AI Home — a second VIEW of the same Home. Every figure, recommendation and setup step is
 * the one BusinessHomePresenter already produced for this actor; appointments and recent
 * conversations are read through the assistant's own actor-scoped readers. Nothing is
 * calculated twice, nothing is invented, and no model is called.
 */
final class AiHomePresenter
{
    public const MAX_RECOMMENDATIONS = 5;


    public function __construct(
        private readonly CustomerShellComposer $shell,
        private readonly HomeActionRouter $router,
        private readonly HomeBookingReader $booking,
        private readonly AssistantService $conversations,
        private readonly AssistantToolRegistry $tools,
        private readonly AssistantEndpoints $endpoints,
        private readonly SidebarNavigation $sidebar,
    ) {
    }

    /** @return array<string, mixed>|null null = show Classic Home (not a Business, or Home could not be composed) */
    public function present(?DashboardSnapshot $dashboard, CustomerContext $context, User $user): ?array
    {
        if ($dashboard === null || $dashboard->kind !== DashboardSnapshot::KIND_BUSINESS) {
            return null;
        }

        $home = $dashboard->band(DashboardSnapshot::BAND_COMMAND);
        $endpoints = $this->endpoints->forContext($context);

        if (! is_array($home) || $endpoints === null) {
            return null;
        }

        $assistant = $this->assistantContext($context, $user);
        $headlines = $dashboard->band(DashboardSnapshot::BAND_HEADLINES);

        return [
            'heading' => $dashboard->heading,
            'greeting' => $home['greeting'],
            'briefing' => $home['briefing']['unavailable'] ? null : $home['briefing']['text'],
            'status' => $home['status'],
            'suggestions' => array_values(array_filter($home['ask']['suggestions'], fn (array $s): bool => $s['available'])),
            'disclosure' => $home['ask']['disclosure'],
            'endpoints' => $endpoints,
            'metrics' => is_array($headlines) ? $headlines['items'] : [],
            'metricsFailed' => $dashboard->failed(DashboardSnapshot::BAND_HEADLINES),
            'metricsPeriod' => is_array($headlines) ? $headlines['currentLabel'] : null,
            'recommendations' => $this->recommendations($home),
            'recommendationsFailed' => $home['primaryFailed'],
            'insights' => $this->insights($assistant),
            'appointments' => $this->appointments($assistant),
            'activity' => array_slice($home['activity'], 0, 6),
            'activityFailed' => $dashboard->failed(DashboardSnapshot::BAND_RECENT_WORK),
            'conversations' => $this->recentConversations($assistant),
            'nav' => $this->sidebar->for($context, $user),
            'business' => $this->business($assistant),
            'onboarding' => $this->onboarding($assistant, $home),
            'billing' => $dashboard->band(DashboardSnapshot::BAND_BILLING_EXCEPTION),
        ];
    }

    /**
     * Home's own order: the one next move, then the queued recommendations, then anything else that
     * needs the customer. At most five, and never padded to reach three.
     *
     * @return array<int, array{title: string, detail: ?string, url: ?string, action: string, status: string}>
     */
    private function recommendations(array $home): array
    {
        $out = [];

        if (is_array($home['primary'])) {
            $p = $home['primary'];
            $out[] = [
                'title' => (string) $p['headline'],
                'detail' => $p['summary'] ?? ($p['why'][0] ?? null),
                'url' => $p['action']['url'] ?? $p['detailUrl'],
                'action' => (string) ($p['action']['label'] ?? 'See details'),
                'status' => $p['status'] === 'awaiting_approval' ? 'approval' : 'suggested',
            ];
        }

        foreach (array_merge($home['attention']['visible'], $home['attention']['overflow']) as $item) {
            $out[] = [
                'title' => (string) $item['text'],
                'detail' => null,
                'url' => $item['action']['url'] ?? null,
                'action' => (string) ($item['action']['label'] ?? 'Open'),
                'status' => $item['kind'] === 'approval' ? 'approval' : 'suggested',
            ];
        }

        foreach ($home['queue'] as $item) {
            $out[] = [
                'title' => (string) $item['title'],
                'detail' => $item['context'] ?? null,
                'url' => $item['url'],
                'action' => 'See details',
                'status' => $item['awaitingApproval'] ? 'approval' : 'suggested',
            ];
        }

        return array_slice(array_values(collect($out)->unique('title')->all()), 0, self::MAX_RECOMMENDATIONS);
    }

    /**
     * Business Intelligence's own JSON routes, when that module is installed and on. The browser asks them;
     * they apply its plan, permission and Location rules, and Home's recommendations stay as the fallback.
     *
     * @return array{feed: string, briefing: string, items: string}|null
     */
    private function insights(AssistantContext $context): ?array
    {
        $prefix = 'customer.workspaces.businesses.insights.';

        if (! config('business_insights.enabled') || ! Route::has($prefix . 'feed')) {
            return null;
        }

        $feed = route($prefix . 'feed', $context->scoped, false);

        return [
            'feed' => $feed,
            'briefing' => route($prefix . 'briefing', $context->scoped, false),
            'items' => preg_replace('#/feed$#', '/items', $feed),
        ];
    }

    /** @return array{items: array<int, array<string, string>>, failed: bool}|null null = Calendar is not this actor's */
    private function appointments(AssistantContext $context): ?array
    {
        $tool = $this->tools->availableReads($context)['schedule'] ?? null;

        if ($tool === null) {
            return null;
        }

        try {
            return ['items' => array_slice($tool->read($context, [])->display, 0, 5), 'failed' => false];
        } catch (Throwable $e) {
            report($e);

            return ['items' => [], 'failed' => true];
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function recentConversations(AssistantContext $context): array
    {
        try {
            return array_slice($this->conversations->history($context)['conversations'], 0, 8);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** @return array{name: string, place: ?string, initials: string} */
    private function business(AssistantContext $context): array
    {
        $name = trim((string) $context->business->name);
        $place = implode(', ', array_filter([$context->business->city ?? null, $context->business->state ?? null]));

        return [
            'name' => $name,
            'place' => $place === '' ? null : $place,
            'initials' => SidebarNavigation::initials($name),
        ];
    }

    /** @return array{view: string, data: array<string, mixed>}|null */
    private function onboarding(AssistantContext $context, array $home): ?array
    {
        foreach ([...app()->tagged(OnboardingPanelProvider::TAG), app(GuidedSetupPanel::class)] as $provider) {
            $panel = $provider->panel($context);

            if ($panel !== null) {
                return $panel;
            }
        }

        return is_array($home['setup'] ?? null) && ! $context->viewingAsClient()
            ? ['view' => 'customer.ai-workspace._setup', 'data' => ['setup' => $home['setup']]]
            : null;
    }

    /** The same server-derived actor context the assistant's own controller builds. */
    private function assistantContext(CustomerContext $context, User $user): AssistantContext
    {
        $workspace = Workspace::query()->findOrFail($context->frameWorkspace()->id);
        $business = Business::query()->where('workspace_id', $workspace->id)->findOrFail($context->selectedBusiness->id);
        $scoped = [$workspace->uid, $business->uid];
        $entitlements = $this->shell->currentMenuEntitlements($context);
        $summary = $entitlements->allows('calendar') && Gate::forUser($user)->allows('access_backend')
            ? $this->booking->summary($business, (int) $user->id)
            : null;

        return new AssistantContext(
            $workspace, $business, $user, $context, $entitlements,
            $this->router->forActor($context, $user, $entitlements, $scoped, $summary['firstLocationUid'] ?? null),
            $scoped,
        );
    }
}
