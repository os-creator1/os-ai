<?php

namespace Tests\Feature\Grove\Support;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\User;
use App\Models\Workspace;

/** Stands in for the Google Business Profile project's catalogue: same three methods, same shapes. */
final class FakeGbpCatalog
{
    public static bool $enabled = true;

    /** @var list<array{string, array<string, mixed>}> */
    public static array $calls = [];

    /** Client uid that the catalogue refuses, to exercise partial failure. */
    public static ?string $refuse = null;

    public static function reset(): void
    {
        [self::$enabled, self::$calls, self::$refuse] = [true, [], null];
    }

    public static function enabled(): bool
    {
        return self::$enabled;
    }

    public function describe(): array
    {
        return array_map(fn (string $name): array => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object'], 'confirm' => $name !== 'gbp_unanswered_reviews'],
            ['gbp_prepare_posts', 'gbp_change_hours', 'gbp_unanswered_reviews', 'gbp_competitor_gaps', 'gbp_draft_service_descriptions']);
    }

    public function run(User $actor, Workspace $agency, string $name, array $arguments = []): array
    {
        self::$calls[] = [$name, $arguments];

        if (self::$refuse !== null && ($arguments['client'] ?? null) === self::$refuse) {
            throw new ExecutionRefused('Google would not accept that for this client.');
        }

        $clients = app(AgencySeoBoard::class)->businesses($agency);

        return match ($name) {
            'gbp_unanswered_reviews' => ['message' => '1 review is waiting.', 'clients' => [['client' => $clients[0]->uid, 'name' => $clients[0]->name, 'unanswered' => 1], ['client' => 'someone-elses', 'name' => 'Other', 'unanswered' => 9]]],
            default => ['message' => 'Done.', 'clients' => [['client' => $arguments['client'] ?? '', 'prepared' => true, 'note' => 'Waiting for approval']]],
        };
    }
}
