<?php

namespace App\Library\AiWorkspace;

use App\Library\Navigation\CustomerContext;
use Illuminate\Support\Facades\Route;

/**
 * Where the browser talks to the AI for one Business. There is no AI backend here: these are
 * the existing Ask MotionGrove routes, and — when Session 1's Grove API is installed and
 * switched on — its routes under /grove (docs/ai/GROVE-AI-CONTRACT.md §5). Every one of them
 * re-authorizes the request itself; a URL here grants nothing.
 */
final class AssistantEndpoints
{
    private const GROVE_PREFIX = 'customer.workspaces.businesses.grove.';

    /** @return array<string, mixed>|null null outside a Business */
    public function forContext(CustomerContext $context): ?array
    {
        if (! $context->isBusinessFrame() || $context->selectedWorkspace === null
            || ! Route::has('customer.workspaces.businesses.home.assistant.show')) {
            return null;
        }

        $scoped = [$context->selectedWorkspace->uid, $context->selectedBusiness->uid];
        $route = fn (string $name, array $extra = []): string => route('customer.workspaces.businesses.home.assistant.' . $name, array_merge($scoped, $extra), false);

        return [
            'business' => $context->selectedBusiness->name,
            'show' => $route('show'),
            'conversations' => $route('conversations'),
            'message' => $route('message'),
            'approve' => $route('approve', ['__UID__']),
            'decline' => $route('decline', ['__UID__']),
            'delete' => $route('delete', ['__UID__']),
            'search' => $route('search'),
            'rename' => $route('rename', ['__UID__']),
            'grove' => $this->groveInstalled() && config('grove.api_enabled')
                ? preg_replace('#/home/assistant$#', '/grove', $route('show'))
                : null,
        ];
    }

    private function groveInstalled(): bool
    {
        foreach (Route::getRoutes()->getRoutesByName() as $name => $route) {
            if (str_starts_with($name, self::GROVE_PREFIX)) {
                return true;
            }
        }

        return false;
    }
}
