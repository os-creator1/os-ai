<?php

namespace App\Library\AiWorkspace;

use App\Library\Dashboard\AgencyClientPortfolio;
use App\Library\Dashboard\DashboardLinkGate;
use App\Library\Dashboard\Home\HomeBookingReader;
use App\Library\Navigation\ContextSwitcherPresenter;
use App\Library\Navigation\CustomerContext;
use App\Library\Navigation\CustomerMenuBuilder;
use App\Library\Navigation\CustomerShellComposer;
use App\Library\Navigation\MenuEntitlements;
use App\Library\Navigation\MenuItem;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Everything the command bar may offer THIS actor, in this request's context. It invents no
 * destination and no permission rule: pages are the sidebar's own entries, settings are the
 * Settings hub's own cards, businesses are the context switcher's own options, and every
 * "create" passes DashboardLinkGate. No model is called, and nothing is written.
 */
final class CommandRegistry
{
    /** id => [label, route, permissions, feature, search words] */
    private const CREATE = [
        'contact' => ['New contact', 'customer.workspaces.businesses.people.add', ['create_contact'], null, 'add customer lead person'],
        'opportunity' => ['New opportunity', 'customer.workspaces.businesses.crm.opportunities.create', ['update_contact'], 'crm', 'add deal pipeline'],
        'message' => ['New text message', 'customer.workspaces.businesses.conversations.new', ['chat_box'], 'conversations', 'sms send conversation'],
        'automation' => ['New automation', 'customer.workspaces.businesses.automations.workflows.create', ['automations'], 'automations', 'workflow'],
        'newsletter' => ['New newsletter', 'customer.workspaces.businesses.newsletters.create', ['automations'], 'automations', 'email campaign'],
        'form' => ['New form', 'customer.workspaces.businesses.forms.create', ['forms'], 'forms', 'lead capture'],
        'package' => ['New package or product', 'customer.workspaces.businesses.catalog.create', ['packages_products'], 'packages_products', 'price service offer'],
    ];

    public function __construct(
        private readonly CustomerShellComposer $shell,
        private readonly CustomerMenuBuilder $menu,
        private readonly ContextSwitcherPresenter $switcher,
        private readonly DashboardLinkGate $links,
        private readonly HomeBookingReader $booking,
        private readonly AssistantEndpoints $assistant,
    ) {
    }

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $context = $this->shell->currentContext($user);
        $entitlements = $this->shell->currentMenuEntitlements($context);

        $commands = array_merge(
            $this->pages($this->menu->build($context, $user, $entitlements)),
            $this->create($context, $user, $entitlements),
            $this->settings($context, $user, $entitlements),
            $this->switching($context),
            $this->clients($context, $user),
        );

        $business = $context->isBusinessFrame() && $context->selectedWorkspace !== null
            ? [$context->selectedWorkspace->uid, $context->selectedBusiness->uid]
            : null;

        return [
            // Recent commands are kept in the browser per person AND per place, so one Business's never show in another.
            'scope' => self::scope($user, $business[1] ?? null),
            'commands' => $this->unique($commands),
            'search' => $business !== null && Route::has('customer.workspaces.businesses.search')
                ? route('customer.workspaces.businesses.search', $business, false)
                : null,
            'assistant' => $this->assistant->forContext($context),
        ];
    }

    public static function scope(User $user, ?string $businessUid): string
    {
        return sha1($user->uid . '|' . ($businessUid ?? 'account'));
    }

    /**
     * @param  array<int, MenuItem>  $items
     * @return array<int, array<string, mixed>>
     */
    private function pages(array $items, string $parent = ''): array
    {
        $out = [];

        foreach ($items as $item) {
            if ($item->header) {
                continue;
            }

            $label = $parent === '' ? $item->label : $parent . ': ' . $item->label;

            if ($item->url !== null || $item->isPost()) {
                $out[] = $this->command('page:' . $item->key, 'Go to', $label, $item->url, $item->post);
            }

            $out = array_merge($out, $this->pages($item->children, $item->label));
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function create(CustomerContext $context, User $user, MenuEntitlements $entitlements): array
    {
        if (! $context->isBusinessFrame() || $context->selectedWorkspace === null) {
            return [];
        }

        $scoped = [$context->selectedWorkspace->uid, $context->selectedBusiness->uid];
        $out = [];

        foreach (self::CREATE as $key => [$label, $route, $permissions, $feature, $words]) {
            $url = $this->links->url($context, $user, $entitlements, $route, $scoped, $permissions, $feature);

            if ($url !== null) {
                $out[] = $this->command('create:' . $key, 'Create', $label, $url, [], $words);
            }
        }

        // An appointment is made at a Location: offered only when this actor can reach one.
        if ($entitlements->allows('calendar') && Gate::forUser($user)->allows('access_backend')) {
            try {
                $business = Business::query()->whereKey($context->selectedBusiness->id)->first();
                $location = $business === null ? null : ($this->booking->summary($business, (int) $user->id)['firstLocationUid'] ?? null);
                $url = $this->links->url($context, $user, $entitlements, 'customer.workspaces.businesses.calendar.appointments.create', array_merge($scoped, [$location]), ['access_backend'], 'calendar');

                if ($url !== null) {
                    $out[] = $this->command('create:appointment', 'Create', 'New appointment', $url, [], 'booking schedule meeting');
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function settings(CustomerContext $context, User $user, MenuEntitlements $entitlements): array
    {
        $sections = [];

        if ($context->isBusinessFrame()) {
            $sections = $this->menu->settingsSections($context, $user, $entitlements);
        }

        $account = $context->frameWorkspace();

        if ($account !== null && $context->hasAgencyShell()) {
            $sections = array_merge($sections, $this->menu->settingsSections($context, $user, $entitlements, $account));
        }

        $out = [];

        foreach ($sections as $section) {
            foreach ($section['items'] as $item) {
                if ($item->url !== null) {
                    $out[] = $this->command('setting:' . $item->key, 'Settings', $item->label, $item->url, [], $section['title']);
                }
            }
        }

        return $out;
    }

    /** Switching posts to the switcher's own server-authorized actions; the current place is not listed. */
    private function switching(CustomerContext $context): array
    {
        if ($context->isViewingAsClient()) {
            return [];
        }

        $view = $this->switcher->present($context);
        $out = [];

        foreach (['business' => $view->businesses, 'account' => $view->accounts] as $kind => $options) {
            foreach ($options as $option) {
                if (! $option->isActionable()) {
                    continue;
                }

                $fields = ['workspace' => $option->workspaceUid];

                if ($option->businessUid !== null) {
                    $fields['business'] = $option->businessUid;
                }

                $out[] = $this->command('switch:' . $kind . ':' . ($option->businessUid ?? $option->workspaceUid), 'Switch', 'Switch to ' . $option->name, null, ['url' => $option->switchUrl, 'fields' => $fields], (string) $option->subtitle);
            }
        }

        return $out;
    }

    /** An Agency's own clients: opening one is Agency "view as", which re-authorizes the request itself. */
    private function clients(CustomerContext $context, User $user): array
    {
        $frame = $context->frameWorkspace();

        if ($frame === null || $context->isViewingAsClient() || ! $context->hasAgencyShell() || ! Route::has('customer.workspaces.clients.view-as')) {
            return [];
        }

        $agency = Workspace::query()->find($frame->id);

        if ($agency === null || ! app(AgencyClientRelationshipManager::class)->actorHasAgencyAuthority((int) $user->id, $agency)) {
            return [];
        }

        $out = [];

        foreach (app(AgencyClientPortfolio::class)->activeClientsFor((int) $agency->id) as $client) {
            if ($client->isSelectable()) {
                $out[] = $this->command('client:' . $client->uid, 'Clients', 'Open client ' . $client->name, null, ['url' => route('customer.workspaces.clients.view-as', [$agency->uid, $client->workspaceUid], false), 'fields' => []], $client->workspaceName);
            }
        }

        return $out;
    }

    /** @param  array{url?: string, fields?: array<string, string>}  $post */
    private function command(string $id, string $group, string $label, ?string $url, array $post = [], string $words = ''): array
    {
        return ['id' => $id, 'group' => $group, 'label' => $label, 'url' => $post === [] ? $url : null, 'post' => $post === [] ? null : $post, 'words' => $words];
    }

    /** @return array<int, array<string, mixed>> */
    private function unique(array $commands): array
    {
        return array_values(collect($commands)->unique('id')->all());
    }
}
