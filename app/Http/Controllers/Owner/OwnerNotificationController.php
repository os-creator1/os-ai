<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Library\Mobile\Push\MobilePushSender;
use App\Library\OwnerApp\Notifications\OwnerNotificationSettings;
use App\Library\OwnerApp\OwnerAppException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** History, preferences and this phone's push address. */
class OwnerNotificationController extends Controller
{
    public function __construct(private readonly OwnerNotificationSettings $settings)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $page = DB::table('owner_notifications')->orderByDesc('id')->simplePaginate(30);

        return response()->json(['data' => [
            'items' => collect($page->items())->map(fn ($n) => [
                'uid' => $n->uid, 'type' => $n->type, 'title' => $n->title, 'detail' => $n->detail, 'account_uid' => $n->account_uid,
                'at' => \Carbon\CarbonImmutable::parse($n->occurred_at)->toIso8601String(), 'read' => $n->read_at !== null,
            ]),
            'unread' => DB::table('owner_notifications')->whereNull('read_at')->count(),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
        ]]);
    }

    public function read(): JsonResponse
    {
        DB::table('owner_notifications')->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['unread' => 0]]);
    }

    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request)]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'types' => ['sometimes', 'array'],
            'types.*' => ['boolean'],
            'quiet_start' => ['sometimes', 'nullable', 'date_format:H:i', 'required_with:quiet_end'],
            'quiet_end' => ['sometimes', 'nullable', 'date_format:H:i', 'required_with:quiet_start'],
            'timezone' => ['sometimes', 'timezone'],
            'trial_days' => ['sometimes', 'integer', 'between:1,30'],
            'ssl_days' => ['sometimes', 'integer', 'between:1,60'],
            'spend_floor_usd' => ['sometimes', 'numeric', 'between:0,100000'],
        ]);
        $this->settings->save($data);

        return response()->json(['data' => $this->present($request)]);
    }

    /** Only the signed-in device can set, or clear, its own push address. */
    public function pushToken(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['present', 'nullable', 'string', 'max:200']]);

        if ($data['token'] !== null && ! MobilePushSender::validToken($data['token'])) {
            throw new OwnerAppException('refused', 'That is not a push token.');
        }

        $device = $request->attributes->get('owner_device');

        // A phone has one address; it cannot stay attached to an earlier enrollment as well.
        if ($data['token'] !== null) {
            DB::table('owner_app_devices')->where('push_token', $data['token'])->where('id', '!=', $device->id)->update(['push_token' => null]);
        }

        $device->forceFill(['push_token' => $data['token']])->save();

        return response()->json(['data' => ['registered' => $data['token'] !== null]]);
    }

    private function present(Request $request): array
    {
        return $this->settings->get() + [
            'labels' => array_map(fn (array $t) => $t[0], OwnerNotificationSettings::TYPES),
            'push' => [
                'server' => (bool) config('owner.push_enabled') && (bool) config('mobile.push.enabled'),
                'this_phone' => $request->attributes->get('owner_device')->push_token !== null,
            ],
            'checks' => ['website_downtime' => (bool) config('owner.uptime_probe_enabled'), 'ssl_expiry' => (bool) config('owner.ssl_probe_enabled')],
        ];
    }
}
