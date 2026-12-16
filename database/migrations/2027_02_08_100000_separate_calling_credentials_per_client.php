<?php

use Illuminate\Database\Migrations\Migration;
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
        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->string('client_key', 16)->default('web');
            $table->dropUnique('bvbc_business_user_channel_unique');
            $table->unique(['business_id', 'user_id', 'agency_prospecting_channel_id', 'client_key'], 'bvbc_business_user_channel_client_unique');
        });

        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->unsignedBigInteger('browser_credential_id')->nullable();
            $table->dropUnique('bvcl_call_kind_user_unique');
            $table->unique(['business_voice_call_id', 'kind', 'user_id', 'browser_credential_id'], 'bvcl_call_kind_user_cred_unique');
        });
    }

    public function down(): void
    {
        Schema::table('business_voice_call_legs', function (Blueprint $table): void {
            $table->dropUnique('bvcl_call_kind_user_cred_unique');
            $table->dropColumn('browser_credential_id');
            $table->unique(['business_voice_call_id', 'kind', 'user_id'], 'bvcl_call_kind_user_unique');
        });

        Schema::table('business_voice_browser_credentials', function (Blueprint $table): void {
            $table->dropUnique('bvbc_business_user_channel_client_unique');
            $table->dropColumn('client_key');
            $table->unique(['business_id', 'user_id', 'agency_prospecting_channel_id'], 'bvbc_business_user_channel_unique');
        });
    }
};
