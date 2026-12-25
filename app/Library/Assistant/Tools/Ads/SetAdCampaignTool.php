<?php

namespace App\Library\Assistant\Tools\Ads;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\GoogleAds\Mutations\GoogleAdsMutationService;
use App\Library\MetaAds\Mutations\MetaAdsMutationService;
use App\Library\Workspace\WorkspaceManagementAuthority;
use App\Models\AssistantActionProposal;
use App\Models\GoogleAdsCampaign;
use App\Models\MetaAdsCampaign;
use Illuminate\Support\Facades\DB;

/** Pause or resume one ad campaign. It changes spending, so it is approved every time and run by the Ads service. */
final class SetAdCampaignTool extends BaseAction
{
    use SelectsAdAccounts;
    use RefusesInDemo;

    protected const KEY = 'set_ad_campaign';

    protected const TITLE = 'Pause or resume an ad campaign';

    protected const MODULE = 'ads';

    protected const RISK = Risk::High;

    protected const FEATURES = ['ads_basic_visibility'];

    public function description(): string
    {
        return 'Pause or resume one ad campaign. args: channel (google|meta), campaign (name), state (pause|resume). Budgets and new campaigns cannot be changed here.';
    }

    public function rules(): array
    {
        return ['channel' => ['required', 'in:google,meta'], 'campaign' => ['required', 'string', 'max:255'], 'state' => ['required', 'in:pause,resume']];
    }

    public function available(AssistantContext $context): bool
    {
        return parent::available($context) && ! $context->entitlements->moduleHidden(\App\Enums\Workspace\WorkspaceMemberModule::Ads);
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $channel = (string) $args['channel'];
        $this->authorise($context, $channel);
        $campaign = $this->campaign($context, $channel, (string) $args['campaign']);
        $resume = $args['state'] === 'resume';
        $label = $channel === 'google' ? 'Google Ads' : 'Meta Ads';

        return new ActionPreview(
            title: ($resume ? 'Resume' : 'Pause') . ' campaign',
            lines: [$this->line('Channel', $label), $this->line('Campaign', (string) $campaign->name), $this->line('Now', (string) ($campaign->status instanceof \BackedEnum ? $campaign->status->value : $campaign->status))],
            effects: [$resume ? 'The campaign starts spending its budget again. The ad platform charges you for it.' : 'The campaign stops delivering and spending until resumed.'],
            recipients: [],
            cost: null,
            resolved: ['channel' => $channel, 'uid' => (string) $campaign->uid, 'resume' => $resume],
            confirmLabel: $resume ? 'Resume spending' : 'Pause',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $status = $this->campaign($context, $resolved['channel'], null, $resolved['uid'])->status;

        return [(string) ($status instanceof \BackedEnum ? $status->value : $status)];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $this->authorise($context, $resolved['channel']);
        $this->campaign($context, $resolved['channel'], null, $resolved['uid']);
        $proposalUid = (string) $resolved['_proposal_uid'];
        $url = $this->url($context, 'customer.workspaces.businesses.ads.overview');

        // The ad platform is called only once the approval is committed.
        DB::afterCommit(function () use ($context, $resolved, $proposalUid, $url): void {
            try {
                if ($resolved['channel'] === 'google') {
                    $service = app(GoogleAdsMutationService::class);
                    $outcome = $resolved['resume'] ? $service->resumeCampaign($context->business, $context->user, $resolved['uid']) : $service->pauseCampaign($context->business, $context->user, $resolved['uid']);
                } else {
                    $service = app(MetaAdsMutationService::class);
                    $outcome = $resolved['resume'] ? $service->resumeCampaign($context->business, $context->workspace, (int) $context->user->id, $resolved['uid']) : $service->pauseCampaign($context->business, $context->workspace, (int) $context->user->id, $resolved['uid']);
                }

                [$ok, $note] = [in_array($outcome->status->value, ['succeeded', 'duplicate_noop'], true), $outcome->message];
            } catch (\Throwable $e) {
                report($e);
                [$ok, $note] = [false, 'The campaign was not changed. Check the Ads page.'];
            }

            AssistantActionProposal::query()->where('uid', $proposalUid)->update(['result' => json_encode(['ok' => $ok, 'message' => $note, 'url' => $url, 'details' => []])]);
        });

        return new ActionOutcome('The change is being sent to the ad platform.', $url);
    }

    private function authorise(AssistantContext $context, string $channel): void
    {
        if (! app(WorkspaceManagementAuthority::class)->mayManage($context->workspace, $channel === 'google' ? 'manage_google_ads' : 'manage_meta_ads')) {
            throw new AssistantActionRefused('not_allowed', 'You are not allowed to change ads for this business.');
        }
    }

    private function campaign(AssistantContext $context, string $channel, ?string $reference, ?string $uid = null): GoogleAdsCampaign|MetaAdsCampaign
    {
        $account = ($channel === 'google' ? $this->googleAccount($context) : $this->metaAccount($context))
            ?? throw new AssistantActionRefused('not_connected', 'No ad account is connected for that channel.');
        $query = ($channel === 'google' ? GoogleAdsCampaign::query()->where('google_ads_account_id', $account->id) : MetaAdsCampaign::query()->where('meta_ads_account_id', $account->id))
            ->where('business_id', $context->business->id);

        if ($uid !== null) {
            return $query->where('uid', $uid)->first() ?? throw new AssistantActionRefused('campaign_gone', 'That campaign is no longer available.');
        }

        $all = $query->orderBy('name')->limit(200)->get();
        $needle = mb_strtolower(trim((string) $reference));
        $matches = $all->filter(fn ($c): bool => mb_strtolower((string) $c->name) === $needle || hash_equals(AssistantHandles::for($context, $channel . '_campaign', (string) $c->uid), (string) $reference));

        return $matches->count() === 1 ? $matches->first() : throw new AssistantMissingInformation(['Which campaign?'], $all->pluck('name')->take(10)->all());
    }
}
