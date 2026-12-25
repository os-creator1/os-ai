<?php

namespace App\Library\Assistant\Memory;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Rollout\Rollout;
use App\Library\Assistant\Redactor;
use App\Models\AssistantMemory;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Short facts and preferences the customer asked to be remembered. Scoped to one Business; "personal" entries are
 * visible only to their author. Everything is redacted before it is stored, listable, correctable and deletable, and
 * reaches a model only as quoted data.
 */
final class BusinessMemory
{
    public const MAX_PER_SCOPE = 50;

    public const PROMPT_LIMIT = 10;

    public function enabled(): bool
    {
        return (bool) config('grove.memory_enabled');
    }

    /** Saving and using memories also follow the workspace's rollout and the emergency stop. */
    public function active(AssistantContext $context): bool
    {
        return $this->enabled() && app(Rollout::class)->allows('remember', 'memory', true, (int) $context->workspace->id);
    }

    /** @return Collection<int, AssistantMemory> what this person may see */
    public function visible(AssistantContext $context): Collection
    {
        return AssistantMemory::query()
            ->where('business_id', $context->business->id)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $context->user->id))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(2 * self::MAX_PER_SCOPE)
            ->get();
    }

    public function add(AssistantContext $context, string $content, bool $personal, string $source): AssistantMemory
    {
        $content = $this->clean($content);
        $userId = $personal ? (int) $context->user->id : null;
        $count = AssistantMemory::query()->where('business_id', $context->business->id)
            ->when($userId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $userId))->count();

        if ($count >= self::MAX_PER_SCOPE) {
            throw new AssistantActionRefused('memory_full', 'Memory is full. Delete something you no longer need first.');
        }

        return AssistantMemory::query()->create([
            'uid' => (string) Str::uuid(),
            'business_id' => $context->business->id,
            'user_id' => $userId,
            'created_by_user_id' => $context->user->id,
            'kind' => $personal ? 'preference' : 'business_fact',
            'content' => $content,
            'source' => $source,
        ]);
    }

    public function find(AssistantContext $context, string $uid): ?AssistantMemory
    {
        return $this->visible($context)->firstWhere('uid', $uid);
    }

    public function update(AssistantMemory $memory, string $content): AssistantMemory
    {
        $memory->update(['content' => $this->clean($content)]);

        return $memory;
    }

    /** Lines for the model: quoted data, newest first, bounded. */
    public function forPrompt(AssistantContext $context): array
    {
        if (! $this->active($context)) {
            return [];
        }

        return $this->visible($context)->take(self::PROMPT_LIMIT)->map(fn (AssistantMemory $m): string => Str::limit($m->content, 160))->values()->all();
    }

    public function clean(string $content): string
    {
        $content = trim(Redactor::text(strip_tags($content)));

        if ($content === '') {
            throw new AssistantActionRefused('memory_empty', 'There is nothing to remember in that.');
        }

        return Str::limit($content, 480, '');
    }
}
