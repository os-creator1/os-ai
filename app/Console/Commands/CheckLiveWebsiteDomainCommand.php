<?php

namespace App\Console\Commands;

use App\Enums\Website\WebsiteDomainStatus;
use App\Library\Website\Domains\LiveDomainCheck;
use App\Models\WebsiteDomain;
use Illuminate\Console\Command;

/** Read only: asks a live custom domain, over public HTTPS, for every page and file its published website needs. */
class CheckLiveWebsiteDomainCommand extends Command
{
    protected $signature = 'website-domains:check-live {domain : An Active custom domain}';

    protected $description = 'Check every page, image, form, sitemap and redirect of a live custom domain (read only).';

    public function handle(LiveDomainCheck $check): int
    {
        $domain = WebsiteDomain::where('domain', strtolower((string) $this->argument('domain')))
            ->where('status', WebsiteDomainStatus::Active->value)
            ->first();

        if ($domain === null) {
            $this->error('That is not an Active custom domain.');

            return self::FAILURE;
        }

        $report = $check->run($domain);

        foreach ($report['failures'] as $failure) {
            $this->error($failure);
        }

        $this->info("{$report['pages']} pages, {$report['files']} files, {$report['form_pages']} pages with a form.");

        if ($report['failures'] !== []) {
            $this->error(count($report['failures']).' problem(s) found.');

            return self::FAILURE;
        }

        $this->info('All checks passed. Still test one real form submission in a browser.');

        return self::SUCCESS;
    }
}
