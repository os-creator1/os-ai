<?php

namespace App\Library\AgencySeo;

use App\Library\SiteLeads\StaticSiteHosts;
use App\Models\AgencySeoTask;

/**
 * Approved title/description changes for a hosted static site. The web application never writes into sites/ (that would
 * be a direct production edit that the next deploy overwrites): it produces the site's content/_seo_overrides.json,
 * which each build.py merges over _seo.json, for a developer to commit, rebuild and deploy. Completion is verified by
 * reading the built page, never assumed.
 */
final class StaticSeoPatch
{
    public const FILE = 'content/_seo_overrides.json';

    public function __construct(private readonly StaticSiteAnalyzer $analyzer) {}

    /** True when the site is built by a tools/build.py that reads the overrides file. */
    public function supported(string $site): bool
    {
        $build = $this->analyzer->root($site).'/tools/build.py';

        return is_file($build) && str_contains((string) file_get_contents($build), '_seo_overrides.json');
    }

    /**
     * The full overrides file for a site: what is already committed plus every approved, not yet live change.
     *
     * @param  iterable<AgencySeoTask>  $tasks
     */
    public function contents(string $site, iterable $tasks): string
    {
        $root = $this->analyzer->root($site);
        $overrides = json_decode((string) @file_get_contents($root.'/'.self::FILE), true) ?: [];
        $seo = json_decode((string) @file_get_contents($root.'/content/_seo.json'), true) ?: [];
        $first = is_array(reset($seo)) ? reset($seo) : [];

        foreach ($tasks as $task) {
            if (($task->payload['site'] ?? null) !== $site) {
                continue;
            }
            $key = str_replace('/', '_', (string) $task->payload['slug']);
            $field = $task->payload['field'];
            if ($field === 'description' && array_key_exists('desc', $first)) {
                $field = 'desc';
            }
            $overrides[$key][$field] = (string) ($task->proposed_value['v'] ?? '');
        }
        ksort($overrides);

        return json_encode($overrides, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /** Is the approved value on the built page now? */
    public function live(AgencySeoTask $task): bool
    {
        $slug = $task->payload['slug'] === 'home' ? '' : $task->payload['slug'];
        foreach ($this->analyzer->analyze($task->payload['site'])['pages'] as $page) {
            if ($page['slug'] === $slug) {
                $value = $page[$task->payload['field'] === 'title' ? 'title' : 'meta_description'] ?? '';

                return $value === ($task->proposed_value['v'] ?? null);
            }
        }

        return false;
    }
}
