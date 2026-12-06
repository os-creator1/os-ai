<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every website gets a short numeric preview code, so a generated site that has no real domain yet can be opened by anyone with the
 * link at `<preview host>/preview{code}` (see Public\WebsitePreviewController). Codes start at five digits and grow only when five-digit
 * codes run out (Website::newPreviewCode()). Existing websites are numbered here.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('preview_code', 12)->nullable()->unique()->after('public_id');
        });

        $used = [];
        DB::table('websites')->whereNull('preview_code')->orderBy('id')->pluck('id')->each(function ($id) use (&$used) {
            for ($digits = 5; $digits <= 12; $digits++) {
                for ($try = 0; $try < 25; $try++) {
                    $code = str_pad((string) random_int(0, (int) (10 ** $digits) - 1), $digits, '0', STR_PAD_LEFT);
                    if (! isset($used[$code]) && ! DB::table('websites')->where('preview_code', $code)->exists()) {
                        $used[$code] = true;
                        DB::table('websites')->where('id', $id)->update(['preview_code' => $code]);

                        return;
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropUnique(['preview_code']);
            $table->dropColumn('preview_code');
        });
    }
};
