<?php

namespace App\Library\PlatformOwner\AccountDeletion;

use Illuminate\Database\Query\Builder;

/**
 * The rows that must never be hard-deleted along with a customer account.
 *
 * WHY A LIST AND NOT A HEURISTIC. Financial, provider and audit history is
 * defined by the business and by the law, not by what a foreign key happens to
 * permit. The foreign keys are NOT weakened to make a deletion pass (and none
 * of the cascades below is relied on): if any account-owned row sits in one of
 * these tables, the account cannot be erased, and the lifecycle ends in
 * CLOSED — records retained — instead.
 *
 * Entries are `table => [label, predicate|null]`. A null predicate protects
 * every row; a predicate narrows it (a never-confirmed checkout attempt with no
 * provider identity is not a provider commitment, for example).
 *
 * A table that is absent from the account's reachable graph is ignored, and
 * AccountDeletionSchemaTest pins that every name here still exists, so a
 * rename cannot silently turn protection into a no-op.
 */
final class ProtectedAccountRecords
{
    /**
     * @return array<string, array{0: string, 1: (callable(Builder): void)|null}>
     */
    public static function definitions(): array
    {
        $providerLinked = fn (Builder $q) => $q->where(function (Builder $w) {
            $w->whereNotNull('provider_subscription_id')->orWhereNotNull('provider_customer_id');
        });

        return [
            // Lane A — the Workspace owner's subscription to the platform.
            'platform_subscriptions' => ['Platform subscription with provider history', $providerLinked],
            'platform_subscription_events' => ['Platform subscription events', null],
            'platform_trial_claims' => ['Trial claims (retained to prevent repeat trials)', null],
            'platform_private_offers' => ['Private offers', null],
            'platform_private_offer_redemptions' => ['Private offer redemptions', null],

            // Lane C — a client's subscription to an Agency, on the Agency's Stripe account.
            'agency_client_subscriptions' => ['Agency client subscription with provider history', $providerLinked],
            'agency_client_subscription_events' => ['Agency client subscription events', null],
            'agency_stripe_connections' => ['Agency Stripe connected account', null],

            // Lane B — a Business's own connected Stripe account and its payments.
            'business_stripe_connections' => ['Business Stripe connected account', null],
            'business_payment_events' => ['Business payment events', null],
            'business_document_payments' => ['Document payments', null],
            'business_document_refunds' => ['Document refunds', null],

            // Lane D — usage wallets, ledgers, funding and receipts.
            'payment_provider_customers' => ['Payment provider customer links', null],
            'business_payment_instruments' => ['Stored payment instruments', null],
            'business_usage_ledger_entries' => ['Usage ledger entries', null],
            'business_usage_reservations' => ['Usage reservations', null],
            'business_usage_measurements' => ['Billable usage measurements', null],
            'business_funding_attempts' => ['Wallet funding attempts', null],
            'business_usage_addon_purchases' => ['Add-on purchases', null],
            'business_billing_receipts' => ['Billing receipts', null],
            'additional_business_slot_agreements' => ['Additional-Business slot agreements', null],
            'additional_business_slot_renewal_charges' => ['Slot renewal charges', null],
            'seo_rank_provider_ledger' => ['Provider cost ledger', null],
            'business_usage_wallets' => ['Usage wallet holding a balance or debt', fn (Builder $q) => $q->where(function (Builder $w) {
                $w->where('available_balance_micro', '!=', 0)
                    ->orWhere('refundable_paid_available_micro', '!=', 0)
                    ->orWhere('reserved_balance_micro', '!=', 0)
                    ->orWhere('debt_balance_micro', '!=', 0);
            })],

            // Carrier resources and their history.
            'business_messaging_numbers' => ['Messaging number not yet released to the carrier', fn (Builder $q) => $q->whereNull('released_at')],
            'business_messaging_number_port_out_requests' => ['Number port-out requests', null],
            'business_messaging_number_lifecycle_events' => ['Number lifecycle events', null],

            // Legacy SMS-era billing.
            'invoices' => ['Legacy invoices', null],
            'subscriptions' => ['Legacy subscriptions', null],
            'subscription_transactions' => ['Legacy subscription transactions', null],

            // Audit.
            'platform_admin_actions' => ['Platform Owner audit trail', null],
        ];
    }

    /**
     * Records that name a Workspace or Business by a plain column with NO
     * foreign key (so the database neither blocks nor cascades them), and that
     * must be retained. If any exist for the account, it is closed, not erased.
     *
     * An optional third element narrows which of the account's rows are
     * retained; the rest are not records worth keeping (see ownedPredicates()).
     *
     * @return array<string, array{0: string, 1: array<string, string>, 2?: callable(Builder): void}> table => [label, column => root table, predicate]
     */
    public static function retainedByReference(): array
    {
        return [
            'payment_provider_events' => ['Payment provider events', ['business_id' => 'businesses']],
            'ai_usage_ledger' => ['AI usage ledger', ['workspace_id' => 'workspaces', 'business_id' => 'businesses']],
            'ai_usage_periods' => ['AI usage periods', ['workspace_id' => 'workspaces']],
            'seo_rank_provider_ledger' => ['Provider cost ledger', ['workspace_id' => 'workspaces']],
            'platform_automation_runs' => ['Platform automation runs', ['workspace_id' => 'workspaces', 'business_id' => 'businesses']],
            'platform_account_notes' => ['Platform Owner account notes', ['workspace_id' => 'workspaces', 'business_id' => 'businesses']],
            'legal_acceptances' => ['Legal acceptance records', ['workspace_id' => 'workspaces']],
            'messaging_cost_reconciliations' => ['Messaging cost reconciliations', ['business_id' => 'businesses']],
            'owner_platform_payments' => ['Subscription payment records', ['workspace_id' => 'workspaces']],
            'voice_call_costs' => ['Call cost records', ['business_id' => 'businesses']],

            // Agency SEO money. The PAYER is the Agency, so only the Agency's
            // account retains it: deleting a client never erases, or is blocked
            // by, what an Agency spent working on that client. A released
            // reservation cost nothing and is not a record.
            'agency_seo_spend' => ['Agency SEO spend records', ['agency_workspace_id' => 'workspaces'], self::seoChargedSpend()],
            // An Agency that paid for map scans is not erasable: the cost is moved to its spend ledger before the
            // scans are purged (AccountRecordGraph::keepScanSpend).
            'agency_seo_geo_scans' => ['Agency map scan costs', ['agency_workspace_id' => 'workspaces'],
                fn (Builder $q) => $q->whereRaw('coalesce(agency_seo_geo_scans.actual_micros, agency_seo_geo_scans.reserved_micros) > 0')],
            // The Agency owner's approval for money that was then spent.
            'agency_seo_authorizations' => ['Agency SEO spending approvals', ['agency_workspace_id' => 'workspaces'], self::seoUsedApproval()],
        ];
    }

    /**
     * Operational rows that name a Business by a plain column with no foreign
     * key. They belong to the account and go with it.
     *
     * @return array<string, array<string, string>> table => [column => root table]
     */
    public static function ownedByReference(): array
    {
        return [
            // Children first: recipients before the newsletters they belong to.
            'newsletter_recipients' => ['business_id' => 'businesses'],
            'newsletters' => ['business_id' => 'businesses'],
            'automation_staff_alert_deliveries' => ['business_id' => 'businesses'],
            'business_email_designs' => ['business_id' => 'businesses'],
            'business_email_suppressions' => ['business_id' => 'businesses'],
            'business_voice_browser_credentials' => ['business_id' => 'businesses'],
            'chat_box_notes' => ['business_id' => 'businesses'],
            'free_tool_requests' => ['business_id' => 'businesses'],
            // Agency SEO. Either side of the relationship going away takes the
            // rows that describe it; see ownedPredicates() for what is kept.
            'agency_seo_authorizations' => ['agency_workspace_id' => 'workspaces', 'business_id' => 'businesses'],
            'agency_seo_spend' => ['agency_workspace_id' => 'workspaces', 'business_id' => 'businesses'],
            'gbp_change_notices' => ['agency_workspace_id' => 'workspaces', 'business_id' => 'businesses'],
            'agency_seo_contents' => ['agency_workspace_id' => 'workspaces', 'business_id' => 'businesses'],
            // The Business's own data: cached provider results and the changes
            // published to its hosted site.
            'agency_seo_keyword_metrics' => ['business_id' => 'businesses'],
            'agency_seo_gbp_audits' => ['business_id' => 'businesses'],
            'agency_seo_site_changes' => ['business_id' => 'businesses'],
            'seo_google_metrics' => ['business_id' => 'businesses'],
            'seo_google_properties' => ['business_id' => 'businesses'],
            'mobile_activity_reads' => ['business_id' => 'businesses'],
            'mobile_notification_preferences' => ['business_id' => 'businesses'],
            'outreach_send_slots' => ['business_id' => 'businesses'],
            'owner_temporary_grants' => ['workspace_id' => 'workspaces'],
            'site_lead_forms' => ['business_id' => 'businesses'],
            'website_analytics_campaigns' => ['workspace_id' => 'workspaces'],
            'business_google_operations' => ['business_id' => 'businesses'],
            'business_meta_operations' => ['business_id' => 'businesses'],
            'seo_audit_runs' => ['business_id' => 'businesses'],
            // Per-account assistant rollout rows (workspace 0, "everyone", is never an owned Workspace).
            'grove_rollouts' => ['workspace_id' => 'workspaces'],
        ];
    }

    /**
     * Limits what ownedByReference() may delete in tables that also hold
     * retained records. The complement of the retention predicate, so a row is
     * always exactly one of the two.
     *
     * @return array<string, callable(Builder): void>
     */
    public static function ownedPredicates(): array
    {
        return [
            'agency_seo_spend' => fn (Builder $q) => $q->where('agency_seo_spend.status', 'released'),
            'agency_seo_authorizations' => fn (Builder $q) => $q->whereNot(self::seoUsedApproval()),
        ];
    }

    private static function seoChargedSpend(): \Closure
    {
        return fn (Builder $q) => $q->where('agency_seo_spend.status', '!=', 'released');
    }

    /** An approval under which something was actually charged (or may have been). */
    private static function seoUsedApproval(): \Closure
    {
        return fn (Builder $q) => $q->where(fn (Builder $any) => $any->whereExists(fn (Builder $spend) => $spend->from('agency_seo_spend')
            ->whereColumn('agency_seo_spend.agency_workspace_id', 'agency_seo_authorizations.agency_workspace_id')
            ->whereColumn('agency_seo_spend.kind', 'agency_seo_authorizations.kind')
            ->where('agency_seo_spend.status', '!=', 'released')
            ->where(fn (Builder $w) => $w->whereNull('agency_seo_authorizations.business_id')
                ->orWhereColumn('agency_seo_spend.business_id', 'agency_seo_authorizations.business_id')))
            // Scheduled map scans are charged on the scan itself, not in the spend table.
            ->orWhere(fn (Builder $geo) => $geo->where('agency_seo_authorizations.kind', 'geo_schedule')
                ->whereExists(fn (Builder $scan) => $scan->from('agency_seo_geo_scans')
                    ->whereColumn('agency_seo_geo_scans.agency_workspace_id', 'agency_seo_authorizations.agency_workspace_id')
                    ->where('agency_seo_geo_scans.idempotency_key', 'like', 'sched:%')
                    ->whereRaw('coalesce(agency_seo_geo_scans.actual_micros, agency_seo_geo_scans.reserved_micros) > 0')
                    ->where(fn (Builder $w) => $w->whereNull('agency_seo_authorizations.business_id')
                        ->orWhereColumn('agency_seo_geo_scans.business_id', 'agency_seo_authorizations.business_id')))));
    }
}
