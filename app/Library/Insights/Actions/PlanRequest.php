<?php

declare(strict_types=1);

namespace App\Library\Insights\Actions;

use App\Library\Assistant\AssistantContext;
use App\Models\Business;
use App\Models\User;

/** Who is asking, and what they may read, for one action plan. */
final readonly class PlanRequest
{
    /** @param  array<int, string>  $sections  from SectionAccess */
    public function __construct(
        public Business $business,
        public User $user,
        public string $workspaceUid,
        public array $sections,
        public ?AssistantContext $context,
        public bool $everyLocation,
    ) {
    }

    public function may(string $section): bool
    {
        return in_array($section, $this->sections, true);
    }
}
