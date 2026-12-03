<?php

use App\Models\WebsiteTemplate;
use Database\Seeders\WebsiteTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Reference templates already installed keep the page manifest they were created with (the installer never rewrites an existing row). The
 * guided Photo Booth setup now collects owner-written legal documents and per-page Gallery/Backdrops sections, which only generate when the
 * template's manifest allows them. This upgrades ONLY the page manifest of an installed reference row that lacks the legal page type, to the
 * current shared manifest (a superset of the old one); nothing else on the row (theme, name, activation) is touched, and rows that already
 * have it are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (WebsiteTemplateSeeder::referenceTemplates() as $definition) {
            $key = (string) $definition['key'];

            if (! in_array($key, WebsiteTemplateSeeder::REFERENCE_KEYS, true)) {
                continue;
            }

            $row = WebsiteTemplate::where('key', $key)->first();

            if ($row === null) {
                continue;
            }

            $current = (array) ($row->page_manifest ?? []);
            $hasLegal = collect($current['pages'] ?? [])->contains(fn ($page) => ($page['page_type'] ?? null) === 'legal');

            if ($hasLegal) {
                continue;
            }

            // Only ever widen: every page type the old manifest had must still be present in the new one.
            $newTypes = collect($definition['page_manifest']['pages'] ?? [])->pluck('page_type')->all();
            $oldTypes = collect($current['pages'] ?? [])->pluck('page_type')->all();

            if (array_diff($oldTypes, $newTypes) !== []) {
                continue;
            }

            $row->forceFill(['page_manifest' => $definition['page_manifest']])->save();
        }
    }

    public function down(): void
    {
        // The widened manifest is a superset; nothing to undo.
    }
};
