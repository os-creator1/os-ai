<?php

namespace App\Http\Controllers\Mobile;

use App\Models\MobileDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Push-token registration for the CURRENT device only (the one bound to the presented token). The token is
 * stored server-side to address pushes later; it is never returned. No push is sent in Phase 1.
 */
class MobileDeviceController extends MobileController
{
    public function register(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'push_provider' => ['required', 'in:expo,fcm,apns'],
            'push_token' => ['required', 'string', 'min:16', 'max:512'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', $v->errors()->first(), 422);
        }

        $device = $this->current($request);

        if ($device === null) {
            return $this->fail('unauthenticated', 'Sign in again.', 401);
        }

        $token = (string) $request->input('push_token');
        $hash = hash('sha256', $token);

        // A push token belongs to one install: if another account's row held it (shared phone), that row loses it.
        MobileDevice::query()->where('push_token_hash', $hash)->whereKeyNot($device->id)
            ->update(['push_token' => null, 'push_token_hash' => null, 'push_provider' => null]);

        $device->forceFill([
            'push_provider' => $request->input('push_provider'),
            'push_token' => $token,
            'push_token_hash' => $hash,
            'app_version' => $request->input('app_version', $device->app_version),
            'last_seen_at' => now(),
        ])->save();

        return response()->json(['data' => ['device_uid' => $device->uid, 'push_registered' => true]]);
    }

    /**
     * Native call registration: the OS wake-up address for THIS phone (iOS PushKit VoIP token, Android FCM token). Only the device bound
     * to the presented session can set it, and a token belongs to one install: any other session's row that held it loses it.
     */
    public function registerCalls(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'provider' => ['required', 'in:apns_voip,fcm'],
            'token' => ['required', 'string', 'min:16', 'max:512', 'regex:/^[A-Za-z0-9:_\-\.]+$/'],
            'environment' => ['sometimes', 'nullable', 'in:debug,production'],
            'business_uid' => ['required', 'string', 'max:64'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', $v->errors()->first(), 422);
        }

        $device = $this->current($request);

        if ($device === null) {
            return $this->fail('unauthenticated', 'Sign in again.', 401);
        }

        // The provider must match the phone: an iPhone cannot register an FCM token and an Android phone cannot register a VoIP token.
        if (($request->input('provider') === 'apns_voip') !== ($device->platform === 'ios')) {
            return $this->fail('validation_failed', 'This push provider does not match the device.', 422);
        }

        // The address may only be tied to a Business this person may take calls for (the same checks inbound routing makes at ring time).
        $business = \App\Models\Business::query()->where('uid', (string) $request->input('business_uid'))->first();
        $actor = $this->actor($request);
        if ($business === null || ! app(\App\Library\Voice\CallingAuthority::class)->mayCall($actor, $business)
            || ! app(\App\Library\Workspace\BusinessRouteAccess::class)->actorMayUseBusiness($actor, $business)) {
            return $this->fail('forbidden', 'Calling is not available for this Business.', 403);
        }

        $token = (string) $request->input('token');
        $hash = hash('sha256', $token);

        MobileDevice::query()->where('voip_token_hash', $hash)->whereKeyNot($device->id)
            ->update(['voip_token' => null, 'voip_token_hash' => null, 'voip_provider' => null, 'voip_environment' => null, 'voip_business_uid' => null, 'voip_registered_at' => null]);

        $device->forceFill([
            'voip_provider' => $request->input('provider'), 'voip_token' => $token, 'voip_token_hash' => $hash,
            'voip_environment' => $request->input('environment'), 'voip_business_uid' => (string) $request->input('business_uid'), 'voip_registered_at' => now(), 'last_seen_at' => now(),
        ])->save();

        return response()->json(['data' => ['device_uid' => $device->uid, 'calls_registered' => true]]);
    }

    public function unregisterCalls(Request $request): JsonResponse
    {
        $this->current($request)?->forceFill(['voip_provider' => null, 'voip_token' => null, 'voip_token_hash' => null, 'voip_environment' => null, 'voip_business_uid' => null, 'voip_registered_at' => null])->save();

        return response()->json(['data' => ['calls_registered' => false]]);
    }

    public function unregister(Request $request): JsonResponse
    {
        $device = $this->current($request);
        $device?->forceFill(['push_provider' => null, 'push_token' => null, 'push_token_hash' => null])->save();

        return response()->json(['data' => ['push_registered' => false]]);
    }

    private function current(Request $request): ?MobileDevice
    {
        return MobileDevice::query()
            ->where('personal_access_token_id', $this->actor($request)->currentAccessToken()->id)
            ->where('user_id', $this->actor($request)->id)->first();
    }
}
