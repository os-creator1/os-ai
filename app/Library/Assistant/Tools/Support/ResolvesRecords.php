<?php

namespace App\Library\Assistant\Tools\Support;

use App\Enums\Workspace\WorkspaceMemberModule;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Contacts\ContactDirectory;
use App\Models\Contacts;

/**
 * Turns the words or opaque handles a model offered into records THIS actor may see. Nothing here trusts an id: a
 * reference is matched only against what the module's own Location-aware reader returns.
 */
trait ResolvesRecords
{
    /**
     * @param  array<int, string>  $permissions
     * @param  array<int, string>  $features
     */
    protected function allowedBy(AssistantContext $context, array $permissions, array $features): bool
    {
        foreach ($features as $feature) {
            if (! $context->entitled($feature)) {
                return false;
            }
        }

        foreach ($permissions as $permission) {
            if (! $context->can($permission)) {
                return false;
            }
        }

        // A member with the Contacts module hidden gets nothing that reads or changes contacts.
        return ! (array_intersect($permissions, ['view_contact', 'create_contact', 'update_contact']) !== []
            && $context->entitlements->moduleHidden(WorkspaceMemberModule::Contacts));
    }

    /**
     * Exactly one contact for a name, phone or handle, or a question back to the customer.
     *
     * @return array{uid: string, name: ?string, phone: string}
     */
    protected function oneContact(AssistantContext $context, string $reference): array
    {
        $directory = app(ContactDirectory::class);
        $reference = trim($reference);

        if (str_starts_with($reference, 'h_')) {
            // Handles are issued for search results; match them against what this actor can see now.
            // Every visible contact, not a newest-first page: a search can hand out a handle for an old one.
            $visible = Contacts::query()
                ->whereIn('id', $directory->matchingContactIds($context->business, '', (int) $context->user->id))
                ->select(['id', 'uid']);

            foreach ($visible->lazyByIdDesc(1000) as $row) {
                if (hash_equals(AssistantHandles::for($context, 'contact', (string) $row->uid), $reference)) {
                    return $directory->summaries($context->business, [(int) $row->id], (int) $context->user->id)[(int) $row->id];
                }
            }

            throw new AssistantMissingInformation(['Which contact do you mean? Give me their name or phone number.']);
        }

        $found = $directory->search($context->business, $reference, 6, (int) $context->user->id);

        if ($found === []) {
            throw new AssistantMissingInformation(["I couldn't find a contact matching \"{$reference}\". What is their full name or phone number?"]);
        }

        if (count($found) > 1) {
            throw new AssistantMissingInformation(['Which of these contacts do you mean?'], array_map(fn (array $c): string => trim(($c['name'] ?? '') . ' ' . $c['phone']), $found));
        }

        return $found[0];
    }

    protected function contactOrRefuse(AssistantContext $context, string $uid): Contacts
    {
        return app(ContactDirectory::class)->findForBusiness($context->business, $uid, (int) $context->user->id)
            ?? throw new AssistantActionRefused('contact_changed', 'That contact is no longer available to you, so nothing was changed.');
    }

    protected function label(array $contact): string
    {
        return (string) ($contact['name'] ?: $contact['phone']);
    }

    /** A link inside this Business; null when the route does not exist. */
    protected function url(AssistantContext $context, string $route, array $extra = []): ?string
    {
        return \Illuminate\Support\Facades\Route::has($route) ? route($route, array_merge($context->scoped, $extra)) : null;
    }
}
