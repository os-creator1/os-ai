<?php

namespace Tests\Feature\Dashboards;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Dashboard\AccountHomePresenter;
use App\Library\Dashboard\BusinessHomePresenter;
use App\Library\Dashboard\DashboardSnapshot;
use App\Models\Business;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Dashboards\Concerns\CreatesDashboardFixtures;
use Tests\TestCase;

/**
 * Customer Experience Slice 4 §13, §18 #20, #24–#27, #46, #54 — the page's
 * cost, counted with DB::listen around the presenter itself, so the shared
 * shell (auth, context, view-as, menu) and Slice 2A's entitlement snapshot
 * — already built once for the request — are excluded by construction.
 *
 * The contract's figures are ceilings; per §13 the stricter observed number
 * is what these tests pin.
 */
class DashboardQueryBudgetTest extends TestCase
{
    use RefreshDatabase;
    use CreatesDashboardFixtures;

    /**
     * Observed on this base: Business re-read, status read, payer assignment +
     * Workspace (payer authority), ONE bounded read of the actionable
     * Opportunity queue — and H-5's four Recent work sources (website
     * revisions, completed recommendations, Google operations, Business detail
     * changes). Its fifth source, automation failures, is counted in the
     * analytics layer because the seam that owns the ledger issues it.
     *
     * C-2 lowered this from 10 to 9, as §16 anticipated: Slice 4's list of up
     * to five recommendations paid an Advisor page count + rows; the next best
     * move reads the RFC-002 queue once, capped, and takes both its head and
     * the "See all recommendations (N)" count from that one read. The waiting
     * reply count it ranks first is the Conversations band's own read, shared,
     * so it adds nothing here or to the analytics layer.
     *
     * AI-3 raised it from 9 to 10 with exactly the read §16 budgets: ONE
     * indexed, LIMIT 1 statement for the cached "What we notice" insight.
     * Its entitlement comes from the request's existing snapshot, and the
     * "Explain this change" control costs no query at all.
     *
     * Implementation Contract 19 sub-slice 19.A raised it from 10 to 12, and
     * both added reads are inputs to the authorization-scope fingerprint that
     * now decides whether a cached AI answer belongs to THIS actor (§5.8):
     *
     *  1. `business_locations` for this Business — the actor's authorized
     *     Location set, read once through LocationAccessGuard's own
     *     set-shaped reader, never once per Location;
     *  2. `customers` for this actor — the durable capability keys, read once
     *     and deliberately not from the session copy, so a background job and
     *     a request compute the same identity.
     *
     * Both are flat: neither grows with Businesses, Locations, contacts,
     * conversations or messages, which the doubling test below proves. The
     * insight read itself is still ONE indexed, LIMIT 1 statement.
     *
     * Contract 19 sub-slice 19.C raised it from 12 to 13: ONE more indexed,
     * LIMIT 1 statement, for the cached MoveExplanation of whichever move
     * NextBestMoveSelector picked (BusinessHomePresenter::moveExplanation()).
     * Its CooContextEnvelope is NOT a third construction — envelopeFor()
     * memoizes the one 19.A envelope build (the two reads above) across both
     * the next-best-move band and the headlines band's own insight() read, so
     * this sub-slice's entire cost is the one new SELECT.
     */
    // 13 -> 17 with Home = Growth Center: the Growth band reads the Location ACL ids, the top
    // recommendations, the latest score and (only when the list is full) one open count.
    //
    // 17 -> 25 with Home V2 (command center), for a Calendar-entitled Business that has finished setup
    // (every Dashboard fixture Business now has — see completeCalendarSetup()). Eight reads, each bounded
    // and flat in rows, contacts, conversations and messages:
    //   1. business_locations the actor may reach (CalendarScheduleService::accessibleLocations), and
    //      2. the guard's per-Location read inside it (one Location here);
    //   3. booking_types at those Locations (LIMIT 10);
    //   4. the staff pool, 5. LocationAccessGuard's Location read for each pool member, and
    //   6. the availability-exists check — BookingTypeManager's own readiness, evaluated for at most
    //      3 booking types (this fixture has one);
    //   7. appointments booked, ONE statement carrying every window (activity + both KPI periods);
    //   8. the cached MoveExplanation read that Home now always makes, because the move is selected
    //      even when Growth rendered (it used to be skipped), exactly as 19.C budgets it.
    // A Business with no Calendar entitlement pays only the eighth.
    //
    // 25 -> 30 with the final Home (HomeV2Facts and its presenter): five more bounded reads that decide whether a setup
    // step is genuinely done or what a card may say (never a metric, never a scan) — a connected email account, a priced
    // catalog item, an active automation, an active Stripe connection and the earliest booking type — each a single
    // Business-scoped statement that does not grow with rows, contacts, conversations or messages. (The import-running
    // check is B5's and is counted in BUSINESS_HOME_ANALYTICS.)
    //
    // 30 -> 31: the actor's reachable Location ids, read ONCE and handed to the contacts and conversations cards so their figures equal the
    // lists they open (CrmLocationScope::reachableIds). One bounded read, flat in rows, contacts, conversations and messages.
    //
    // 31 -> 32: ONE existence read, "does this Business have a Location the actor cannot reach" (CrmLocationScope::hasUnreachableLocation).
    // The daily chart is a Business-wide series, so it is withheld from such an actor; without this read the chart could show records their
    // cards do not count. Flat in rows, contacts, conversations and messages.
    //
    // 35 -> 39: Recent work's four SEO reads (rank checks, audits and articles), one bounded read each.
    // Baseline 35 also includes the existing business_home_visits lookup and insert-ignore (two statements).
    //
    // 32 -> 33: the plan-entitlement filter on the stored Growth Opportunity reads needs the Business's Workspace model
    // (GrowthOpportunityEligibility, so a downgrade hides what the plan no longer includes). ONE primary-key read, flat in rows;
    // the entitlement snapshot itself is still the request's one (the 'entitlement' ceiling above stays 0).
    // 39 -> 40: one bounded workflow-enrollment completion read.
    // 40 -> 41: SEO Backlinks' Next Step candidate, ONE existence read (flat in rows). Everything else it needs (Location
    // reach, the record, its venue) is read only when something is actionable, which this Business never has.
    private const BUSINESS_HOME_DASHBOARD_OWNED = 41;

    /**
     * Observed: three B5 methods per Business performance period, plus
     * H-5's one bounded read of the automation ledger — issued by the seam
     * that owns it, which is why it counts here rather than as a
     * Dashboard-owned read.
     *
     * 7 -> 8 with the final Home: B5's one `exists()` check for a contact
     * import still running (BusinessAnalyticsQueries::contactImportRunning),
     * asked through B5's own class because contacts are B5's. It decides only
     * whether a comparison shows "Updating…" instead of a half-imported figure.
     *
     * 8 -> 9: the contacts card's own scoped statement (BusinessAnalyticsQueries::newContactsForActor): both periods in ONE statement,
     * over only the contacts in the actor's Locations, so the figure equals the contact list it opens.
     */
    // 9 -> 10: one bounded successful automated-message execution read (B5-owned).
    private const BUSINESS_HOME_ANALYTICS = 10;

    /**
     * Observed: the two Business performance periods (H-3), then H-4's two —
     * ONE statement for Incoming and Replied together, and one for the
     * current Awaiting reply state. The contract's own ceiling is 5, which
     * leaves room for the since-visit count when the activity band renders.
     */
    private const BUSINESS_HOME_CONVERSATIONS = 4;

    /**
     * Observed: the portfolio's two bounded client-resolution reads (V1: the
     * ACTIVE Agency→Client relationships, then ONE joined read of those
     * client Workspaces with their Businesses), the status read, Workspace,
     * three capacity reads, outreach, and two Agency-wide control reads.
     *
     * The two client-resolution reads are what replaced deriving clients from
     * Businesses inside the Agency Workspace. Both are flat: the assertions
     * below re-measure with three times the clients and require the SAME
     * count, and the ceiling stays where it was.
     */
    // 10 -> 8 with the Agency shell: the Account frame now also resolves the Agency's own
    // Business entitlement snapshot in the shell (warmShellEntitlements), and two reads the
    // Agency Home used to issue for itself are served from what that warm-up already loaded.
    private const AGENCY_HOME_DASHBOARD_OWNED = 8;

    /**
     * Unified Home §3.1 (A-1) — cross-client performance costs exactly one
     * grouped statement per seam, for any number of clients.
     */
    private const AGENCY_HOME_ANALYTICS = 1;

    private const AGENCY_HOME_CONVERSATIONS = 1;

    private const B5_TABLES = '/\b(reports|contacts|contact_groups|automation_executions|campaigns)\b/';

    /**
     * Tables only Slice 2A's bulk snapshot reads on this page. The plan
     * assignment and catalog reads of decideBusinessSlotCapacity() — the
     * Agency capacity band §7 contracts — are dashboard-owned, not a second
     * snapshot.
     */
    private const SNAPSHOT_ONLY_TABLES = '/\b(workspace_entitlement_overrides|workspace_plan_features|business_feature_toggles)\b/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock();
        config(['opportunity.enabled' => true]);
    }

    // =================================================================
    // #25, #46 — Business Home
    // =================================================================

    public function test_the_business_home_stays_inside_every_ceiling_at_its_pinned_observed_cost(): void
    {
        [$customer, $business] = $this->tenant(WorkspacePlanTier::Growth, 'Budget Venue', 'Budget Account');
        $this->populate($business, 1);
        $this->authenticateAs($customer);

        $cost = $this->businessHomeCost($customer->user);

        $this->assertSame(0, $cost['entitlement'], 'The Dashboard adds no entitlement query: it reuses the request\'s one snapshot.');
        $this->assertSame(self::BUSINESS_HOME_DASHBOARD_OWNED, $cost['dashboard'], 'Dashboard-owned: ' . implode(' | ', $cost['dashboardSql']));
        $this->assertSame(self::BUSINESS_HOME_ANALYTICS, $cost['analytics']);
        $this->assertSame(self::BUSINESS_HOME_CONVERSATIONS, $cost['conversations']);

        $this->assertLessThanOrEqual(41, $cost['dashboard'], 'Pinned Home budget: existing visits, SEO reads, one workflow-outcome read and one backlink existence read included.');
        $this->assertLessThanOrEqual(10, $cost['analytics'], 'Pinned analytics budget includes one bounded successful automated-message read.');
        $this->assertLessThanOrEqual(5, $cost['conversations'], 'Contract §16: started ×2, incoming/replied, awaiting, since-visit started.');
        $this->assertLessThanOrEqual(55, $cost['dashboard'] + $cost['analytics'] + $cost['conversations'], 'Pinned Home total budget: 41 dashboard + 10 analytics + 4 conversations, including two new automation outcome reads.');

        // Within the TTL the CACHED Business performance figures cost nothing.
        // What remains is the one read deliberately never cached: Recent work
        // asks the automation ledger what just failed, and a timeline of what
        // happened must not be served from a five-minute-old answer. Contract
        // §16 budgets exactly this (warm ≤ 1).
        $warm = $this->businessHomeCost($customer->user, flush: false);
        // Recent work must be fresh, and so must "is an import still running" (a stale answer would hold a comparison back as
        // "Updating…" after it finished): each is one bounded read.
        // The actor-scoped contacts statement is per actor (Location reach), so it is not part of the shared cached comparison either.
        $this->assertSame(4, $warm['analytics'], 'Uncached Recent work failure/success reads, import-running and actor-scoped contacts survive a warm cache.');
    }

    /**
     * H-3 §2.5 — Business performance gained a chart, and the page's cost did
     * not move: the series is fetched afterwards by the browser from B5's own
     * endpoint. No daily-bucket aggregate (B5's `CASE WHEN created_at < ?`
     * expression, the only thing that produces one) runs on a Home request,
     * whatever period the customer selected.
     */
    public function test_the_business_home_request_runs_no_series_aggregate_for_any_period(): void
    {
        [$customer, $business] = $this->tenant(WorkspacePlanTier::Growth, 'Series Venue', 'Series Account');
        $this->populate($business, 1);
        $this->authenticateAs($customer);

        $periods = [[], ['range' => 'last_90_days'], ['range' => 'custom', 'start' => '2026-06-01', 'end' => '2026-08-31']];

        foreach ($periods as $period) {
            Cache::flush();
            $sql = $this->sqlDuring(fn () => $this->get(route('user.home', $period))->assertOk());

            $this->assertNotEmpty($sql, 'Precondition: the request read something.');

            foreach ($sql as $statement) {
                $this->assertStringNotContainsString(
                    'case when created_at <',
                    strtolower($statement),
                    'A daily-bucket series aggregate ran on the Home request: ' . $statement,
                );
            }
        }
    }

    public function test_the_whole_dashboard_request_builds_the_entitlement_snapshot_exactly_once(): void
    {
        [$customer, $business] = $this->tenant(WorkspacePlanTier::Growth, 'Once Venue', 'Once Account');
        $this->populate($business, 1);
        $this->authenticateAs($customer);

        $sql = $this->sqlDuring(fn () => $this->home()->assertOk());

        // Only the snapshot reads these three; each is read once, so the shell
        // and the Dashboard body shared one snapshot.
        foreach (['workspace_entitlement_overrides', 'workspace_plan_features', 'business_feature_toggles'] as $table) {
            $reads = count(array_filter($sql, fn (string $s) => preg_match('/\b' . $table . '\b/', $s) === 1));
            $this->assertSame(1, $reads, "{$table}: one snapshot for the shell and the Dashboard together.");
        }
    }

    // =================================================================
    // #27 — no N+1 of any kind
    // =================================================================

    public function test_doubling_businesses_contacts_campaigns_conversations_and_messages_leaves_every_count_identical(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Growing Venue', 'Growing Account');
        $this->populate($business, 1);
        $this->authenticateAs($customer);

        $before = $this->businessHomeCost($customer->user);

        $sibling = $this->createIndependentWorkspaceBusiness(businessName: 'Sibling Venue', workspaceName: 'Sibling Account')['business'];
        $this->populate($sibling, 1);
        $this->populate($business, 1);
        $this->switchTo($workspace, $business)->assertRedirect(route('user.home'));

        $after = $this->businessHomeCost($customer->user);

        foreach (['dashboard', 'analytics', 'conversations', 'entitlement'] as $layer) {
            $this->assertSame($before[$layer], $after[$layer], "{$layer} must not grow with the data.");
        }
    }

    // =================================================================
    // #26 — Agency Account Home
    // =================================================================

    public function test_the_agency_account_home_is_one_bounded_read_set_whatever_the_number_of_clients(): void
    {
        // V1 (Contract 13): each client is its own Workspace, reached through
        // an ACTIVE relationship — so "the number of clients" is the number of
        // relationships, and resolving them must not scale with it either.
        $fixture = $this->createAgencyManagedClient(null, 'Alpha Dental', 'Alpha Dental Account', 'Northwind HQ', 'Northwind Agency');
        [$agency, $workspace, $alpha] = [$fixture['agencyOwner'], $fixture['agencyWorkspace'], $fixture['clientBusiness']];
        $this->createAgencyManagedClient($workspace, 'Bravo Bistro', 'Bravo Bistro Account');
        $this->wallet($alpha, ['billing_status' => 'suspended']);
        $this->authenticateAs($agency);
        $this->switchToAccount($workspace);

        $two = $this->agencyHomeCost($agency->user);

        // A-1: the portfolio band reads each seam exactly once, grouped over
        // the client ids — never once per client.
        $this->assertSame(self::AGENCY_HOME_ANALYTICS, $two['analytics'], 'One grouped B5 statement, not a fan-out.');
        $this->assertSame(self::AGENCY_HOME_CONVERSATIONS, $two['conversations'], 'One grouped 2B statement, not a fan-out.');
        $this->assertSame(0, $two['entitlement'], 'The Account frame carries no Business, so no Business snapshot.');
        $this->assertSame(self::AGENCY_HOME_DASHBOARD_OWNED, $two['dashboard'], 'Agency-owned: ' . implode(' | ', $two['dashboardSql']));
        $this->assertLessThanOrEqual(12, $two['dashboard']);

        foreach (['Charlie Cafe', 'Delta Deli', 'Echo Eats', 'Foxtrot Florist'] as $name) {
            $client = $this->createAgencyManagedClient($workspace, $name, $name . ' Account')['clientBusiness'];
            $this->wallet($client, ['debt_balance_micro' => 5]);
            $this->website($client, 'draft');
            $this->sent($client, 3, '2026-09-01');
            $this->contactsAdded($client, 4, '2026-09-02');
            $this->conversationsStarted($client, 2, '2026-09-02');
        }

        $six = $this->agencyHomeCost($agency->user);

        $this->assertSame($two['dashboard'], $six['dashboard'], 'Per-client flags are one statement for any number of clients.');
        $this->assertSame($two['analytics'], $six['analytics'], 'Tripling the clients must not add a B5 statement.');
        $this->assertSame($two['conversations'], $six['conversations'], 'Tripling the clients must not add a 2B statement.');
    }

    // =================================================================
    // #24 — no query in any dashboard view
    // =================================================================

    public function test_the_dashboard_views_execute_no_query(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Alpha Dental', 'Northwind Agency');
        $second = $this->createAgencyManagedClient($workspace, 'Bravo Bistro', 'Bravo Bistro Account')['clientBusiness'];
        $this->populate($business, 1);
        $this->website($business, 'draft');
        $this->authenticateAs($customer);
        $this->switchToAccount($workspace);

        $agencySnapshot = $this->dashboardFor($customer->user);
        $this->assertSame(DashboardSnapshot::KIND_AGENCY, $agencySnapshot->kind);

        $this->switchTo($workspace, $business)->assertRedirect(route('user.home'));
        $businessSnapshot = $this->dashboardFor($customer->user);
        $this->assertSame(DashboardSnapshot::KIND_BUSINESS, $businessSnapshot->kind);

        $failed = new DashboardSnapshot(DashboardSnapshot::KIND_BUSINESS, 'Business home', 'Alpha Dental', [DashboardSnapshot::BAND_ACTIONS => ['items' => [], 'parentMessage' => null]], [
            DashboardSnapshot::BAND_NEXT_BEST_MOVE, DashboardSnapshot::BAND_ACTIVITY, DashboardSnapshot::BAND_HEADLINES,
        ]);
        $chooser = new DashboardSnapshot(DashboardSnapshot::KIND_CHOOSER, 'Account home', 'Northwind Agency', [DashboardSnapshot::BAND_CHOOSER => [
            'noun' => 'business', 'showWorkspace' => true, 'switchUrl' => route('customer.context.business.switch'),
            'businesses' => [['name' => 'Bravo Bistro', 'workspaceName' => 'Northwind Agency', 'workspace' => $workspace->uid, 'business' => $second->uid]],
        ], DashboardSnapshot::BAND_TEAM_ACCOUNT => ['label' => 'Login as Parent: Pat Owner', 'url' => route('user.home'), 'message' => 'Team member message.']]);
        $zero = new DashboardSnapshot(DashboardSnapshot::KIND_ZERO, 'Account home', 'Northwind Agency', emptyState: [
            'title' => 'Create your first business', 'explanation' => 'Fixture.', 'state' => 'empty',
            'primary' => ['label' => 'Create your first business', 'url' => route('customer.workspaces.index')], 'secondary' => null, 'ownerHint' => null, 'icon' => 'briefcase',
        ]);

        $renders = [
            'business-home' => fn () => view('customer.dashboard.business-home', ['dashboard' => $businessSnapshot])->render(),
            'business-home (every band failed)' => fn () => view('customer.dashboard.business-home', ['dashboard' => $failed])->render(),
            'agency-home' => fn () => view('customer.dashboard.agency-home', ['dashboard' => $agencySnapshot])->render(),
            'chooser' => fn () => view('customer.dashboard.chooser', ['dashboard' => $chooser])->render(),
            'zero' => fn () => view('layouts.partials.empty-state', $zero->emptyState)->render(),
        ];

        foreach ($renders as $name => $render) {
            $html = '';
            $sql = $this->sqlDuring(function () use ($render, &$html) {
                $html = $render();
            });

            $this->assertNotSame('', trim($html), "{$name} rendered.");
            $this->assertSame([], $sql, "{$name} must execute no query: " . implode(' | ', $sql));
        }

        foreach ($this->dashboardViewFiles() as $file) {
            $source = file_get_contents($file);

            foreach (['DB::', '::query(', '::where(', '::find(', 'Auth::', 'auth()', '->count(', '->get(', '->first(', '->pluck(', 'Gate::', '@can'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, "{$file} contains {$forbidden}.");
            }
        }
    }

    // =================================================================
    // #20, #54 — B5 SQL is never duplicated
    // =================================================================

    public function test_no_b5_table_is_queried_from_dashboard_code(): void
    {
        foreach (glob(app_path('Library/Dashboard/*.php')) ?: [] as $file) {
            $source = file_get_contents($file);
            $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source) ?? '';

            $this->assertDoesNotMatchRegularExpression('/\b(table|from|join|leftJoin|rightJoin|joinSub)\(\s*[\'"](reports|campaigns|contacts|contact_groups|automation_executions|tracking_logs)\b/i', $code, "{$file} queries a B5 table.");
            $this->assertDoesNotMatchRegularExpression('/\b(from|join)\s+`?(reports|campaigns|contacts|contact_groups|automation_executions|tracking_logs)\b/i', $code, "{$file} carries raw SQL over a B5 table.");
            $this->assertDoesNotMatchRegularExpression('/use App\\\\Models\\\\(Reports|Campaigns|Contacts|ContactGroups|AutomationExecution)\b/', $source, "{$file} imports a B5 model.");
            $this->assertDoesNotMatchRegularExpression('/\b(Reports|Campaigns|Contacts|ContactGroups|AutomationExecution)::/', $source, "{$file} queries a B5 model.");
        }

        [$customer, $business] = $this->tenant(WorkspacePlanTier::Growth, 'Source Venue', 'Source Account');
        $this->populate($business, 1);
        $this->authenticateAs($customer);
        $context = $this->resolvedContext($customer->user);
        $this->warmShellEntitlements($context);
        Cache::flush();

        $origins = [];
        DB::listen(function ($query) use (&$origins): void {
            if (preg_match(self::B5_TABLES, $query->sql) !== 1) {
                return;
            }

            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $file = str_replace('\\', '/', $frame['file'] ?? '');
                if (str_contains($file, '/app/')) {
                    $origins[] = substr($file, strpos($file, '/app/') + 1);
                    break;
                }
            }
        });

        app(BusinessHomePresenter::class)->present($context, $customer->user);

        $this->assertNotEmpty($origins);
        $this->assertSame(['app/Library/Analytics/BusinessAnalyticsQueries.php'], array_values(array_unique($origins)), 'Every B5-table read is B5\'s own.');
    }

    // -----------------------------------------------------------------

    private function populate(Business $business, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->wallet($business, ['available_balance_micro' => 1000000, 'auto_recharge_threshold_micro' => 5000000]);
            $this->recommendation($business, ['title' => 'Recommendation ' . uniqid()]);
            $this->sent($business, 3, '2026-09-01');
            $this->sent($business, 2, '2026-07-20');
            $this->contactsAdded($business, 2, '2026-09-02');
            $this->conversationsStarted($business, 2, '2026-09-02');
            $this->automationRuns($business, 1, '2026-09-03', 'failed');
            DB::table('campaigns')->insert([
                'uid' => uniqid('', true),
                'user_id' => $business->customer_id,
                'business_id' => $business->id,
                'campaign_name' => 'Campaign ' . uniqid(),
                'message' => 'Hello',
                'sms_type' => 'plain',
                'status' => 'done',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @return array{dashboard: int, analytics: int, conversations: int, entitlement: int, dashboardSql: array<int, string>}
     */
    private function businessHomeCost(User $user, bool $flush = true): array
    {
        $context = $this->resolvedContext($user);
        $this->warmShellEntitlements($context);

        if ($flush) {
            Cache::flush();
        }

        $snapshot = null;
        $sql = $this->sqlDuring(function () use ($context, $user, &$snapshot) {
            $snapshot = app(BusinessHomePresenter::class)->present($context, $user);
        });

        $this->assertInstanceOf(DashboardSnapshot::class, $snapshot);
        $this->assertSame([], $snapshot->failedBands, 'Precondition: every band rendered.');

        return $this->categorise($sql);
    }

    /**
     * @return array{dashboard: int, analytics: int, conversations: int, entitlement: int, dashboardSql: array<int, string>}
     */
    private function agencyHomeCost(User $user): array
    {
        $context = $this->resolvedContext($user);
        $this->warmShellEntitlements($context);
        Cache::flush();

        $snapshot = null;
        $sql = $this->sqlDuring(function () use ($context, $user, &$snapshot) {
            $snapshot = app(AccountHomePresenter::class)->present($context, $user);
        });

        $this->assertSame(DashboardSnapshot::KIND_AGENCY, $snapshot->kind);
        $this->assertSame([], $snapshot->failedBands);

        return $this->categorise($sql);
    }

    /**
     * @param  array<int, string>  $sql
     * @return array{dashboard: int, analytics: int, conversations: int, entitlement: int, dashboardSql: array<int, string>}
     */
    private function categorise(array $sql): array
    {
        $result = ['dashboard' => 0, 'analytics' => 0, 'conversations' => 0, 'entitlement' => 0, 'dashboardSql' => []];

        foreach ($sql as $statement) {
            if (str_contains($statement, 'chat_boxes')) {
                $result['conversations']++;
            } elseif (preg_match(self::B5_TABLES, $statement) === 1 && ! str_contains($statement, 'agency_prospect')) {
                $result['analytics']++;
            } elseif (preg_match(self::SNAPSHOT_ONLY_TABLES, $statement) === 1) {
                $result['entitlement']++;
            } else {
                $result['dashboard']++;
                $result['dashboardSql'][] = $statement;
            }
        }

        return $result;
    }

    /** @return array<int, string> */
    private function dashboardViewFiles(): array
    {
        $files = [resource_path('views/customer/dashboard.blade.php')];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views/customer/dashboard'), \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $files[] = $file->getPathname();
        }

        return $files;
    }
}
