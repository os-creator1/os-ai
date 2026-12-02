<?php

namespace Tests\Unit\Website;

use App\Library\Website\GuidedGeneration\PhotoBoothBlueprint;
use PHPUnit\Framework\TestCase;

/** A booth page's own wording edits that booth's card, never the first booth's (whose photos and link the card carries). */
final class BoothCardMatchTest extends TestCase
{
    private function index(array $items, string $uid): ?int
    {
        $method = new \ReflectionMethod(PhotoBoothBlueprint::class, 'boothCardIndex');
        $method->setAccessible(true);

        return $method->invoke(null, $items, $uid);
    }

    public function test_the_card_is_chosen_by_the_pages_own_booth(): void
    {
        $cards = [['name' => 'First', 'service_uid' => 'a'], ['name' => 'Second', 'service_uid' => 'b'], ['name' => 'Third', 'service_uid' => 'c']];

        $this->assertSame(1, $this->index($cards, 'b'), 'the second booth\'s page edits the second booth');
        $this->assertSame(2, $this->index($cards, 'c'));
        $this->assertSame(0, $this->index($cards, ''), 'a page that is not a booth\'s own edits the card shown first');
        $this->assertNull($this->index($cards, 'zzz'), 'a booth that is not among the cards edits nothing');
        $this->assertNull($this->index([], 'a'));
    }
}
