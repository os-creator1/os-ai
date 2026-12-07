<?php

namespace Tests\Unit\Coo;

use App\Enums\Dashboard\AttentionType;
use App\Library\Coo\NextBestMove;
use App\Library\Coo\NextBestMoveSelector;
use App\Library\ViewAs\ViewAsProhibitedActions;
use PHPUnit\Framework\TestCase;

/** The backlink variant of the Next Step slots into the locked order without moving anything else. */
class NextBestMoveBacklinkTest extends TestCase
{
    public function test_without_a_backlink_nothing_changes(): void
    {
        $selector = new NextBestMoveSelector();

        $this->assertSame('opportunity', $selector->selectPoolKey([], true));
        $this->assertSame('website_unpublished', $selector->selectPoolKey([AttentionType::WebsiteUnpublished], false));
        $this->assertNull($selector->selectPoolKey([], false));
    }

    public function test_a_backlink_ranks_after_urgent_attention_and_before_the_general_queue(): void
    {
        $selector = new NextBestMoveSelector();

        $this->assertSame(NextBestMove::KIND_BACKLINK, $selector->selectPoolKey([], false, true));
        $this->assertSame(NextBestMove::KIND_BACKLINK, $selector->selectPoolKey([AttentionType::WebsiteUnpublished], true, true));

        foreach (NextBestMoveSelector::BEFORE_OPPORTUNITIES as $urgent) {
            $this->assertSame($urgent->value, $selector->selectPoolKey([$urgent], true, true));
        }
    }

    public function test_backlink_writes_are_prohibited_while_viewing_as_a_client(): void
    {
        $this->assertContains('customer.workspaces.businesses.seo.backlinks.', ViewAsProhibitedActions::NON_GET_PROHIBITED_PREFIXES);
    }
}
