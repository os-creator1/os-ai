<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Library\OwnerApp\Accounts\OwnerAccountDetail;
use App\Library\OwnerApp\Accounts\OwnerAccountDirectory;
use App\Library\OwnerApp\Billing\SubscriptionPreview;
use App\Library\OwnerApp\Health\OwnerHealth;
use App\Library\OwnerApp\Insights\OwnerBusinessInsights;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\OwnerApp\Stats\OwnerMetrics;
use App\Library\OwnerApp\Stats\OwnerRecords;
use App\Library\PlatformOwner\AccountDeletion\PermanentlyDeletedAccounts;
use App\Models\PlatformAdminAction;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The read side: overview, accounts, users, health and the audit trail. */
class OwnerDashboardController extends Controller
{
    /** The records a dashboard figure is made of, for the same period. */
    public function records(Request $request, string $metric, OwnerRecords $records): JsonResponse
    {
        $data = $request->validate([
            'range' => ['nullable', Rule::in(OwnerMetrics::RANGES)],
            'timezone' => ['nullable', 'timezone'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom', 'after_or_equal:from'],
        ]);

        return response()->json(['data' => $records->list($metric, $data['range'] ?? '30d', $data['timezone'] ?? 'UTC', $data['from'] ?? null, $data['to'] ?? null)
            ?? throw new OwnerAppException('not_found', 'That figure has no list of records.', 404)]);
    }

    public function overview(Request $request, OwnerMetrics $metrics): JsonResponse
    {
        $data = $request->validate([
            'range' => ['nullable', Rule::in(OwnerMetrics::RANGES)],
            'timezone' => ['nullable', 'timezone'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:range,custom', 'after_or_equal:from'],
        ]);

        if (($data['range'] ?? null) === 'custom' && \Carbon\Carbon::parse($data['from'])->diffInDays($data['to']) > 366) {
            throw new OwnerAppException('validation_failed', 'Choose a range of one year or less.');
        }

        return response()->json(['data' => $metrics->overview($data['range'] ?? '30d', $data['timezone'] ?? 'UTC', $data['from'] ?? null, $data['to'] ?? null)]);
    }

    public function accounts(Request $request, OwnerAccountDirectory $directory): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'filter' => ['nullable', Rule::in(OwnerAccountDirectory::FILTERS)],
            'days' => ['nullable', 'integer', 'between:1,365'],
            'timezone' => ['nullable', 'timezone'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $directory->accounts($data)]);
    }

    public function account(string $uid, OwnerAccountDetail $detail): JsonResponse
    {
        $workspace = Workspace::query()->where('uid', $uid)
            ->tap(fn ($q) => PermanentlyDeletedAccounts::withoutWorkspaces($q, 'workspaces.id'))->first()
            ?? throw new OwnerAppException('not_found', 'That account does not exist.', 404);

        // "View As" stays where it is authorized today: the web admin, behind the normal sign-in. No token is handed over.
        return response()->json(['data' => $detail->show($workspace) + ['web_url' => route('admin.workspaces.show', $workspace)]]);
    }

    public function users(Request $request, OwnerAccountDirectory $directory): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1']]);

        return response()->json(['data' => $directory->users($data['q'] ?? null, (int) ($data['page'] ?? 1))]);
    }

    public function insights(Request $request, OwnerBusinessInsights $insights): JsonResponse
    {
        return response()->json(['data' => $insights->report((int) $request->user()->id)]);
    }

    public function planPreview(Request $request, string $uid, SubscriptionPreview $preview): JsonResponse
    {
        $data = $request->validate(['tier' => ['required', 'in:core,growth,agency']]);
        $workspace = \App\Models\Workspace::query()->where('uid', $uid)->first()
            ?? throw new OwnerAppException('not_found', 'That account does not exist.', 404);

        return response()->json(['data' => $preview->show($workspace, \App\Enums\Entitlement\WorkspacePlanTier::from($data['tier']))]);
    }

    public function health(OwnerHealth $health): JsonResponse
    {
        return response()->json(['data' => $health->report()]);
    }

    public function audit(Request $request): JsonResponse
    {
        $page = PlatformAdminAction::query()->with('actor:id,first_name,last_name')->orderByDesc('id')->simplePaginate(30);

        return response()->json(['data' => [
            'items' => collect($page->items())->map(fn (PlatformAdminAction $a) => [
                'id' => $a->id, 'action' => $a->action, 'summary' => $a->summary, 'reason' => $a->reason,
                'actor' => trim(($a->actor?->first_name ?? '') . ' ' . ($a->actor?->last_name ?? '')),
                'before' => $a->payload['before'] ?? null, 'after' => $a->payload['after'] ?? null,
                'at' => $a->created_at?->toIso8601String(),
            ]),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
        ]]);
    }
}
