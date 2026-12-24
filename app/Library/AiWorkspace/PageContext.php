<?php

namespace App\Library\AiWorkspace;

use Illuminate\Http\Request;

/**
 * What the page being viewed is about, for "Ask Grove". It is read from the route that just
 * RENDERED — so the module's own authorization has already passed for this record — and from the
 * page's own title, which the person can already see. No record is loaded here and nothing more
 * about it is passed on. The type and uid are a hint: whatever serves the AI must authorize them again.
 */
final class PageContext
{
    /** route name prefix => [type, route parameter of the record, button label, suggested question] */
    private const PAGES = [
        'customer.workspaces.businesses.people.show' => ['contact', 'contactUid', 'this contact', 'Summarize this customer'],
        'customer.workspaces.businesses.contacts.show' => ['contact', 'contact', 'this contact', 'Summarize this customer'],
        'customer.workspaces.businesses.crm.opportunities.show' => ['opportunity', 'opportunityUid', 'this opportunity', 'Prepare a follow-up'],
        'customer.workspaces.businesses.automations.workflows.show' => ['automation', 'workflowUid', 'this automation', "Explain why this automation isn't working"],
        'customer.workspaces.businesses.automations.show' => ['automation', 'automationUid', 'this automation', "Explain why this automation isn't working"],
        'customer.workspaces.businesses.website.pages.edit' => ['website_page', 'pageUid', 'this page', 'Suggest improvements to this page'],
        'customer.workspaces.businesses.analytics.' => ['report', null, 'this report', 'Explain the biggest decline in this report'],
    ];

    /** @return array{type: string, uid: ?string, label: ?string, button: string, prompt: string}|null */
    public static function fromRequest(Request $request, string $title): ?array
    {
        $name = (string) $request->route()?->getName();

        foreach (self::PAGES as $prefix => [$type, $parameter, $button, $prompt]) {
            if ($name !== $prefix && ! (str_ends_with($prefix, '.') && str_starts_with($name, $prefix))) {
                continue;
            }

            $uid = $parameter === null ? null : $request->route($parameter);
            $label = $title === '' ? null : mb_substr(html_entity_decode($title, ENT_QUOTES), 0, 80);

            return [
                'type' => $type,
                'uid' => is_string($uid) ? $uid : null,
                'label' => $label,
                'button' => $button,
                'prompt' => $label === null ? $prompt : $prompt . ' (' . $label . ')',
            ];
        }

        return null;
    }
}
