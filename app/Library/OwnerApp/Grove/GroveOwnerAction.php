<?php

namespace App\Library\OwnerApp\Grove;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\Owner\OwnerAction;
use App\Library\OwnerApp\Actions\OwnerActionCatalog;
use App\Library\OwnerApp\OwnerAppException;
use App\Models\User;

/**
 * One Owner app action, offered to Grove's owner registry (PR #890 contract §10). It adds no rule of its own: preview,
 * staleness, the change and its audit are the Owner app's. Execution is refused outside an Owner app request whose
 * device has just re-entered the password, so registering it gives no other caller a way to skip that.
 *
 * Loaded only when Grove's interface exists (see AppServiceProvider).
 */
class GroveOwnerAction implements OwnerAction
{
    public function __construct(private readonly string $actionKey)
    {
    }

    public function key(): string
    {
        return $this->actionKey;
    }

    public function description(): string
    {
        return app(OwnerActionCatalog::class)->action($this->actionKey)->description();
    }

    public function rules(): array
    {
        return app(OwnerActionCatalog::class)->action($this->actionKey)->rules();
    }

    public function preview(User $actor, array $args): array
    {
        $preview = $this->plan($actor, $args);

        return ['title' => $preview['title'], 'lines' => $preview['lines'], 'effects' => $preview['warnings'], 'resolved' => $args];
    }

    public function fingerprint(User $actor, array $resolved): string
    {
        try {
            return $this->plan($actor, $resolved)['fingerprint'];
        } catch (AssistantActionRefused) {
            // No longer possible at all: never equal to a stored fingerprint, so the proposal goes stale.
            return 'refused';
        }
    }

    public function execute(User $actor, array $resolved): array
    {
        $device = request()->attributes->get('owner_device');
        $sensitive = app(OwnerActionCatalog::class)->action($this->actionKey)->sensitive();

        if ($device === null || (int) $device->user_id !== (int) $actor->id
            || ($sensitive && ($device->step_up_until === null || $device->step_up_until->isPast()))) {
            throw new AssistantActionRefused('step_up_required', 'Confirm this in the Owner app with your password.');
        }

        try {
            return ['message' => app(OwnerActionCatalog::class)->runner()->apply($actor, $this->actionKey, $resolved)];
        } catch (OwnerAppException $e) {
            throw new AssistantActionRefused($e->errorCode, $e->getMessage());
        }
    }

    private function plan(User $actor, array $args): array
    {
        try {
            return app(OwnerActionCatalog::class)->runner()->preview($actor, $this->actionKey, $args);
        } catch (OwnerAppException $e) {
            throw new AssistantActionRefused($e->errorCode, $e->getMessage());
        }
    }
}
