<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Tags: an optional display colour (`#RRGGBB`) on a Business's tag.
 *
 * Backward compatible by construction — a nullable column no existing reader
 * selects, so every current tag keeps working. A tag with no colour is shown in
 * a stable palette colour derived from its id (App\Library\Crm\TagPalette), so
 * existing tags look consistent without a backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tags', 'color')) {
            Schema::table('tags', function (Blueprint $table): void {
                $table->string('color', 7)->nullable()->after('normalized_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tags', 'color')) {
            Schema::table('tags', function (Blueprint $table): void {
                $table->dropColumn('color');
            });
        }
    }
};
