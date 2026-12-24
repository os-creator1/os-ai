<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Business\BusinessGoal;
use App\Enums\Growth\GrowthActionSafetyClass;
use App\Enums\Growth\GrowthCategory;
use App\Enums\Opportunity\OpportunityWorkerKey;
use App\Library\Growth\GrowthMoney;
use App\Library\Growth\GrowthRuleDefinition;
use Closure;

/**
 * The closed list of intelligence rules. All copy is fixed here and every
 * number in a headline comes from the stored evidence.
 */
final class SignalRules
{
    private const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** @return array<int, SignalRule> */
    public static function all(): array
    {
        $n = fn (array $e, string $key = 'count'): int => (int) ($e[$key] ?? 0);
        $p = fn (array $e, string $one, string $many): string => GrowthMoney::plural((int) ($e['count'] ?? 0), $one, $many);
        $money = function (array $e, string $suffix): string {
            $value = GrowthMoney::format($e['value_minor'] ?? null, $e['currency'] ?? null);

            return $value !== null ? ' — ' . $value . ' ' . $suffix . '.' : '.';
        };

        return [
            // Lead management
            self::rule('responses.slow_first_response', 'responses', 'slow_response', GrowthCategory::LeadResponse, 'conversations', 'conversations',
                'Replies are slower than your target', 'The typical time to answer a customer message is above your response target.',
                'Median time from a customer message to your next reply over 30 days.', 'Open inbox', [4, 3, 2, 1.0],
                'A fast first reply is the cheapest way to keep a new customer interested.', 'Replying sooner gives more of these conversations a chance to book.',
                fn (array $e) => 'Your typical reply took ' . $n($e, 'median_minutes') . ' minutes over the last 30 days'
                    . (isset($e['previous_median_minutes']) ? ' (' . $n($e, 'previous_median_minutes') . ' minutes the 30 days before).' : '.'), 8),
            self::rule('responses.missed_calls', 'responses', 'missed_calls', GrowthCategory::LeadResponse, 'conversations', 'conversations',
                'Missed calls with no follow-up', 'Callers reached no one and have not been called or texted back.',
                'Inbound calls recorded as missed with no later call or text to that number.', 'Follow up', [5, 5, 1, 1.0],
                'A missed caller who hears nothing usually calls someone else.', 'Calling or texting back reopens the conversation.',
                fn (array $e) => $p($e, 'missed caller has', 'missed callers have') . ' not been followed up.', 1),
            self::rule('leads.no_next_action', 'leads', 'no_next_action', GrowthCategory::SalesPipeline, 'crm', 'crm.board',
                'Open leads with nothing scheduled next', 'These open deals have no upcoming appointment linked to them.',
                'Contacted open deals with no upcoming linked appointment.', 'Plan the next step', [3, 2, 2, 0.8],
                'Deals without a next step are the ones that quietly stall.', 'A booked next step keeps each deal moving.',
                fn (array $e) => $p($e, 'open lead has', 'open leads have') . ' no next appointment scheduled' . $money($e, 'in potential (not guaranteed) pipeline value'), 3),
            self::rule('leads.missing_information', 'leads', 'missing_information', GrowthCategory::LeadGeneration, 'crm', 'crm.board',
                'Inquiries are missing contact details', 'These open deals lack a linked contact, a name or an email address.',
                'Open deals without a contact, first name or email.', 'Complete details', [2, 2, 2, 1.0],
                'Missing details make follow-up, proposals and reminders harder.', 'Complete records can be followed up by text or email.',
                fn (array $e) => $p($e, 'open lead is', 'open leads are') . ' missing a contact, name or email.', 3),
            self::rule('leads.duplicate_contacts', 'leads', 'duplicate_contacts', GrowthCategory::LeadGeneration, 'contacts', 'people',
                'Possible duplicate contacts', 'The same email address is saved against different phone numbers.',
                'Email addresses that appear under more than one phone number.', 'Review contacts', [2, 1, 2, 0.6],
                'Duplicates split a customer history and can send the same message twice.', 'Merging real duplicates keeps one history per customer.',
                fn (array $e) => $p($e, 'email address appears', 'email addresses appear') . ' under more than one number — check for duplicates.', 8),
            self::rule('leads.event_approaching', 'leads', 'event_approaching', GrowthCategory::SalesPipeline, 'crm', 'crm.board',
                'Event dates are close and the deal is still open', 'The customer\'s event date is coming up and the deal has not been won or lost.',
                'Open deals whose event date falls inside the next two weeks.', 'Close or confirm', [5, 5, 1, 1.0],
                'Once the date passes, the chance to book it is gone.', 'Confirming or closing each one keeps your pipeline honest.',
                fn (array $e) => $p($e, 'open deal has', 'open deals have') . ' an event date within two weeks' . $money($e, 'in potential (not guaranteed) value'), 1),

            // Calendar
            self::rule('schedule.conflicts', 'schedule', 'conflicts', GrowthCategory::Bookings, 'calendar', 'calendar',
                'Upcoming bookings overlap', 'The same staff member is booked twice at the same time.',
                'Scheduled appointments overlapping for one staff member.', 'Open calendar', [5, 5, 2, 1.0],
                'A double booking means one customer is let down on the day.', 'Moving one booking removes the clash.',
                fn (array $e) => $p($e, 'upcoming booking overlaps', 'upcoming bookings overlap') . ' another for the same staff member.', 2),
            self::rule('schedule.outcome_missing', 'schedule', 'outcome_missing', GrowthCategory::Bookings, 'calendar', 'calendar',
                'Past appointments were never closed out', 'These appointments ended but are still marked as scheduled.',
                'Ended appointments still in the scheduled state.', 'Record outcomes', [2, 2, 1, 1.0],
                'Unrecorded outcomes make your booking figures incomplete.', 'Marking them completed or no-show fixes your history.',
                fn (array $e) => $p($e, 'past appointment has', 'past appointments have') . ' no recorded outcome.', 3),
            self::rule('schedule.balance_due_before_booking', 'schedule', 'booking_balance_due', GrowthCategory::Bookings, 'calendar', 'documents',
                'Bookings soon with money or a signature outstanding', 'These upcoming bookings belong to customers with an unsigned or unpaid document.',
                'Appointments in the next week whose contact has an unsigned or unpaid document.', 'Review documents', [4, 5, 1, 0.8],
                'It is much harder to collect or sign after the event.', 'Chasing these now settles them before the date.',
                fn (array $e) => $p($e, 'booking this week has', 'bookings this week have') . ' an unsigned or unpaid document.', 1),
            self::rule('schedule.video_link_failed', 'schedule', 'video_link_failed', GrowthCategory::Bookings, 'calendar', 'calendar',
                'Video meeting links failed to create', 'These upcoming appointments have no working video link.',
                'Upcoming appointments whose video meeting failed.', 'Open calendar', [4, 5, 1, 1.0],
                'The customer will have no way to join.', 'Re-creating the link gets the meeting back on track.',
                fn (array $e) => $p($e, 'upcoming appointment has', 'upcoming appointments have') . ' no working video link.', 1),
            self::rule('schedule.open_high_demand_dates', 'schedule', 'open_demand_days', GrowthCategory::Bookings, 'calendar', 'calendar',
                'Your busiest weekday has open dates', 'Dates on your most-booked weekday in the next four weeks have no booking yet.',
                'Weekday share of the past year of bookings, and upcoming dates with none.', 'See dates', [3, 2, 3, 0.6],
                'This is when customers usually book you.', 'Promoting these dates may fill some of them; nothing is guaranteed.',
                fn (array $e) => $p($e, 'upcoming ' . (self::WEEKDAYS[(int) ($e['weekday'] ?? 0)] ?? 'date') . ' is', 'upcoming ' . (self::WEEKDAYS[(int) ($e['weekday'] ?? 0)] ?? 'date') . 's are')
                    . ' still open (' . $n($e, 'share_percent') . '% of ' . $n($e, 'history') . ' past bookings fell on that day).', 30),

            // Revenue
            self::rule('payments.upcoming_due', 'deadlines', 'upcoming_payments', GrowthCategory::Payments, 'documents', 'documents',
                'Payments are coming due', 'Scheduled payments fall due within the next week.',
                'Pending scheduled payments due in the next 7 days.', 'View payments', [3, 3, 1, 1.0],
                'A heads-up before the due date reduces late payments.', 'A short reminder helps these arrive on time.',
                fn (array $e) => $p($e, 'payment is', 'payments are') . ' due within 7 days' . $money($e, 'expected, not yet received'), 1),

            // Marketing delivery
            self::rule('marketing.sms_delivery_failures', 'responses', 'sms_failures', GrowthCategory::LeadGeneration, 'conversations', 'conversations',
                'Text messages are failing to deliver', 'An unusual share of outgoing texts was confirmed undelivered.',
                'Outgoing texts confirmed failed in the last 30 days.', 'Check numbers', [3, 3, 3, 1.0],
                'Undelivered texts mean customers never see your reply or offer.', 'Cleaning bad numbers and checking sender registration improves delivery.',
                fn (array $e) => $n($e) . ' of ' . $n($e, 'sent') . ' texts (' . $n($e, 'percent') . '%) failed to deliver in the last 30 days.', 20, 'sms_delivery'),

            // Website
            self::rule('website.traffic_drop', 'traffic', 'traffic_drop', GrowthCategory::Website, 'website', 'website',
                'Website traffic has dropped', 'Page views fell compared with the previous four weeks.',
                'Page views in the last 28 days against the 28 days before.', 'Open website', [3, 3, 3, 0.8],
                'Fewer visitors usually means fewer inquiries later.', 'Finding the source that fell lets you act on it.',
                fn (array $e) => 'Website page views fell ' . $n($e, 'percent') . '%: ' . $n($e, 'current') . ' in the last 28 days, ' . $n($e, 'previous') . ' before.', 100, null, OpportunityWorkerKey::Website),
            self::rule('website.form_conversion_drop', 'traffic', 'form_conversion_drop', GrowthCategory::Website, 'website', 'website',
                'Fewer form visitors are sending an inquiry', 'The share of form opens that became an inquiry dropped.',
                'Inquiries divided by form opens, last 28 days against the 28 before.', 'Check your forms', [4, 3, 3, 0.8],
                'The people are arriving; fewer are finishing.', 'Testing the form and shortening it can recover inquiries.',
                fn (array $e) => 'Form completion fell from ' . $n($e, 'previous_percent') . '% to ' . $n($e, 'current_percent') . '% (' . $n($e) . ' opens in the last 28 days).', 20, null, OpportunityWorkerKey::Website),
            self::rule('website.form_silent', 'traffic', 'form_silent', GrowthCategory::Website, 'website', 'website',
                'A website form may be broken', 'Visitors opened your form but no inquiry arrived.',
                'Form opens with zero inquiries over two weeks.', 'Test the form', [5, 5, 1, 0.8],
                'If the form is broken, every inquiry is being lost silently.', 'Submitting a test inquiry shows whether it works.',
                fn (array $e) => 'Your form was opened ' . $n($e) . ' times in ' . $n($e, 'window_days') . ' days with no inquiry received.', 20, null, OpportunityWorkerKey::Website),
            self::rule('website.tracking_missing', 'traffic', 'tracking_missing', GrowthCategory::Website, 'website', 'website',
                'No visits are being recorded', 'A published website has recorded no page views.',
                'Published websites with no recorded page view in two weeks.', 'Open website', [3, 2, 2, 0.6],
                'Without tracking you cannot see whether marketing is working.', 'Restoring tracking brings your traffic figures back.',
                fn (array $e) => 'No page views recorded for your published website in ' . $n($e, 'window_days') . ' days — tracking or the site itself may be down.', 1, null, OpportunityWorkerKey::Website),
            self::rule('website.domain_problem', 'traffic', 'domain_problem', GrowthCategory::Website, 'website', 'website',
                'A website domain is not working', 'Domain verification or setup failed.',
                'Website domains in the failed state.', 'Fix domain', [5, 5, 2, 1.0],
                'Visitors may not be able to reach your website.', 'Correcting the DNS records brings the address back.',
                fn (array $e) => $p($e, 'website domain has', 'website domains have') . ' failed setup.', 1, null, OpportunityWorkerKey::Website),

            // Automation health
            self::rule('integrations.broken', 'integrations', 'broken', GrowthCategory::Connections, 'integrations', 'settings',
                'A connected service stopped working', 'A connection was revoked, expired or restricted.',
                'Connections in a failed, revoked, expired or restricted state.', 'Reconnect', [5, 5, 1, 1.0],
                'Features that depend on this connection are not working.', 'Reconnecting restores syncing.',
                fn (array $e) => 'Reconnect ' . implode(', ', array_map('strval', (array) ($e['providers'] ?? []))) . '.', 1),
            self::rule('automations.inactive_workflows', 'workflows', 'inactive', GrowthCategory::Automations, 'automations', 'automations',
                'Published workflows are not running', 'These workflows have enrolled no one recently.',
                'Published event-triggered workflows with no enrollment in 30 days.', 'Check triggers', [2, 1, 2, 0.6],
                'A quiet workflow may have a trigger that never fires.', 'Checking the trigger confirms it still matches how you work.',
                fn (array $e) => $p($e, 'published workflow has', 'published workflows have') . ' enrolled no one in 30 days.', 1),
            self::rule('automations.duplicate_sends', 'workflows', 'duplicate_sends', GrowthCategory::Automations, 'automations', 'automations',
                'Customers may get the same message twice', 'More than one published workflow sends messages on the same trigger.',
                'Published workflows sharing a trigger and each sending a message.', 'Compare workflows', [4, 3, 2, 0.6],
                'Duplicate messages annoy customers and cost sending credit.', 'Merging or narrowing the workflows removes the overlap.',
                fn (array $e) => $p($e, 'workflow shares', 'workflows share') . ' a trigger and each sends a message — check for duplicates.', 2),
            self::rule('automations.missing_followup', 'workflows', 'missing_followup', GrowthCategory::Automations, 'automations', 'automations',
                'New leads have no automatic follow-up', 'Leads are arriving and no published workflow starts from a new lead.',
                'New deals in 30 days, with no published lead-triggered workflow.', 'Set up follow-up', [3, 2, 3, 0.8],
                'Automatic first replies cover the times you are busy.', 'A follow-up workflow replies for you; you approve it before it runs.',
                fn (array $e) => $n($e) . ' new leads arrived in 30 days with no automatic follow-up workflow.', 10),

            // Google profile
            self::rule('profile.problems', 'profile', 'problems', GrowthCategory::LocalPresence, 'google_business_profile', 'gbp',
                'Google Business Profile needs attention', 'Google reports a profile you do not fully control, or a duplicate listing.',
                'Profiles without voice of merchant or flagged as duplicate.', 'Review profile', [4, 4, 2, 1.0],
                'A profile in this state may not show your changes to searchers.', 'Fixing verification or the duplicate restores control.',
                fn (array $e) => $p($e, 'Google profile needs', 'Google profiles need') . ' attention in Google Business Profile.', 1, null, OpportunityWorkerKey::Seo),
        ];
    }

    /** @param  array{0: int, 1: int, 2: int, 3: float}  $ranks impact, urgency, effort, confidence */
    private static function rule(
        string $key,
        string $domain,
        string $signal,
        GrowthCategory $category,
        string $module,
        string $target,
        string $title,
        string $summary,
        string $evidenceSummary,
        string $actionLabel,
        array $ranks,
        string $why,
        string $expected,
        Closure $headline,
        int $minSample,
        ?string $actionSuffix = null,
        OpportunityWorkerKey $worker = OpportunityWorkerKey::Sales,
    ): SignalRule {
        $slug = str_replace('.', '_', $key);

        return new SignalRule(
            new GrowthRuleDefinition(
                key: $key . ':v1',
                worker: $worker,
                category: $category,
                sourceModule: $module,
                domain: $domain,
                // Findings are per Location where the record has one, otherwise Business-wide.
                scope: in_array($domain, ['leads', 'schedule', 'deadlines', 'profile'], true) ? 'location' : 'business',
                title: $title,
                summary: $summary,
                factKey: $slug,
                evidenceSummary: $evidenceSummary,
                actionKey: 'insight_' . $slug,
                actionLabel: $actionLabel,
                target: $target,
                safetyClass: GrowthActionSafetyClass::ReadOnly,
                weight: 1,
                minSample: $minSample,
                why: $why,
                expected: $expected,
                goalKeys: match ($category) {
                    GrowthCategory::LeadResponse, GrowthCategory::SalesPipeline, GrowthCategory::Payments => [BusinessGoal::SalesFollowup->value],
                    GrowthCategory::LeadGeneration => [BusinessGoal::LeadGeneration->value],
                    GrowthCategory::Website => [BusinessGoal::WebsiteConversion->value],
                    GrowthCategory::LocalPresence => [BusinessGoal::LocalSeo->value],
                    GrowthCategory::Automations, GrowthCategory::Connections => [BusinessGoal::Automation->value],
                    default => [],
                },
                scored: false,
            ),
            $signal,
            $ranks[0],
            $ranks[1],
            $ranks[2],
            $ranks[3],
            $headline,
        );
    }
}
