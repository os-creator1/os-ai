<?php

namespace App\Library\Assistant\Tools\Business;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\ReversibleAction;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Business\BusinessManager;
use App\Models\Business;

/**
 * Business profile details, through the owner's own service. That service only lets the account that owns the Business
 * change these, so anyone else is simply not offered the action.
 */
final class UpdateBusinessDetailsTool extends BaseAction implements ReversibleAction
{
    protected const KEY = 'update_business_details';

    protected const TITLE = 'Update business details';

    protected const MODULE = 'business';

    protected const REVERSIBLE = true;

    private const FIELDS = [
        'name' => 'Business name',
        'description' => 'Description',
        'industry' => 'Industry',
        'email' => 'Business email',
        'phone' => 'Business phone',
        'website_url' => 'Website',
        'facebook_url' => 'Facebook',
        'instagram_url' => 'Instagram',
        'timezone' => 'Time zone',
    ];

    public function __construct(private readonly BusinessManager $businesses)
    {
    }

    public function available(AssistantContext $context): bool
    {
        return (int) $context->business->customer_id === (int) $context->user->id && $context->user->customer !== null;
    }

    public function description(): string
    {
        return 'Change the business profile. args (only what changes): name, description, industry, email, phone, website_url, facebook_url, instagram_url, timezone (like America/New_York).';
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'min:2', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'industry' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website_url' => ['nullable', 'url', 'max:255'],
            'facebook_url' => ['nullable', 'url', 'max:255'],
            'instagram_url' => ['nullable', 'url', 'max:255'],
            'timezone' => ['nullable', 'timezone'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $changes = [];
        $lines = [];

        foreach (self::FIELDS as $field => $label) {
            if (! isset($args[$field]) || trim((string) $args[$field]) === '') {
                continue;
            }

            $new = trim((string) $args[$field]);
            $old = (string) $context->business->{$field};

            if ($new === $old) {
                continue;
            }

            $changes[$field] = $new;
            $lines[] = $this->line($label, ($old === '' ? '(empty)' : $old) . ' → ' . $new);
        }

        if ($changes === []) {
            throw new AssistantMissingInformation(['What should I change, and to what?']);
        }

        return new ActionPreview(
            title: 'Update business details',
            lines: $lines,
            effects: ['Your profile changes. It is not published anywhere else by this.'],
            recipients: [],
            cost: null,
            resolved: ['changes' => $changes],
            confirmLabel: 'Save details',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $business = Business::query()->findOrFail($context->business->id);

        return array_map(fn (string $field): string => (string) $business->{$field}, array_keys($resolved['changes']));
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $business = Business::query()->findOrFail($context->business->id);
        $previous = [];

        foreach (array_keys($resolved['changes']) as $field) {
            $previous[$field] = (string) $business->{$field};
        }

        try {
            $this->businesses->updateOwnBusinessProfile($context->user->customer, $business, $resolved['changes']);
        } catch (\RuntimeException $e) {
            throw new AssistantActionRefused('profile_refused', 'Those business details could not be saved.');
        }

        return new ActionOutcome('Your business details were updated.', null, ['previous' => $previous]);
    }

    public function inverse(AssistantContext $context, array $resolved, array $details): ?array
    {
        $previous = array_filter($details['previous'] ?? [], fn ($v): bool => $v !== '');

        return $previous === [] ? null : [self::KEY, $previous];
    }
}
