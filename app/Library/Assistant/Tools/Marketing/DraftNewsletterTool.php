<?php

namespace App\Library\Assistant\Tools\Marketing;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Blocks\DraftsContent;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Newsletters\EmailAssets;
use App\Library\Newsletters\EmailContent;
use App\Models\Newsletter;

/**
 * A DRAFT newsletter. Choosing the audience, scheduling and sending stay on the newsletter page, which shows the
 * recipient count and checks the sender before anything leaves.
 */
final class DraftNewsletterTool extends BaseAction implements DraftsContent
{
    protected const KEY = 'draft_newsletter';

    protected const TITLE = 'Draft a newsletter';

    protected const MODULE = 'marketing';

    protected const PERMISSIONS = ['automations'];

    protected const FEATURES = ['automations'];

    public function __construct(private readonly EmailAssets $assets)
    {
    }

    public function description(): string
    {
        return 'Create a DRAFT newsletter / email campaign (never sent or scheduled). args: name, subject, body (plain text).';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:160'], 'subject' => ['required', 'string', 'min:2', 'max:180'], 'body' => ['required', 'string', 'min:2', 'max:4000']];
    }

    public function blocks(array $args): array
    {
        return [Blocks::draft('email_draft', (string) $args['body'], (string) $args['subject'], $this->key(), $args)];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        return new ActionPreview(
            title: 'Create newsletter draft',
            lines: [$this->line('Name', (string) $args['name']), $this->line('Subject', (string) $args['subject']), $this->line('Text', (string) $args['body'])],
            effects: ['A draft is saved. Nothing is sent or scheduled. Choose recipients and send it from the newsletter page.'],
            recipients: [],
            cost: null,
            resolved: ['name' => trim((string) $args['name']), 'subject' => trim((string) $args['subject']), 'body' => (string) $args['body']],
            confirmLabel: 'Save draft',
        );
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $content = EmailContent::normalize(['mode' => 'simple', 'body' => $resolved['body'], 'blocks' => [], 'theme' => []]);
        $newsletter = Newsletter::query()->create([
            'business_id' => $context->business->id,
            'name' => $resolved['name'],
            'subject' => $resolved['subject'],
            'mode' => $content['mode'],
            'content' => $this->assets->enforceOwnership($context->business, $content),
            'status' => Newsletter::STATUS_DRAFT,
            'timezone' => $context->timezone(),
            'created_by_user_id' => $context->user->id,
        ]);

        $url = $this->url($context, 'customer.workspaces.businesses.newsletters.index');

        return new ActionOutcome('The draft newsletter was saved.', $url === null ? null : rtrim($url, '/') . '/' . $newsletter->uid, ['newsletter_uid' => (string) $newsletter->uid]);
    }
}
