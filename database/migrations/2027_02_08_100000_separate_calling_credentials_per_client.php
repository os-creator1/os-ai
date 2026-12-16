<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One Telnyx telephony credential per CLIENT (web / android / ios), not one per person.
 *
 * Telnyx rings EVERY socket registered on a credential, and a hang-up or reject from any one of them ends the shared call leg for the
 * rest. With one credential for the browser, the Android phone and the iPhone, an outbound "ring my browser first" leg was also
 * delivered (and pushed) to the two phones, and any of them dismissing it ended the call (browser_not_answered, user_busy). Existing rows
 * become the 'web' credential; phones mint their own on next sign-in.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Additive first, then swap the unique keys (new key added BEFORE the old one is dropped, so the legs foreign key always has an
        // index to stand on and no moment exists without uniqueness). Both new keys are supersets of the old ones: existing rows always satisfy them.
        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->string('client_key', 40)->default('web');
        });
        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->unique(['business_id', 'user_id', 'agency_prospecting_channel_id', 'client_key'], 'bvbc_business_user_channel_client_unique');
        });
        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->dropUnique('bvbc_business_user_channel_unique');
        });

        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->unsignedBigInteger('browser_credential_id')->nullable();
        });
        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->unique(['business_voice_call_id', 'kind', 'user_id', 'browser_credential_id'], 'bvcl_call_kind_user_cred_unique');
        });
        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->dropUnique('bvcl_call_kind_user_unique');
        });
    }

    /**
     * Safe rollback: phone credentials (extra rows per person) and extra per-client legs are removed first so the old, narrower unique keys can
     * be restored. The web credentials, and therefore browser calling, are untouched; each phone simply re-mints its credential on its next sign-in
     * under the old code.
     */
    public function down(): void
    {
        DB::table('business_voice_browser_credentials')->where('client_key', '!=', 'web')->delete();
        $dupes = DB::table('business_voice_call_legs')->select(DB::raw('MIN(id) as keep'))->groupBy('business_voice_call_id', 'kind', 'user_id')->pluck('keep');
        DB::table('business_voice_call_legs')->whereNotNull('user_id')->whereNotIn('id', $dupes->all())->delete();

        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->unique(['business_voice_call_id', 'kind', 'user_id'], 'bvcl_call_kind_user_unique');
        });
        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->dropUnique('bvcl_call_kind_user_cred_unique');
        });
        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->dropColumn('browser_credential_id');
        });

        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->unique(['business_id', 'user_id', 'agency_prospecting_channel_id'], 'bvbc_business_user_channel_unique');
        });
        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->dropUnique('bvbc_business_user_channel_client_unique');
        });
        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->dropColumn('client_key');
        });
    }
};
