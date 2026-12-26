<?php

namespace App\Library\Assistant;

use App\Library\Dashboard\Home\HomeActionRouter;
use App\Library\Dashboard\Home\HomeBookingReader;
use App\Library\Navigation\CustomerShellComposer;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Gate;

/**
 * The one way a request becomes an assistant context, shared by Home and the Grove API. The caller has already resolved
 * the route's tenancy; this refuses (404) unless that Business is also the frame the customer is in.
 */
final class AssistantContextFactory
{
    public function __construct(
        private readonly CustomerShellComposer $shell,
        private readonly HomeActionRouter $router,
        private readonly HomeBookingReader $booking,
    ) {
    }

    public function make(Workspace $workspace, Business $business, User $user): AssistantContext
    {
        $customer = $this->shell->currentContext($user);

        // The context must be THIS route's Business — never "whatever is selected".
        abort_unless($customer->isBusinessFrame()
            && $customer->selectedBusiness !== null
            && $customer->selectedBusiness->uid === $business->uid
            && $customer->frameWorkspace()?->uid === $workspace->uid, 404);

        $entitlements = $this->shell->currentMenuEntitlements($customer);
        $summary = $entitlements->allows('calendar') && Gate::forUser($user)->allows('access_backend')
            ? $this->booking->summary($business, (int) $user->id)
            : null;
        $scoped = [$workspace->uid, $business->uid];

        return new AssistantContext(
            $workspace,
            $business,
            $user,
            $customer,
            $entitlements,
            $this->router->forActor($customer, $user, $entitlements, $scoped, $summary['firstLocationUid'] ?? null),
            $scoped,
        );
    }
}
