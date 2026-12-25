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
    /** route name => [type, route parameter of the record, button label, suggested questions] */
    private const PAGES = [
        'customer.workspaces.businesses.people.show' => ['contact', 'contactUid', 'this contact', ['Summarize this customer', 'Prepare a follow-up']],
        'customer.workspaces.businesses.contacts.show' => ['contact', 'contact', 'this contact', ['Summarize this customer', 'Prepare a follow-up']],
        'customer.workspaces.businesses.people.index' => ['contacts', null, 'contacts', ['Import contacts from a spreadsheet', "Show everyone I haven't answered"]],
        'customer.workspaces.businesses.conversations.index' => ['conversations', null, 'conversations', ['Draft a reply to who is waiting', 'What did we agree on?']],
        'customer.workspaces.businesses.crm.opportunities.show' => ['opportunity', 'opportunityUid', 'this opportunity', ['What should I do next?', 'Prepare a quote', 'Prepare a follow-up']],
        'customer.workspaces.businesses.crm.board' => ['pipeline', null, 'your pipeline', ['Summarize my pipeline', 'Which deals are stuck?']],
        'customer.workspaces.businesses.automations.workflows.show' => ['automation', 'workflowUid', 'this automation', ['Explain this workflow', 'Why did this automation fail?']],
        'customer.workspaces.businesses.automations.show' => ['automation', 'automationUid', 'this automation', ['Explain this workflow', 'Why did this automation fail?']],
        'customer.workspaces.businesses.automations.workflows.index' => ['automations', null, 'automations', ['Create a follow-up automation', 'Which automations are failing?']],
        'customer.workspaces.businesses.website.pages.edit' => ['website_page', 'pageUid', 'this page', ['Improve this page', 'Prepare SEO improvements']],
        'customer.workspaces.businesses.website.show' => ['website', null, 'your website', ['Suggest website improvements', 'Make a page for corporate events']],
        'customer.workspaces.businesses.calendar.index' => ['calendar', null, 'your calendar', ['Find available dates', 'What is booked this week?']],
        'customer.workspaces.businesses.documents.index' => ['payments', null, 'payments', ['Show me outstanding balances', 'Show me unpaid invoices']],
        'customer.workspaces.businesses.gbp.index' => ['google_profile', null, 'your Google profile', ['Prepare a Google post', 'Which reviews are unanswered?']],
        'customer.workspaces.businesses.analytics.' => ['report', null, 'this report', ['Explain the biggest decline in this report']],
    ];

    /** @return array{type: string, uid: ?string, label: ?string, button: string, prompt: string, prompts: array<int, string>}|null */
    public static function fromRequest(Request $request, string $title): ?array
    {
        $name = (string) $request->route()?->getName();

        foreach (self::PAGES as $prefix => [$type, $parameter, $button, $prompts]) {
            if ($name !== $prefix && ! (str_ends_with($prefix, '.') && str_starts_with($name, $prefix))) {
                continue;
            }

            $uid = $parameter === null ? null : $request->route($parameter);
            // Only a record's own page puts its name into the request.
            $label = $parameter === null || $title === '' ? null : mb_substr(html_entity_decode($title, ENT_QUOTES), 0, 80);

            if ($label !== null) {
                $prompts = array_map(fn (string $p): string => $p . ' (' . $label . ')', $prompts);
            }

            return [
                'type' => $type,
                'uid' => is_string($uid) ? $uid : null,
                'label' => $label,
                'button' => $button,
                'prompt' => $prompts[0],
                'prompts' => $prompts,
            ];
        }

        return null;
    }
}
