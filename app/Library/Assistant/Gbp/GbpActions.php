<?php

namespace App\Library\Assistant\Gbp;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\Assistant\AssistantActionRefused;
use App\Models\User;
use App\Models\Workspace;

/**
 * The one door from Grove to the Google Business Profile project's action catalogue (`grove.gbp_catalog`, by default
 * `App\Library\GbpAutopilot\Actions\Catalog`). That project owns eligibility and execution; Grove adds discovery,
 * preview, approval and per-client reporting around it. Absent or switched off, nothing Google-shaped is offered.
 */
final class GbpActions
{
    public function available(): bool
    {
        $class = (string) config('grove.gbp_catalog');

        return $class !== '' && class_exists($class) && $class::enabled();
    }

    public function has(string $name): bool
    {
        return $this->available() && in_array($name, array_column(app((string) config('grove.gbp_catalog'))->describe(), 'name'), true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> {message, clients?}
     */
    public function run(User $actor, Workspace $agency, string $name, array $arguments = []): array
    {
        if (! $this->has($name)) {
            throw new AssistantActionRefused('gbp_unavailable', 'Google Business Profile actions are not available here.');
        }

        try {
            return app((string) config('grove.gbp_catalog'))->run($actor, $agency, $name, $arguments);
        } catch (ExecutionRefused $e) {
            throw new AssistantActionRefused('gbp_refused', $e->getMessage());
        }
    }
}
