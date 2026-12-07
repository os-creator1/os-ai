<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Contacts\ContactDirectory;
use App\Library\Crm\CrmLocationScope;
use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Mobile\MobileNotificationPreferences;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The phone's activity centre: a READ MODEL over records that already exist (failed texts, new bookings, new contacts,
 * successful payments, automation steps). Nothing new is written about the activity itself; only this person's read state and
 * their per-Business notification preferences are stored. Every source is scoped to the Business, and the sources that carry a
 * Location are narrowed to the Locations this person may reach, the same rule as the inbox and the calendar.
 */
class MobileActivityController extends MobileController
{
    private const PER_SOURCE = 40;
    private const PAGE = 40;
    private const CATEGORIES = ['automations', 'bookings', 'payments', 'leads', 'failures'];

    public function index(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        [, $business] = $resolved;
        $userId = (int) $this->actor($request)->id;
        $category = in_array($request->query('category'), self::CATEGORIES, true) ? (string) $request->query('category') : null;
        $since = CarbonImmutable::now()->subDays(30);

        $items = collect();
        foreach (self::CATEGORIES as $cat) {
            if ($category === null || $category === $cat) {
                $items = $items->merge($this->{'source' . ucfirst($cat)}($business, $userId, $since));
            }
        }

        $reads = DB::table('mobile_activity_reads')->where('user_id', $userId)->where('business_id', $business->id)->get(['item_key', 'read_at']);
        $cutoff = $reads->whereNull('item_key')->first()?->read_at;
        $opened = array_flip($reads->whereNotNull('item_key')->pluck('item_key')->all());

        $sorted = $items->sortByDesc('ts')->values()->take(self::PAGE)->map(function (array $i) use ($cutoff, $opened) {
            $i['unread'] = ! isset($opened[$i['key']]) && ($cutoff === null || $i['ts'] > CarbonImmutable::parse($cutoff)->getTimestamp());
            $i['at'] = CarbonImmutable::createFromTimestamp($i['ts'])->toIso8601String();
            unset($i['ts']);

            return $i;
        })->values();

        return response()->json(['data' => $sorted, 'meta' => ['unread' => $sorted->where('unread', true)->count()]])->header('Cache-Control', 'no-store');
    }

    public function read(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        $userId = (int) $this->actor($request)->id;
        $key = $request->input('key');

        if ($request->boolean('all')) {
            DB::table('mobile_activity_reads')->updateOrInsert(['user_id' => $userId, 'business_id' => $resolved[1]->id, 'item_key' => null], ['read_at' => now()]);
            // MySQL treats NULL item_key rows as distinct in the unique index, so keep exactly one cut-off row.
            $ids = DB::table('mobile_activity_reads')->where('user_id', $userId)->where('business_id', $resolved[1]->id)->whereNull('item_key')->orderByDesc('id')->pluck('id');
            if ($ids->count() > 1) {
                DB::table('mobile_activity_reads')->whereIn('id', $ids->slice(1))->delete();
            }
        } elseif (is_string($key) && preg_match('/^[a-z]+:[0-9a-f-]{1,40}$/', $key) === 1) {
            DB::table('mobile_activity_reads')->updateOrInsert(['user_id' => $userId, 'business_id' => $resolved[1]->id, 'item_key' => $key], ['read_at' => now()]);
        } else {
            return $this->fail('validation_failed', 'Nothing to mark read.', 422);
        }

        return response()->json(['data' => ['ok' => true]])->header('Cache-Control', 'no-store');
    }

    public function preferences(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        $prefs = app(MobileNotificationPreferences::class);
        $userId = (int) $this->actor($request)->id;

        if ($request->isMethod('put')) {
            $data = $prefs->update($userId, (int) $resolved[1]->id, (array) $request->input('preferences', []));
        } else {
            $data = $prefs->for($userId, (int) $resolved[1]->id);
        }

        return response()->json(['data' => ['preferences' => $data]])->header('Cache-Control', 'no-store');
    }

    /** @return Collection<int, array<string, mixed>> */
    private function sourceFailures(Business $business, int $userId, CarbonImmutable $since): Collection
    {
        $q = DB::table('chat_box_messages as m')->join('chat_boxes as b', 'b.id', '=', 'm.box_id')
            ->where('b.business_id', $business->id)->whereIn('m.send_status', ['failed', 'delivery_failed'])->where('m.created_at', '>=', $since)
            ->orderByDesc('m.id')->limit(self::PER_SOURCE);
        $this->restrictLocation($q, $business, $userId, 'b.location_id');

        return $q->get(['m.id', 'm.created_at', 'b.uid as box_uid', 'b.to'])->map(fn ($r) => [
            'key' => 'failure:' . $r->id, 'category' => 'failures', 'icon' => 'alert-circle', 'title' => 'Text failed to send',
            'subtitle' => 'to +' . ltrim((string) $r->to, '+') . ' · Tap to see why',
            'target' => ['type' => 'conversation', 'uid' => $r->box_uid], 'ts' => CarbonImmutable::parse($r->created_at)->getTimestamp(),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function sourceBookings(Business $business, int $userId, CarbonImmutable $since): Collection
    {
        $q = DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id)->where('a.created_at', '>=', $since)->orderByDesc('a.id')->limit(self::PER_SOURCE);
        $ids = app(LocationAccessGuard::class)->accessibleLocationIdsForBusiness($userId, $business);
        $q->whereIn('a.business_location_id', $ids === [] ? [0] : $ids);
        $rows = $q->get(['a.id', 'a.uid', 'a.contact_id', 'a.start_at', 'a.created_at', 'l.uid as location_uid']);
        $names = app(ContactDirectory::class)->summaries($business, $rows->pluck('contact_id')->filter()->unique()->values()->all(), $userId);

        return $rows->map(fn ($r) => [
            'key' => 'booking:' . $r->id, 'category' => 'bookings', 'icon' => 'calendar', 'title' => 'New booking',
            'subtitle' => trim(($names[$r->contact_id]['name'] ?? 'A customer') . ' · ' . CarbonImmutable::parse($r->start_at)->format('M j, g:i A')),
            'target' => ['type' => 'appointment', 'uid' => $r->uid, 'location_uid' => $r->location_uid], 'ts' => CarbonImmutable::parse($r->created_at)->getTimestamp(),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function sourcePayments(Business $business, int $userId, CarbonImmutable $since): Collection
    {
        return DB::table('business_document_payments')->where('business_id', $business->id)->where('status', 'succeeded')->where('succeeded_at', '>=', $since)
            ->orderByDesc('id')->limit(self::PER_SOURCE)->get(['id', 'amount_minor', 'currency_code', 'succeeded_at'])->map(fn ($r) => [
                'key' => 'payment:' . $r->id, 'category' => 'payments', 'icon' => 'dollar-sign',
                'title' => 'Payment received · ' . $this->money((int) $r->amount_minor, (string) $r->currency_code), 'subtitle' => 'Deposit or invoice payment',
                'target' => null, 'ts' => CarbonImmutable::parse($r->succeeded_at)->getTimestamp(),
            ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function sourceLeads(Business $business, int $userId, CarbonImmutable $since): Collection
    {
        $q = DB::table('contacts')->where('business_id', $business->id)->where('created_at', '>=', $since)->orderByDesc('id')->limit(self::PER_SOURCE);
        app(CrmLocationScope::class)->restrict($q, $business, $userId, 'contacts.location_id');
        $rows = $q->get(['id', 'uid', 'created_at']);
        $names = app(ContactDirectory::class)->summaries($business, $rows->pluck('id')->all(), $userId);

        return $rows->map(fn ($r) => [
            'key' => 'lead:' . $r->id, 'category' => 'leads', 'icon' => 'user-plus', 'title' => 'New lead',
            'subtitle' => $names[$r->id]['name'] ?? ('+' . ltrim((string) ($names[$r->id]['phone'] ?? ''), '+')),
            'target' => ['type' => 'contact', 'uid' => $r->uid], 'ts' => CarbonImmutable::parse($r->created_at)->getTimestamp(),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function sourceAutomations(Business $business, int $userId, CarbonImmutable $since): Collection
    {
        return DB::table('automation_step_runs')->where('business_id', $business->id)->where('status', 'succeeded')->whereNotNull('safe_result_summary')
            ->where('completed_at', '>=', $since)->orderByDesc('id')->limit(self::PER_SOURCE)->get(['id', 'safe_result_summary', 'completed_at'])->map(fn ($r) => [
                'key' => 'automation:' . $r->id, 'category' => 'automations', 'icon' => 'zap', 'title' => (string) $r->safe_result_summary, 'subtitle' => 'Automation',
                'target' => null, 'ts' => CarbonImmutable::parse($r->completed_at)->getTimestamp(),
            ]);
    }

    private function restrictLocation($query, Business $business, int $userId, string $column): void
    {
        app(CrmLocationScope::class)->restrict($query, $business, $userId, $column);
    }

    private function money(int $minor, string $currency): string
    {
        return ($currency === 'USD' ? '$' : $currency . ' ') . number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
    }
}
