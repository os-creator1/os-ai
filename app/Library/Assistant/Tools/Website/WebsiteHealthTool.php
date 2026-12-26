<?php

namespace App\Library\Assistant\Tools\Website;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Website\Domains\WebsiteDomainService;
use App\Library\Website\WebsiteHealthChecker;

/** What is missing or broken on the website, and where each custom domain stands, with the DNS records to add. */
final class WebsiteHealthTool extends BaseRead
{
    use SelectsWebsite;

    protected const KEY = 'website_health';

    protected const TITLE = 'Check the website and domain';

    protected const MODULE = 'website';

    protected const PERMISSIONS = ['website'];

    protected const FEATURES = ['website_generation'];

    public function __construct(private readonly WebsiteHealthChecker $health, private readonly WebsiteDomainService $domains)
    {
    }

    public function description(): string
    {
        return 'Website problems (broken links, missing content, unpublished changes) and custom domain connection status with DNS setup steps. No args.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $website = $this->website($context);
        $problems = array_values(array_filter($this->health->check($website)['checks'], fn (array $c): bool => $c['status'] !== WebsiteHealthChecker::OK));
        $domains = $website->domains()->orderByDesc('is_primary')->orderBy('id')->get()->map(function ($d): array {
            $status = $d->status instanceof \BackedEnum ? $d->status->value : (string) $d->status;
            $steps = $this->domains->dnsInstructions($d);

            return ['domain' => (string) $d->domain, 'status' => $status, 'problem' => (string) $d->failure_reason,
                'add_these_dns_records' => $status === 'active' || ! $steps['ready'] ? [] : array_map(fn (array $r): string => $r['type'] . ' ' . $r['host'] . ' → ' . $r['value'], $steps['records'])];
        })->all();
        $url = $this->url($context, 'customer.workspaces.businesses.website.domains.index');

        return new ToolResult(
            $this->key(),
            ['problems' => array_map(fn (array $c): array => ['title' => $c['title'], 'detail' => $c['detail'], 'items' => array_slice($c['items'], 0, 8)], $problems), 'domains' => $domains],
            [['label' => 'Things to fix', 'value' => (string) count($problems)], ['label' => 'Custom domains', 'value' => (string) count($domains)]],
            $url === null ? [] : [['label' => 'Domains', 'url' => $url]],
            blocks: Blocks::list(
                $problems === [] ? null : Blocks::table(['Problem', 'Detail'], array_map(fn (array $c): array => [$c['title'], $c['detail']], $problems), 'Website'),
                $domains === [] ? null : Blocks::table(['Domain', 'Status', 'DNS records to add'], array_map(fn (array $d): array => [$d['domain'], str_replace('_', ' ', $d['status']), implode('; ', $d['add_these_dns_records'])], $domains), 'Domains'),
            ),
        );
    }
}
