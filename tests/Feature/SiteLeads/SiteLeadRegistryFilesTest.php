<?php

namespace Tests\Feature\SiteLeads;

use App\Library\SiteLeads\SiteLeadRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every entry in sites/site-leads.json against the committed site it describes (no database):
 *
 *   - a lead site's entry is usable (it names a business and an origin), and every page of it posts only to its OWN
 *     endpoint, so a lead can never reach another client's business;
 *   - a site without a lead form says so with "leads": false, and none of its pages posts anywhere.
 *
 * An entry that is neither (a site added only to be served from its domain, like vilnius0 was) is caught here instead
 * of being reported as a broken connection in production.
 */
class SiteLeadRegistryFilesTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function entries(): array
    {
        return collect(self::registry()['sites'] ?? [])->keys()->mapWithKeys(fn (string $key) => [$key => [$key]])->all();
    }

    /** @return array<string, mixed> */
    private static function registry(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/sites/site-leads.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, list<string>> page => every site-leads endpoint it names */
    private function endpointsByPage(string $key): array
    {
        $root = base_path('sites/'.$key.'/site');
        $this->assertDirectoryExists($root, $key.': the registry entry has a built site');
        $pages = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'html') {
                preg_match_all('#https?://[^"\'\s<>]*/site-leads/[a-z0-9_-]*#i', (string) file_get_contents($file->getPathname()), $m);
                $pages[substr($file->getPathname(), strlen($root) + 1)] = array_values(array_unique($m[0]));
            }
        }

        return $pages;
    }

    #[DataProvider('entries')]
    public function test_each_entry_matches_what_its_site_posts(string $key): void
    {
        $registry = app(SiteLeadRegistry::class);
        $entry = self::registry()['sites'][$key];
        $own = self::registry()['endpoint'].$key;
        $pages = $this->endpointsByPage($key);

        if (($entry['leads'] ?? true) === false) {
            $this->assertTrue($registry->hostingOnly($key));
            $this->assertNull($registry->find($key), $key.': a hosting-only entry takes no leads');
            $this->assertSame([], array_filter($pages), $key.' is "leads": false, yet a page posts leads');

            return;
        }

        ['site' => $site, 'problem' => $problem] = $registry->inspect($key);
        $this->assertNotNull($site, $key.': the entry cannot take leads ('.$problem.'). A site without a form needs "leads": false.');

        $this->assertNotSame([], $pages['index.html'] ?? [], $key.': the home page has no form posting leads');

        foreach ($pages as $page => $endpoints) {
            foreach ($endpoints as $endpoint) {
                $this->assertSame($own, $endpoint, $key.'/'.$page.' posts leads to another endpoint');
            }
        }
    }

    public function test_an_entry_without_a_business_or_with_leads_off_is_refused_with_its_reason(): void
    {
        config(['site_leads.sites' => [
            'nobusiness' => ['business_name' => 'X', 'origins' => ['https://x.example']],
            'hostonly' => ['leads' => false, 'origins' => ['https://y.example'], 'hosts' => ['y.example']],
            'badpin' => ['business_uid' => 'not a uid!', 'phone' => '+13125550144', 'origins' => ['https://z.example']],
            'noorigin' => ['phone' => '+13125550144', 'origins' => []],
            'fine' => ['phone' => '+13125550144', 'origins' => ['https://w.example']],
        ]]);
        $registry = app(SiteLeadRegistry::class);

        $this->assertStringContainsString('no business_uid and no phone', (string) $registry->inspect('nobusiness')['problem']);
        $this->assertStringContainsString('hosting only', (string) $registry->inspect('hostonly')['problem']);
        $this->assertTrue($registry->hostingOnly('hostonly'));
        $this->assertFalse($registry->hostingOnly('nobusiness'));
        $this->assertStringContainsString('malformed', (string) $registry->inspect('badpin')['problem']);
        $this->assertStringContainsString('origin', (string) $registry->inspect('noorigin')['problem']);
        $this->assertNotNull($registry->find('fine'));
        $this->assertNull($registry->inspect('fine')['problem']);
        $this->assertStringContainsString('not listed', (string) $registry->inspect('missing')['problem']);
    }
}
