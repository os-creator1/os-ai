<?php

namespace App\Library\Assistant\Tools\Marketing;

use App\Jobs\Newsletters\ProcessNewsletter;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Newsletters\AudienceResolver;
use App\Library\Newsletters\NewsletterService;
use App\Models\Newsletter;
use Illuminate\Support\Carbon;

/** Send or schedule an existing draft campaign, through NewsletterService::confirm (sender, audience and unsubscribe rules). */
final class SendNewsletterTool extends BaseAction
{
    use RefusesInDemo;

    protected const KEY = 'send_newsletter';

    protected const TITLE = 'Send or schedule a campaign';

    protected const MODULE = 'marketing';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly NewsletterService $service)
    {
    }

    public function description(): string
    {
        return 'SEND or SCHEDULE an existing draft newsletter. args: name, group (contact list name, if the draft has none or to change it), send_at (YYYY-MM-DD HH:MM in business time; omit to send now).';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:160'], 'group' => ['nullable', 'string', 'max:120'], 'send_at' => ['nullable', 'date_format:Y-m-d H:i']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $name = mb_strtolower(trim((string) $args['name']));
        $query = fn () => Newsletter::query()->where('business_id', $context->business->id)->where('status', Newsletter::STATUS_DRAFT)->orderByDesc('id');
        $matches = $query()->whereRaw('LOWER(name) = ?', [$name])->limit(8)->get();
        $matches = $matches->isNotEmpty() ? $matches : $query()->whereRaw('LOWER(name) LIKE ?', ['%' . addcslashes($name, '%_\\') . '%'])->limit(8)->get();
        $drafts = $matches->isNotEmpty() ? $matches : $query()->limit(8)->get();

        if ($matches->count() !== 1) {
            throw new AssistantMissingInformation(['Which draft campaign?'], ($matches->isEmpty() ? $drafts : $matches)->pluck('name')->take(8)->values()->all());
        }

        $newsletter = $matches->first();
        $groupId = $newsletter->contact_group_id;

        if (isset($args['group'])) {
            $group = \App\Models\ContactGroups::query()->where('business_id', $context->business->id)->where('name', $args['group'])->first()
                ?? throw new AssistantMissingInformation(["I couldn't find a contact list called \"{$args['group']}\"."]);
            $groupId = $group->id;
        }

        $newsletter->contact_group_id = $groupId;
        $summary = $this->service->summary($newsletter, $context->business, (int) $context->user->id);

        if ($summary['issues'] !== []) {
            throw new AssistantActionRefused('not_ready', implode(' ', $summary['issues']));
        }

        if ((int) $summary['eligible_recipients'] === 0) {
            throw new AssistantActionRefused('no_recipients', 'Nobody on that list can receive email, so there is nothing to send.');
        }

        $sendAt = $this->sendAt($context, $args['send_at'] ?? null);
        $recipients = (int) $summary['eligible_recipients'];

        return new ActionPreview(
            title: $sendAt === null ? 'Send campaign now' : 'Schedule campaign',
            lines: [
                $this->line('Campaign', (string) $newsletter->name), $this->line('Subject', (string) $newsletter->subject), $this->line('From', (string) $summary['sender']),
                $this->line('List', (string) \App\Models\ContactGroups::query()->where('business_id', $context->business->id)->whereKey($groupId)->value('name')),
                $this->line('Recipients', (string) $recipients), $this->line('When', $sendAt === null ? 'Now' : $args['send_at'] . ' (' . $context->timezone() . ')'),
            ],
            effects: array_merge(['Unsubscribed and invalid addresses are skipped.'], $sendAt === null ? [] : ['A scheduled campaign goes to the list as it is when it sends.'], $summary['warnings']),
            recipients: [$recipients . ' contacts'],
            cost: null,
            resolved: ['newsletter_uid' => (string) $newsletter->uid, 'group_id' => (int) $groupId, 'send_at' => $args['send_at'] ?? null],
            confirmLabel: $sendAt === null ? 'Send' : 'Schedule',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $newsletter = $this->draft($context, (string) $resolved['newsletter_uid']);
        $newsletter->contact_group_id = (int) $resolved['group_id'];
        $summary = $this->service->summary($newsletter, $context->business, (int) $context->user->id);

        // Who would receive it, not just how many: a swapped address must not ride on an old approval.
        $recipients = array_map(
            fn (array $r): string => $r['contact_id'] . ':' . $r['email'] . ':' . (int) ($r['suppressed'] ?? false),
            app(AudienceResolver::class)->resolve($context->business, (int) $resolved['group_id'], true)['recipients'],
        );
        sort($recipients);

        return [$newsletter->subject, $newsletter->content, $summary['sender'], hash('sha256', implode('|', $recipients))];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $newsletter = $this->draft($context, (string) $resolved['newsletter_uid']);
        $newsletter->forceFill(['contact_group_id' => (int) $resolved['group_id']])->save();
        $sendAt = $this->sendAt($context, $resolved['send_at']);

        try {
            $confirmed = $this->service->confirm($newsletter, $context->business, $sendAt, (int) $context->user->id);
        } catch (\InvalidArgumentException $e) {
            throw new AssistantActionRefused('not_ready', $e->getMessage());
        }

        if ($sendAt === null) {
            ProcessNewsletter::dispatch((int) $confirmed->id)->afterCommit();
        }

        $url = $this->url($context, 'customer.workspaces.businesses.newsletters.index');

        return new ActionOutcome($sendAt === null ? 'The campaign is being sent.' : 'The campaign is scheduled.', $url === null ? null : rtrim($url, '/') . '/' . $newsletter->uid);
    }

    private function sendAt(AssistantContext $context, ?string $local): ?Carbon
    {
        if ($local === null) {
            return null;
        }

        $at = Carbon::createFromFormat('Y-m-d H:i', $local, $context->timezone());

        if ($at->lte(now()->addMinute())) {
            throw new AssistantActionRefused('past', 'Choose a send time in the future, or send now.');
        }

        return $at->utc();
    }

    private function draft(AssistantContext $context, string $uid): Newsletter
    {
        return Newsletter::query()->where('business_id', $context->business->id)->where('uid', $uid)->where('status', Newsletter::STATUS_DRAFT)->first()
            ?? throw new AssistantActionRefused('not_draft', 'That campaign is no longer a draft, so nothing was sent.');
    }
}
