<?php

namespace Tests\Feature\Snippets;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Runs the composer's delayed-response regression (real core.js + composer.js in Chromium, fetch held by hand). */
class SnippetComposerStaleJsTest extends TestCase
{
    public function test_the_composer_ignores_stale_async_results_with_a_positive_count(): void
    {
        $node = (new Process(['node', '--version']));
        $node->run();

        if (! $node->isSuccessful()) {
            $this->markTestSkipped('node is not installed on this machine.');
        }

        $run = new Process(['node', '--test', '--test-reporter=spec', 'tests/Js/snippets-composer-stale.test.cjs'], base_path(), null, null, 120);
        $run->run();
        $output = $run->getOutput() . $run->getErrorOutput();

        $this->assertTrue($run->isSuccessful(), $output);
        $this->assertMatchesRegularExpression('/^ℹ tests ([1-9]\d*)$/m', $output, 'a zero-test success is a failure');
        $this->assertMatchesRegularExpression('/^ℹ fail 0$/m', $output);
    }
}
