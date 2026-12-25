<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Enums\Automation\Workflow\ContactCreationSource;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Library\Contacts\ContactEmailIdentity;
use App\Library\Contacts\ContactPhone;
use App\Library\Crm\CrmLocationScope;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Repositories\Contracts\ContactsRepository;

/** One new contact, through the same canonical writer the New-contact screen uses (automations included). */
final class CreateContactTool extends BaseAction
{
    protected const KEY = 'create_contact';

    protected const TITLE = 'Add a contact';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['create_contact'];

    protected const OUTPUTS = ['contact_uid'];

    public function __construct(private readonly ContactsRepository $contacts, private readonly ContactEmailIdentity $emails)
    {
    }

    public function description(): string
    {
        return 'Add ONE contact. args: phone (required, with country code if known), first_name, last_name, email, group (group name, optional), location (name, only if several).';
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:40'],
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:191'],
            'group' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $phone = ContactPhone::canonical((string) $args['phone'], ContactPhone::regionFor($context->business));

        // The shared normaliser keeps letters, so "not-a-number" would pass a length check.
        if (preg_match('/^\d{8,15}$/', $phone) !== 1) {
            throw new AssistantMissingInformation(['What is their full phone number, including the area code?']);
        }

        $group = $this->group($context, $args['group'] ?? null);
        $location = $this->location($context, $args['location'] ?? null);

        if (Contacts::query()->where('business_id', $context->business->id)->where('location_id', $location->id)->where('phone', $phone)->exists()) {
            throw new AssistantActionRefused('duplicate', 'There is already a contact with that phone number, so I will not add a second one. You can ask me to update them instead.');
        }

        $name = trim(($args['first_name'] ?? '') . ' ' . ($args['last_name'] ?? ''));
        $email = isset($args['email']) ? BusinessEmailContactResolver::normalize((string) $args['email']) : null;

        return new ActionPreview(
            title: 'Add contact',
            lines: array_values(array_filter([
                $name !== '' ? $this->line('Name', $name) : null,
                $this->line('Phone', '+' . $phone),
                $email !== null ? $this->line('Email', $email) : null,
                $this->line('Group', (string) $group->name),
                $this->line('Location', (string) ($location->name ?: 'Main location')),
            ])),
            effects: array_values(array_filter([
                'The contact is added and marked as subscribed.',
                'Any automation that starts when a contact is added will run for them.',
                $group->send_welcome_sms || $group->signup_sms ? 'This group may send an automatic welcome text.' : null,
            ])),
            recipients: [],
            cost: null,
            resolved: [
                'phone' => $phone,
                'first_name' => trim((string) ($args['first_name'] ?? '')),
                'last_name' => trim((string) ($args['last_name'] ?? '')),
                'email' => $email,
                'group_uid' => (string) $group->uid,
                'location_uid' => (string) $location->uid,
            ],
            confirmLabel: 'Add contact',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        [$group, $location] = $this->targets($context, $resolved);

        return [
            'exists' => Contacts::query()->where('business_id', $context->business->id)->where('location_id', $location->id)->where('phone', $resolved['phone'])->exists(),
            'welcome' => (bool) ($group->send_welcome_sms || $group->signup_sms),
        ];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        [$group, $location] = $this->targets($context, $resolved);

        if (Contacts::query()->where('business_id', $context->business->id)->where('location_id', $location->id)->where('phone', $resolved['phone'])->exists()) {
            throw new AssistantActionRefused('duplicate', 'That contact now exists, so nothing was added.');
        }

        $this->emails->ensureField($group);
        [, $subscriber] = $this->contacts->createContactFromRequest(
            $group->refresh(),
            array_filter([
                'PHONE' => $resolved['phone'],
                'FIRST_NAME' => $resolved['first_name'],
                'LAST_NAME' => $resolved['last_name'],
                'EMAIL' => $resolved['email'],
            ], fn ($v) => $v !== null) + ['FIRST_NAME' => '', 'LAST_NAME' => ''],
            ContactCreationSource::Manual,
            (int) $location->id,
        );

        if ($subscriber === null) {
            throw new AssistantActionRefused('not_saved', 'The contact could not be saved, so nothing was added. Check the phone number and try again.');
        }

        return new ActionOutcome(
            'The contact was added.',
            $this->url($context, 'customer.workspaces.businesses.people.show', [$subscriber->uid]),
            ['contact_uid' => (string) $subscriber->uid],
        );
    }

    private function group(AssistantContext $context, ?string $named): ContactGroups
    {
        $groups = ContactGroups::query()->where('business_id', $context->business->id)->orderBy('id')->get();

        if ($named !== null && trim($named) !== '') {
            $match = $groups->filter(fn (ContactGroups $g): bool => mb_strtolower((string) $g->name) === mb_strtolower(trim($named)))->first();

            return $match ?? throw new AssistantMissingInformation(["I couldn't find a group called \"{$named}\". Which group?"], $groups->pluck('name')->take(8)->all());
        }

        return $groups->first() ?? throw new AssistantActionRefused('no_group', 'There is no contact group yet. Ask me to create one first, for example "create a group called Customers".');
    }

    private function location(AssistantContext $context, ?string $named): object
    {
        $options = app(CrmLocationScope::class)->selectableLocations($context->business, (int) $context->user->id);

        if ($named !== null && trim($named) !== '') {
            $match = $options->filter(fn ($l): bool => str_contains(mb_strtolower((string) $l->name), mb_strtolower(trim($named))));

            if ($match->count() === 1) {
                return $match->first();
            }
        }

        if ($options->count() === 1) {
            return $options->first();
        }

        if ($options->isEmpty()) {
            throw new AssistantActionRefused('no_location', 'There is no location you can add contacts to.');
        }

        throw new AssistantMissingInformation(['Which location is this contact for?'], $options->map(fn ($l): string => (string) ($l->name ?: 'Main location'))->all());
    }

    /** @return array{0: ContactGroups, 1: object} */
    private function targets(AssistantContext $context, array $resolved): array
    {
        $group = ContactGroups::query()->where('business_id', $context->business->id)->where('uid', $resolved['group_uid'])->first()
            ?? throw new AssistantActionRefused('group_gone', 'That group no longer exists, so nothing was added.');
        $location = app(CrmLocationScope::class)->selectableLocations($context->business, (int) $context->user->id)->firstWhere('uid', $resolved['location_uid'])
            ?? throw new AssistantActionRefused('location_unreachable', 'You no longer have access to that location, so nothing was added.');

        return [$group, $location];
    }
}
