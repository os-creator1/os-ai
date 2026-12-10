<?php

namespace Tests\Unit\Website;

use App\Library\Website\Seo\WebsiteCrawlFiles;
use App\Library\Website\Seo\WebsitePageLastModified;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class WebsitePageLastModifiedTest extends TestCase
{
    private function page(string $uid, ?string $slug, string $text, bool $home = false): array
    {
        return [
            'uid' => $uid,
            'slug' => $slug,
            'is_home' => $home,
            'title' => 'T '.$uid,
            'seo' => ['seo_title' => null, 'meta_description' => null, 'noindex' => false],
            'sections' => [['type' => 'text', 'data' => ['body' => $text]]],
        ];
    }

    public function test_first_publish_stamps_every_page_with_the_publish_time(): void
    {
        $now = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
        $out = WebsitePageLastModified::stamp(['pages' => [$this->page('a', null, 'x', true), $this->page('b', 'about', 'y')]], null, $now);

        $this->assertSame('2026-12-01T10:00:00+00:00', $out['pages'][0][WebsitePageLastModified::KEY]);
        $this->assertSame('2026-12-01T10:00:00+00:00', $out['pages'][1][WebsitePageLastModified::KEY]);
    }

    public function test_an_unchanged_page_keeps_its_earlier_time_and_a_changed_or_new_page_gets_the_new_one(): void
    {
        $t1 = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
        $t2 = new DateTimeImmutable('2026-12-05T09:30:00+00:00');

        $first = WebsitePageLastModified::stamp(['pages' => [$this->page('a', null, 'x', true), $this->page('b', 'about', 'y')]], null, $t1);
        $second = WebsitePageLastModified::stamp(['pages' => [
            $this->page('a', null, 'x', true),
            $this->page('b', 'about', 'y changed'),
            $this->page('c', 'faq', 'new'),
        ]], $first, $t2);

        $this->assertSame('2026-12-01T10:00:00+00:00', $second['pages'][0][WebsitePageLastModified::KEY]);
        $this->assertSame('2026-12-05T09:30:00+00:00', $second['pages'][1][WebsitePageLastModified::KEY]);
        $this->assertSame('2026-12-05T09:30:00+00:00', $second['pages'][2][WebsitePageLastModified::KEY]);
    }

    public function test_key_order_and_the_stored_time_itself_do_not_count_as_a_change(): void
    {
        $page = $this->page('a', 'about', 'x');
        $reordered = ['sections' => $page['sections'], 'title' => $page['title'], 'uid' => 'a', 'seo' => array_reverse($page['seo'], true), 'is_home' => false, 'slug' => 'about', WebsitePageLastModified::KEY => '2020-01-01T00:00:00+00:00'];

        $this->assertSame(WebsitePageLastModified::contentHash($page), WebsitePageLastModified::contentHash($reordered));
    }

    public function test_a_revision_published_before_stamping_existed_leaves_unchanged_pages_unknown(): void
    {
        $legacy = ['pages' => [$this->page('a', null, 'x', true), $this->page('b', 'about', 'y')]];
        $out = WebsitePageLastModified::stamp(['pages' => [$this->page('a', null, 'x', true), $this->page('b', 'about', 'changed')]], $legacy, new DateTimeImmutable('2026-12-05T09:30:00+00:00'));

        $this->assertNull($out['pages'][0][WebsitePageLastModified::KEY], 'Unchanged since an unstamped revision: not known, so no lastmod.');
        $this->assertSame('2026-12-05T09:30:00+00:00', $out['pages'][1][WebsitePageLastModified::KEY]);
    }

    public function test_the_sitemap_carries_lastmod_only_for_pages_whose_change_time_is_known(): void
    {
        $snapshot = ['pages' => [
            $this->page('a', null, 'x', true) + [WebsitePageLastModified::KEY => '2026-12-01T10:00:00+00:00'],
            $this->page('b', 'about', 'y') + [WebsitePageLastModified::KEY => null],
            $this->page('c', 'faq', 'z') + [WebsitePageLastModified::KEY => 'garbage'],
        ]];

        $xml = WebsiteCrawlFiles::sitemap('example.com', $snapshot, ['https://example.com/blog']);

        $this->assertStringContainsString('<url><loc>https://example.com/</loc><lastmod>2026-12-01T10:00:00+00:00</lastmod></url>', $xml);
        $this->assertStringContainsString('<url><loc>https://example.com/about</loc></url>', $xml);
        $this->assertStringContainsString('<url><loc>https://example.com/faq</loc></url>', $xml);
        $this->assertStringContainsString('<url><loc>https://example.com/blog</loc></url>', $xml);
        $this->assertSame(1, substr_count($xml, '<lastmod>'));
    }
}
