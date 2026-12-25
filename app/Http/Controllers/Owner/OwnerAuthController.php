<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Library\OwnerApp\Auth\OwnerSessions;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\OwnerApp\OwnerDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerAuthController extends Controller
{
    public function __construct(private readonly OwnerSessions $sessions)
    {
    }

    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:20'],
            'device.installation_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_\-:.]+$/'],
            'device.platform' => ['required', 'in:android,ios'],
            'device.name' => ['nullable', 'string', 'max:120'],
            'device.app_version' => ['nullable', 'string', 'max:32'],
        ]);

        return response()->json(['data' => $this->sessions->enroll($data['email'], $data['password'], $data['code'], $data['device'], $request->ip())]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['refresh_token' => ['required', 'string', 'max:100']]);

        return response()->json(['data' => $this->sessions->refresh($data['refresh_token'], $request->ip())]);
    }

    public function stepUp(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:200']]);
        $device = $this->sessions->stepUp($this->device($request), $data['password']);

        return response()->json(['data' => ['step_up_until' => $device->step_up_until->toIso8601String()]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->sessions->revokeDevice($this->device($request), 'signed_out', (int) $request->user()->id);

        return response()->json(['data' => ['signed_out' => true]]);
    }

    public function devices(Request $request): JsonResponse
    {
        $current = $this->device($request)->id;

        return response()->json(['data' => OwnerDevice::query()->where('user_id', $request->user()->id)->orderByDesc('id')->limit(20)->get()
            ->map(fn (OwnerDevice $d) => [
                'uid' => $d->uid, 'name' => $d->name, 'platform' => $d->platform, 'app_version' => $d->app_version,
                'current' => $d->id === $current, 'enrolled_at' => $d->created_at?->toIso8601String(),
                'last_seen_at' => $d->last_seen_at?->toIso8601String(), 'expires_at' => $d->absolute_expires_at->toIso8601String(),
                'revoked_at' => $d->revoked_at?->toIso8601String(), 'revoked_reason' => $d->revoked_reason,
            ])]);
    }

    public function revoke(Request $request, string $uid): JsonResponse
    {
        $device = OwnerDevice::query()->where('user_id', $request->user()->id)->where('uid', $uid)->first()
            ?? throw new OwnerAppException('not_found', 'No such device.', 404);
        $this->sessions->revokeDevice($device, 'revoked_from_app', (int) $request->user()->id);

        return response()->json(['data' => ['revoked' => true]]);
    }

    private function device(Request $request): OwnerDevice
    {
        return $request->attributes->get('owner_device');
    }
}
