<?php

namespace App\Console\Commands;

use App\Library\Website\Design\ReferenceTemplateInstaller;
use Illuminate\Console\Command;

/**
 * Installs ONLY the three reference Photo Booth website templates, additively. Safe on an existing installation: it creates
 * missing rows and never modifies any existing template (see ReferenceTemplateInstaller). Unlike `db:seed
 * --class=WebsiteTemplateSeeder`, which upserts every template row.
 */
class InstallReferenceWebsiteTemplates extends Command
{
    protected $signature = 'website:install-reference-templates {--dry-run : Report what would be created without writing}';

    protected $description = 'Additively install the three reference Photo Booth website templates (never modifies an existing template).';

    public function handle(ReferenceTemplateInstaller $installer): int
    {
        $dry = (bool) $this->option('dry-run');
        $report = $installer->install($dry);

        foreach ($report['created'] as $key) {
            $this->info(($dry ? 'Would create: ' : 'Created: ') . $key);
        }
        foreach ($report['present'] as $key) {
            if (! in_array($key, $report['created'], true)) {
                $this->line('Already present (left untouched): ' . $key);
            }
        }
        foreach ($report['differs'] as $key => $fields) {
            $this->warn("Existing {$key} differs from the shipped definition (NOT changed): " . implode(', ', $fields));
        }

        if ($report['incompatible'] !== []) {
            foreach ($report['incompatible'] as $key => $fields) {
                $this->error("Existing {$key} has an incompatible configuration: " . implode(', ', $fields) . '. Resolve it manually; nothing was overwritten.');
            }

            return self::FAILURE;
        }

        $this->info($report['created'] === [] ? 'Nothing to install; all three reference templates are present.' : ($dry ? 'Dry run complete; nothing was written.' : 'Reference templates installed.'));

        return self::SUCCESS;
    }
}
