<?php

namespace App\Library\GuidedSetup\Connections;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Google\GoogleSeoConnector;
use App\Library\AgencySeo\Google\GoogleSeoError;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\Business\BusinessLocationManager;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\SessionManager;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * One connection, start to finish: remember where the person was, send them to MotionGrove's own authorization
 * screen (or Google's consent page for Search Console and Analytics), and when they come back look at what is
 * really connected. No credential ever passes through here, and nothing is assumed from the URL they return with.
 */
final class ConnectionFlow
{
    public const PENDING = 'guided_setup.return';

    private const MINUTES = 60;

    public function __construct(
        private readonly ConnectionGuide $guide,
        private readonly SessionManager $sessions,
        private readonly EventLog $events,
        private readonly GoogleSeoConnector $google,
        private readonly BusinessLocationManager $access,
    ) {
    }

    /** @return string where to send the person */
    public function start(User $actor, GuidedSetupSession $session, string $key): string
    {
        $card = $this->card($actor, $session, $key);

        if ($card['url'] === null || $card['status'] === 'connected') {
            throw new InvalidArgumentException($card['message']);
        }

        $url = $card['url'];

        if ($card['self_serve']) {
            try {
                $url = $this->google->begin($session->business, GoogleConnectionProduct::from($key), (int) $actor->id);
            } catch (ExecutionRefused $e) {
                throw new InvalidArgumentException($e->getMessage());
            }
        }

        session([self::PENDING => ['session' => $session->uid, 'key' => $key, 'user' => (int) $actor->id, 'expires' => now()->addMinutes(self::MINUTES)->getTimestamp()]]);
        $this->remember($session, $key, ['status' => 'started', 'attempts' => ($session->connections[$key]['attempts'] ?? 0) + 1, 'error' => null]);
        $this->events->record($session, 'connection_started', ['connection' => $key]);

        return $url;
    }

    /** @return ?array{session: string, key: string, user: int, expires: int} */
    public function pending(): ?array
    {
        $pending = session(self::PENDING);

        return is_array($pending) && $pending['user'] === (int) Auth::id() && $pending['expires'] >= now()->getTimestamp() ? $pending : null;
    }

    /** Look at what is really connected now and record how the attempt ended. */
    public function finish(User $actor, GuidedSetupSession $session): ?string
    {
        $pending = $this->pending();

        if ($pending === null || $pending['session'] !== $session->uid) {
            return null;
        }

        $key = $pending['key'];
        $card = $this->card($actor, $session, $key);
        $error = session('status') === 'error' ? mb_substr((string) session('message'), 0, 300) : ($session->connections[$key]['error'] ?? null);
        $outcome = match (true) {
            $card['status'] === 'connected' => 'connected',
            $error !== null => 'failed',
            $card['status'] === 'partial' => 'partial',
            default => 'not_finished',
        };

        session()->forget(self::PENDING);
        $this->remember($session, $key, ['status' => $outcome, 'error' => $outcome === 'failed' ? $error : null]);
        $this->events->record($session, 'connection_'.$outcome, ['connection' => $key]);

        if ($outcome === 'partial' && $card['self_serve']) {
            $this->loadProperties($actor, $session, $key);
        }

        $message = match ($outcome) {
            'connected' => "{$card['title']} is connected.",
            'failed' => "{$card['title']} didn't connect: {$error} You can try again.",
            'partial' => $card['self_serve'] ? "You're signed in to {$card['title']}. One more step: choose which one to use, under Connections." : "{$card['title']} is started but not finished. You can carry on where you left off.",
            default => "{$card['title']} wasn't connected. You can try again or leave it for later.",
        };
        $this->sessions->say($session, $message, 'connection_result', ['connection' => $key]);

        return $message;
    }

    public function skip(GuidedSetupSession $session, string $key): void
    {
        $this->assertKey($key);

        if (($this->pending()['key'] ?? null) === $key) {
            session()->forget(self::PENDING);
        }

        $this->remember($session, $key, ['status' => 'skipped', 'error' => null]);
        $this->events->record($session, 'connection_skipped', ['connection' => $key]);
    }

    /** @return bool whether this Google callback belongs to a setup this person started, and is theirs to complete */
    public function ownsGoogleCallback(Business $business, string $product): bool
    {
        $pending = $this->pending();

        if (! config('guided_setup.enabled') || $pending === null || $pending['key'] !== $product) {
            return false;
        }

        $session = GuidedSetupSession::query()->where('uid', $pending['session'])->first();

        return $session !== null && (int) $session->business_id === (int) $business->id && $this->access->canManage((int) Auth::id(), $business);
    }

    /** @param array{b: int, p: string, n: string, e: int} $state */
    public function completeGoogle(Request $request, Business $business, array $state): RedirectResponse
    {
        $pending = $this->pending();
        $session = GuidedSetupSession::query()->where('uid', $pending['session'])->firstOrFail();
        $error = null;

        if ($request->query('error') !== null) {
            // The person pressed Cancel on Google's screen: not an error to report.
            $request->query('error') === 'access_denied' || $error = 'Google access was not granted.';
        } else {
            try {
                $this->google->complete($business, $state, (string) $request->query('code'), (int) Auth::id());
            } catch (ExecutionRefused|GoogleSeoError $e) {
                $error = mb_substr($e->getMessage(), 0, 300);
            }
        }

        $this->remember($session, $pending['key'], ['error' => $error]);

        return redirect()->route('customer.guided-setup.connections.return', ['session' => $session->uid]);
    }

    public function loadProperties(User $actor, GuidedSetupSession $session, string $key): void
    {
        $card = $this->card($actor, $session, $key);

        if (! $card['self_serve'] || $card['status'] !== 'partial') {
            throw new InvalidArgumentException('There is nothing to choose for that connection.');
        }

        try {
            $list = array_slice($this->google->properties($session->business, GoogleConnectionProduct::from($key)), 0, 50);
            $this->remember($session, $key, ['properties' => $list, 'error' => null]);
        } catch (ExecutionRefused|GoogleSeoError $e) {
            $this->remember($session, $key, ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    public function chooseProperty(User $actor, GuidedSetupSession $session, string $key, string $property, GoogleSeoSync $sync): void
    {
        $card = $this->card($actor, $session, $key);

        if (! $card['self_serve'] || $card['status'] !== 'partial') {
            throw new InvalidArgumentException('There is nothing to choose for that connection.');
        }

        try {
            $this->google->select($session->business, GoogleConnectionProduct::from($key), $property, (int) $actor->id);
            $sync->sync($session->business);
        } catch (ExecutionRefused|GoogleSeoError $e) {
            throw new InvalidArgumentException($e->getMessage());
        }

        $this->remember($session, $key, ['status' => 'connected', 'properties' => [], 'error' => null]);
        $this->events->record($session, 'connection_connected', ['connection' => $key]);
        $this->sessions->say($session, "{$card['title']} is connected.", 'connection_result', ['connection' => $key]);
    }

    /** @return array<string, mixed> */
    private function card(User $actor, GuidedSetupSession $session, string $key): array
    {
        $this->assertKey($key);

        if ($session->business === null) {
            throw new InvalidArgumentException('Build your account first, then connect your services.');
        }

        return $this->guide->card($actor, $session, $key);
    }

    private function assertKey(string $key): void
    {
        abort_unless(isset(ConnectionGuide::CONNECTIONS[$key]), 404);
    }

    private function remember(GuidedSetupSession $session, string $key, array $values): void
    {
        $connections = $session->connections ?? [];
        $connections[$key] = array_merge($connections[$key] ?? [], $values, ['at' => now()->toIso8601String()]);
        $session->forceFill(['connections' => $connections, 'last_activity_at' => now()])->save();
    }
}
