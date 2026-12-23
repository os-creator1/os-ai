<?php

namespace App\Library\AgencySeo\Sites;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Content\ContentPublisher;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoSiteChange;
use App\Models\AgencySeoTask;
use App\Models\Business;

/** The page as it would look after a task is approved. Nothing is stored or published. */
final class SitePreview
{
    public function __construct(private readonly SitePublisher $sites, private readonly ContentPublisher $content, private readonly ClientFacts $facts) {}

    public function html(AgencySeoTask $task, Business $business): ?string
    {
        if ($task->action_type === 'site_meta') {
            $site = (string) $task->payload['site'];
            $path = $task->payload['slug'] === 'home' ? '/' : '/'.$task->payload['slug'];
            $kind = $task->payload['field'] === 'title' ? 'title' : 'description';
            $value = ['text' => (string) ($task->proposed_value['v'] ?? '')];
        } elseif ($task->action_type === 'content') {
            $row = AgencySeoContent::query()->where('business_id', $business->id)->where('agency_workspace_id', $task->agency_workspace_id)->where('uid', $task->payload['content'])->first();
            $site = collect($this->facts->staticSites($business))->first(fn ($s) => $this->sites->host($s) !== null);
            if ($row === null || $site === null || $row->type === 'gbp_post') {
                return null;
            }
            $row->body = (string) ($task->proposed_value['v'] ?? $row->body);
            [$path, $kind, $value] = $this->content->destination($row, $business);
        } else {
            return null;
        }
        if (! in_array($site, $this->facts->staticSites($business), true)) {
            return null;
        }
        $path = SiteOverlay::normalize($path);
        $html = $this->sites->rendered($site, $path, new AgencySeoSiteChange(['uid' => 'preview', 'site_key' => $site, 'path' => $path, 'kind' => $kind, 'value' => $value]));
        $host = $this->sites->host($site);
        if ($html === null || $host === null) {
            return $html;
        }
        // Styles and images come from the live site.
        $html = preg_replace('#<base\b[^>]*>#i', '', $html);
        $base = 'https://'.$host.($kind === 'page' ? '/' : rtrim($path, '/').'/');

        return preg_replace_callback('#<head\b[^>]*>#i', fn ($m) => $m[0].'<base href="'.e($base).'">', $html, 1);
    }
}
