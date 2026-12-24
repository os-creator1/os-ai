<?php

    namespace App\Http\Controllers\User;

    use App\Http\Controllers\Controller;
    use App\Library\Dashboard\AccountHomePresenter;
    use App\Library\AiWorkspace\AgencyHomePresenter;
    use App\Library\AiWorkspace\AiHomePresenter;
    use App\Library\AiWorkspace\WorkspaceMode;
    use App\Library\Dashboard\BusinessHomePresenter;
    use App\Library\Navigation\CustomerShellComposer;
    use App\Models\User;
    use Illuminate\Contracts\View\View;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Auth;

    /**
     * Customer dashboard (user.home).
     *
     * Customer Experience Slice 4 (docs/automation/CUSTOMER-EXPERIENCE-
     * REDESIGN-SLICE-4-DASHBOARD.md §3, §13): the page renders by the
     * resolved CustomerContext frame and by nothing else — the Business Home
     * for a selected Business (the viewed client's, while viewing as one),
     * the Agency Account Home, the Account-frame chooser, or the zero-Business
     * state. The controller only resolves the context, asks the presenter and
     * returns the view: every figure is assembled before the view runs, and
     * the view executes no query.
     *
     * Auth::user() is the capability actor, never the data scope. The former
     * user-scoped tiles (invoices, campaigns, templates, contact groups,
     * blocklist), the announcements card (still one click away in the navbar)
     * and the sole-Business Opportunity panel with its primary-Business guess
     * are gone with this rebuild.
     */
    class UserController extends Controller
    {
        public function index(
            Request $request,
            CustomerShellComposer $shell,
            BusinessHomePresenter $businessHome,
            AccountHomePresenter $accountHome,
        ): View {
            /** @var User $user */
            $user = Auth::user();
            $context = $shell->currentContext($user);

            // H-3 — the Business performance period is the customer's own
            // query string, read with the Results range rules inside the
            // presenter (which refuses an unusable one). The controller still
            // resolves the context, asks the presenter and returns the view.
            $dashboard = $businessHome->present($context, $user, $request->query())
                ?? $accountHome->present($context, $user);

            // AI workspace: the same Home data, shown conversation-first for a person who chose it.
            // Outside a Business (or if it cannot be composed) Classic Home is what renders.
            if (WorkspaceMode::availableTo($user) && WorkspaceMode::forUser($user) === WorkspaceMode::AI) {
                $ai = app(AiHomePresenter::class)->present($dashboard, $context, $user);

                if ($ai !== null) {
                    return view('customer.ai-workspace.home', [
                        'ai' => $ai,
                        'dashboard' => $dashboard,
                        'pageConfigs' => ['pageHeader' => false],
                    ]);
                }

                $agency = app(AgencyHomePresenter::class)->present($dashboard, $context, $user);

                if ($agency !== null) {
                    return view('customer.ai-workspace.agency', ['ai' => $agency, 'pageConfigs' => ['pageHeader' => false]]);
                }
            }

            return view('customer.dashboard', [
                'dashboard' => $dashboard,
                // The page's own <h1> names the frame and the Business, so the
                // shared title bar (an <h2> ahead of it) is not rendered here.
                'pageConfigs' => ['pageHeader' => false],
            ]);
        }
    }
