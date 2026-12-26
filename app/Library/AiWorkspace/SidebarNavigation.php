<?php

namespace App\Library\AiWorkspace;

use App\Library\Navigation\CustomerContext;
use App\Library\Navigation\CustomerMenuBuilder;
use App\Library\Navigation\CustomerShellComposer;
use App\Models\User;

/**
 * The design's sidebar, filled from the menu this person already has: the named entries first, everything
 * else under "More". Nothing is listed that the Classic sidebar would not offer.
 */
final class SidebarNavigation
{
    /** The design's order: menu key => [label, icon]. */
    private const PRIMARY = [
        'conversations' => ['Inbox', 'msg'], 'calendar' => ['Calendar', 'cal'], 'opportunities' => ['Pipeline', 'opp'],
        'contacts' => ['Contacts', 'users'], 'automations' => ['Automations', 'auto'], 'website' => ['Website', 'web'], 'seo' => ['SEO', 'seo'],
        'accounts' => ['Clients', 'users'], 'prospecting' => ['Outreach', 'send'],
    ];

    public function __construct(
        private readonly CustomerShellComposer $shell,
        private readonly CustomerMenuBuilder $menu,
    ) {
    }

    /** @return array{primary: array<int, array<string, mixed>>, more: array<int, array<string, mixed>>, settings: ?string} */
    public function for(CustomerContext $context, User $user): array
    {
        $entries = [];
        $settings = null;

        foreach ($this->menu->build($context, $user, $this->shell->currentMenuEntitlements($context)) as $item) {
            $url = $item->url ?? $item->children[0]->url ?? null;

            if ($item->header || $item->key === 'home' || $url === null) {
                continue;
            }

            if (str_contains($item->key, 'settings')) {
                $settings ??= $url;

                continue;
            }

            $entries[$item->key] = ['key' => $item->key, 'label' => $item->label, 'url' => $url];
        }

        $primary = [];

        foreach (self::PRIMARY as $key => [$label, $icon]) {
            if (isset($entries[$key])) {
                $primary[] = ['label' => $label, 'icon' => $icon] + $entries[$key];
                unset($entries[$key]);
            }
        }

        return ['primary' => $primary, 'more' => array_values($entries), 'settings' => $settings];
    }

    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];

        return mb_strtoupper(mb_substr($words[0], 0, 1) . (isset($words[1]) ? mb_substr($words[1], 0, 1) : ''));
    }
}
