<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Entitlement\EntitlementManager;
use App\Library\Workspace\MemberModuleVisibility;
use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Which report sections this person may read: the same plan feature,
 * permission and hidden-module rules that open the owning module's screen.
 */
class SectionAccess
{
    /** section => [plan features (any), permissions (any)] */
    private const SECTIONS = [
        'crm' => [['crm'], ['view_contact']],
        'calendar' => [['calendar'], ['access_backend']],
        'conversations' => [['conversations'], ['chat_box']],
        'documents' => [['payments_contracts'], ['payments_contracts']],
        'website' => [['website_generation'], ['website']],
        'ads' => [['ads_module', 'meta_ads_module', 'google_ads_module'], ['view_google_ads', 'view_meta_ads']],
        'marketing' => [['conversations'], ['chat_box']],
    ];

    public function __construct(
        private readonly EntitlementManager $entitlements,
        private readonly MemberModuleVisibility $visibility,
    ) {
    }

    /** @return array<int, string> */
    public function allowed(Business $business, User $user): array
    {
        $workspace = $business->workspace;

        if ($workspace === null) {
            return [];
        }

        $features = array_values(array_unique(array_merge(...array_column(self::SECTIONS, 0))));
        $decisions = $this->entitlements->snapshotBusinessFeatureDecisions($workspace, $business, $features, (int) $user->id);
        $hidden = [];

        foreach ($this->visibility->hiddenFor((int) $user->id, (int) $workspace->id) as $module) {
            $hidden = array_merge($hidden, $module->featureKeys());
        }

        $allowed = [];

        foreach (self::SECTIONS as $section => [$keys, $abilities]) {
            $entitled = collect($keys)->contains(fn (string $k) => ($decisions[$k]->allowed ?? false) && ! in_array($k, $hidden, true));

            if ($entitled && Gate::forUser($user)->any($abilities)) {
                $allowed[] = $section;
            }
        }

        return $allowed;
    }
}
