<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformAutomation\Announcements\PlatformAnnouncementAudience;
use App\Library\PlatformAutomation\Announcements\PlatformAnnouncementManager;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementReceipt;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Drafting and tracking. Sending, scheduling and cancelling are NOT here: they are the `owner_announcement` action, so
 * they always go through an audience preview and explicit approval.
 */
class OwnerAnnouncementController extends Controller
{
    public function __construct(
        private readonly PlatformAnnouncementManager $announcements,
        private readonly PlatformAdminAuditLog $audit,
    ) {
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => PlatformAnnouncement::query()->orderByDesc('id')->limit(50)->get()->map(fn ($a) => $this->present($a))]);
    }

    public function show(string $uid): JsonResponse
    {
        $a = $this->find($uid);
        $delivery = PlatformAnnouncementReceipt::query()->where('announcement_id', $a->id)
            ->selectRaw('channel, count(*) as targeted, count(delivered_at) as delivered, count(dismissed_at) as dismissed')->groupBy('channel')->get()
            ->map(fn ($r) => ['channel' => $r->channel, 'targeted' => (int) $r->targeted, 'delivered' => (int) $r->delivered, 'acknowledged' => (int) $r->dismissed]);

        return response()->json(['data' => $this->present($a) + ['delivery' => $delivery]]);
    }

    public function audience(Request $request): JsonResponse
    {
        $audience = $this->audienceFrom($request->validate(['audience' => ['required', 'array']])['audience']);
        $errors = PlatformAnnouncementAudience::errors($audience);

        if ($errors !== []) {
            throw new OwnerAppException('validation_failed', $errors[0]);
        }

        return response()->json(['data' => [
            'recipients' => PlatformAnnouncementAudience::query($audience)->count(),
            // Ids first: MySQL has no LIMIT inside an IN subquery.
            'sample' => User::query()->whereIn('id', PlatformAnnouncementAudience::query($audience)->limit(5)->pluck('users.id'))->pluck('email'),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $a = $this->announcements->create($this->input($request), (int) $request->user()->id);
        $this->audit->record((int) $request->user()->id, 'owner_app.announcement_created', 'announcement', $a->uid, 'Created announcement draft "' . $a->title . '"');

        return response()->json(['data' => $this->present($a)], 201);
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $a = $this->find($uid);
        $before = $this->present($a);
        $a = $this->announcements->update($a, $this->input($request) + ['publish_at' => $a->publish_at?->toIso8601String()]);

        // What was approved for sending is not what is there now: it goes back to draft until confirmed again.
        if ($a->status === \App\Enums\PlatformOwner\PlatformAnnouncementStatus::Scheduled) {
            $a->forceFill(['status' => PlatformAnnouncement::STATUS_DRAFT])->save();
        }
        $this->audit->record((int) $request->user()->id, 'owner_app.announcement_updated', 'announcement', $a->uid, 'Edited announcement "' . $a->title . '"',
            null, ['before' => $before, 'after' => $this->present($a)]);

        return response()->json(['data' => $this->present($a)]);
    }

    private function find(string $uid): PlatformAnnouncement
    {
        return PlatformAnnouncement::query()->where('uid', $uid)->first()
            ?? throw new OwnerAppException('not_found', 'That announcement does not exist.', 404);
    }

    private function input(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:5000'],
            'severity' => ['required', Rule::in(PlatformAnnouncement::SEVERITIES)],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => [Rule::in(PlatformAnnouncement::CHANNELS)],
            'audience' => ['required', 'array'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $data['audience'] = $this->audienceFrom($data['audience']);

        return $data;
    }

    /** The app names people by uid; the audience engine takes user ids. */
    private function audienceFrom(array $audience): array
    {
        if (($audience['kind'] ?? null) === 'users') {
            $refs = array_map('strval', array_slice((array) ($audience['refs'] ?? []), 0, 500));
            $audience['refs'] = User::query()->whereIn('uid', $refs)->pluck('id')->map(fn ($id) => (string) $id)->all();
        }

        return $audience;
    }

    private function present(PlatformAnnouncement $a): array
    {
        $audience = (array) $a->audience;

        if (($audience['kind'] ?? null) === 'users') {
            $audience['refs'] = User::query()->whereIn('id', (array) ($audience['refs'] ?? []))->pluck('uid')->all();
        }

        return [
            'uid' => $a->uid, 'title' => $a->title, 'body' => $a->body, 'severity' => $a->severity,
            'channels' => (array) $a->channels, 'audience' => $audience, 'status' => $a->effectiveStatus()->value,
            'publish_at' => $a->publish_at?->toIso8601String(), 'published_at' => $a->published_at?->toIso8601String(),
            'expires_at' => $a->expires_at?->toIso8601String(),
            'recipients_total' => $a->recipients_total, 'recipients_done' => $a->recipients_done,
        ];
    }
}
