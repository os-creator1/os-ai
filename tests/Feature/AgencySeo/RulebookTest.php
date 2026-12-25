<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\Rulebook;
use Tests\TestCase;

class RulebookTest extends TestCase
{
    public function test_every_rule_is_complete_and_documented(): void
    {
        $doc = (string) file_get_contents(base_path('docs/seo/LOCAL-SEO-RULEBOOK.md'));
        $this->assertStringContainsString(Rulebook::VERSION, $doc);

        foreach (Rulebook::all() as $id => $rule) {
            $this->assertStringContainsString('### '.$id, $doc, $id.' is missing from the rulebook document');
            foreach (['category', 'priority', 'authority', 'confidence', 'source', 'reason', 'evidence', 'benefit', 'risk', 'permissions', 'action', 'applies_to', 'reviewed_on'] as $key) {
                $this->assertNotEmpty($rule[$key], $id.' has no '.$key);
            }
            $this->assertContains($rule['priority'], ['critical', 'high', 'normal', 'low']);
            $this->assertContains($rule['authority'], ['google_policy', 'expert', 'experimental']);
            $this->assertContains($rule['effect'], ['ranking', 'conversion', 'both', 'compliance', 'measurement']);
            // The word appears only to say there is none.
            $this->assertStringNotContainsStringIgnoringCase('guarantee', str_ireplace(['not a guaranteed', 'not guaranteed'], '', $rule['benefit'].' '.$rule['reason']), $id);
        }
    }

    public function test_rules_used_by_the_planner_exist(): void
    {
        preg_match_all("/\\\$add\('([A-Z]+-[A-Z0-9]+)'/", (string) file_get_contents(app_path('Library/AgencySeo/Planner.php')), $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $id) {
            $this->assertArrayHasKey($id, Rulebook::all());
        }
    }
}
