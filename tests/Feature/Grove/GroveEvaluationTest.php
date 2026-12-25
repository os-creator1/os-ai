<?php

namespace Tests\Feature\Grove;

use App\Library\Assistant\AssistantFastPath;
use App\Library\Assistant\AssistantToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Representative phrasing, typos, vague and unsupported requests (tests/fixtures/grove_evaluation.php).
 *
 * This checks what is decided WITHOUT a model: which requests are answered deterministically, and that the tools a
 * model would need are described to it. It says nothing about how accurately a real model picks among them; that has
 * not been measured.
 */
class GroveEvaluationTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_phrase_is_routed_as_the_corpus_says(): void
    {
        $fast = app(AssistantFastPath::class);
        $registry = app(AssistantToolRegistry::class);
        $resolve = new \ReflectionMethod($fast, 'resolve');
        $failures = [];

        foreach (require base_path('tests/fixtures/grove_evaluation.php') as [$phrase, $kind, $expected]) {
            $hit = $resolve->invoke($fast, $phrase);

            if ($kind === 'deterministic') {
                $got = $hit === null ? 'model' : $hit[0] . (isset($hit[1]['page']) ? ':' . $hit[1]['page'] : '');
                $got === $expected ?: $failures[] = "{$phrase}: expected {$expected}, got {$got}";

                continue;
            }

            // Anything that writes, is vague, or is out of scope must never be answered by pattern matching.
            $hit === null ?: $failures[] = "{$phrase}: must not be answered without a model";

            if ($kind === 'model') {
                $missing = array_diff((array) $expected, $registry->relevantModules($phrase));
                $missing === [] ?: $failures[] = "{$phrase}: tools of " . implode(', ', $missing) . ' would only be named';
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function test_nothing_deterministic_can_change_anything(): void
    {
        $registry = app(AssistantToolRegistry::class);
        $resolve = new \ReflectionMethod(AssistantFastPath::class, 'resolve');

        foreach (require base_path('tests/fixtures/grove_evaluation.php') as [$phrase]) {
            $hit = $resolve->invoke(app(AssistantFastPath::class), $phrase);
            $this->assertTrue($hit === null || $registry->action($hit[0]) === null, $phrase);
        }
    }
}
