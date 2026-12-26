<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Website\Design\BrandColors;
use App\Library\Website\Design\WebsiteLookService;
use App\Library\Website\Domains\WebsiteDomainService;
use App\Library\Website\WebsiteDraftPageService;
use Illuminate\Validation\ValidationException;

/** Site structure and branding: remove a page or section, reorder the menu, change brand colours, add a domain. */
final class ManageWebsiteTool extends BaseAction
{
    use SelectsWebsite;

    protected const KEY = 'manage_website';

    protected const TITLE = 'Change website structure, colours or domain';

    protected const MODULE = 'website';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['website'];

    protected const FEATURES = ['website_generation'];

    public function __construct(private readonly WebsiteDraftPageService $pages, private readonly WebsiteLookService $look, private readonly WebsiteDomainService $domains)
    {
    }

    public function description(): string
    {
        return 'args: op = move_page (page, position: 1 = first in the menu) | delete_page (page) | move_section (page, section, position) | remove_section (page, section) | brand_colors (primary and/or secondary, hex) | add_domain (domain). Section numbers count from 1 down the page.';
    }

    public function rules(): array
    {
        return ['op' => ['required', 'in:move_page,delete_page,move_section,remove_section,brand_colors,add_domain'], 'page' => ['nullable', 'string', 'max:150'], 'section' => ['nullable', 'integer', 'min:1', 'max:60'],
            'position' => ['nullable', 'integer', 'min:1', 'max:60'], 'primary' => ['nullable', 'string', 'max:9'], 'secondary' => ['nullable', 'string', 'max:9'], 'domain' => ['nullable', 'string', 'max:255']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $op = (string) $args['op'];
        $resolved = ['op' => $op];
        $effects = ['Only the draft changes. Your live website is not touched until you publish.'];
        $need = fn (string $key, string $question) => $args[$key] ?? throw new AssistantMissingInformation([$question]);

        if ($op === 'brand_colors') {
            $theme = (array) $this->website($context)->theme;
            $lines = [];

            foreach (['primary' => 'brand_color', 'secondary' => 'secondary_brand_color'] as $arg => $key) {
                if (! empty($args[$arg])) {
                    $resolved[$arg] = BrandColors::normalize((string) $args[$arg]) ?? throw new AssistantMissingInformation(['Give the colour as a code like #1a56db.']);
                    $lines[] = $this->line(ucfirst($arg) . ' colour', ($theme[$key] ?? '(template default)') . ' → ' . $resolved[$arg]);
                }
            }

            if ($lines === []) {
                throw new AssistantMissingInformation(['Which colour? A code like #1a56db.']);
            }
        } elseif ($op === 'add_domain') {
            if (! $this->domains->ready()) {
                throw new AssistantActionRefused('domains_unavailable', 'Custom domains are not available on this platform yet.');
            }

            $resolved['domain'] = strtolower(trim((string) $need('domain', 'Which domain?')));
            $lines = [$this->line('Domain', $resolved['domain'])];
            $effects = ['The domain is added to your website. You then add two DNS records at your domain provider; nothing changes there automatically.'];
        } else {
            $page = $this->onePage($context, (string) $need('page', 'Which page?'));
            $resolved['page_uid'] = (string) $page->uid;
            $lines = [$this->line('Page', (string) $page->title)];

            if ($op === 'delete_page') {
                if ($page->is_home) {
                    throw new AssistantActionRefused('home_page', 'The home page cannot be deleted here. Choose a new home page in the editor first.');
                }

                $effects = ['The page is removed from the draft. This cannot be undone. The live site changes when you publish.'];
            } elseif ($op === 'move_page') {
                $resolved['position'] = (int) $need('position', 'Which position in the menu?');
                $lines[] = $this->line('Menu order', implode(', ', $this->ordered($context)->pluck('title')->all()) . ' → ' . implode(', ', array_map(fn ($p) => $p->title, $this->moved($this->ordered($context)->all(), $page->id, $resolved['position']))));
            } else {
                $sections = array_values((array) $page->sections);
                $number = (int) $need('section', 'Which section number?');
                $section = $sections[$number - 1] ?? throw new AssistantMissingInformation(['That page has ' . count($sections) . ' sections. Which one?']);
                $resolved['section'] = $number;
                $label = str_replace('_', ' ', (string) ($section['type'] ?? 'section'));
                $lines[] = $this->line('Section ' . $number, $label . ($op === 'move_section' ? ' → position ' . ($resolved['position'] = (int) $need('position', 'Where should it move to?')) : ' is removed'));
            }
        }

        return new ActionPreview(title: ucfirst(str_replace('_', ' ', $op)), lines: $lines, effects: $effects, recipients: [], cost: null, resolved: $resolved, confirmLabel: $op === 'delete_page' ? 'Delete page' : 'Save');
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $website = $this->website($context);

        return [(array) $website->theme, $this->ordered($context)->map(fn ($p): array => [$p->uid, $p->sections])->all(), $website->domains()->pluck('domain')->all()];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        try {
            return $this->exclusively($context, fn (): ActionOutcome => $this->apply($context, $resolved));
        } catch (ValidationException $e) {
            throw new AssistantActionRefused('website_refused', (string) collect($e->errors())->flatten()->first());
        }
    }

    private function apply(AssistantContext $context, array $resolved): ActionOutcome
    {
        $website = $this->website($context);

        switch ($resolved['op']) {
            case 'brand_colors':
                isset($resolved['primary']) && $this->look->setBrandColor($website, $resolved['primary']);
                isset($resolved['secondary']) && $this->look->setSecondaryColor($website, $resolved['secondary']);
                break;

            case 'add_domain':
                $this->domains->attach($website, $resolved['domain']);

                return new ActionOutcome('The domain was added. Add the DNS records shown, then we check it automatically.', $this->url($context, 'customer.workspaces.businesses.website.domains.index'));

            case 'delete_page':
                $this->pages->deletePage($website, $this->pageByUid($context, $resolved['page_uid']));
                break;

            case 'move_page':
                $page = $this->pageByUid($context, $resolved['page_uid']);

                foreach ($this->moved($this->ordered($context)->all(), $page->id, $resolved['position']) as $order => $each) {
                    $each->forceFill(['sort_order' => $order])->save();
                }

                break;

            default:
                $page = $this->pageByUid($context, $resolved['page_uid']);
                $sections = array_values((array) $page->sections);
                [$taken] = array_splice($sections, $resolved['section'] - 1, 1);

                if ($resolved['op'] === 'move_section') {
                    array_splice($sections, $resolved['position'] - 1, 0, [$taken]);
                }

                $this->pages->updatePage($website, $page, [
                    'title' => $page->title, 'slug' => $page->slug, 'is_home' => (bool) $page->is_home, 'sections' => $sections,
                    'seo_title' => $page->seo_title, 'meta_description' => $page->meta_description, 'noindex' => (bool) $page->noindex,
                ]);
        }

        return new ActionOutcome('The website draft was saved.', $this->url($context, 'customer.workspaces.businesses.website.preview'));
    }

    private function ordered(AssistantContext $context): \Illuminate\Support\Collection
    {
        return $this->website($context)->pages()->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return array<int, object> the pages with one moved to a 1-based position */
    private function moved(array $pages, int $id, int $position): array
    {
        $index = array_search($id, array_map(fn ($p) => $p->id, $pages), true);
        [$page] = array_splice($pages, (int) $index, 1);
        array_splice($pages, min($position, count($pages) + 1) - 1, 0, [$page]);

        return $pages;
    }
}
