<?php

namespace Tests\Feature\Seo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BacklinksSchemaSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_backlink_tables_exist(): void
    {
        foreach (['seo_backlink_venues', 'seo_backlink_pages', 'seo_backlink_opportunities', 'seo_backlink_requests'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
    }
}
