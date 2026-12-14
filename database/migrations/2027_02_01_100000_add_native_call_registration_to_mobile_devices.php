<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Native incoming calls. A phone that can be woken by the OS for a call (iOS PushKit VoIP token, Android high-priority FCM
 * token) registers it here. The token is an address, never a credential; it is hidden from serialization and cleared when the
 * session ends. The same token is handed to Telnyx at login so Telnyx's own push delivers the call invite.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->string('voip_provider', 12)->nullable()->after('push_token_hash');
            $table->text('voip_token')->nullable()->after('voip_provider');
            $table->string('voip_token_hash', 64)->nullable()->index()->after('voip_token');
            $table->string('voip_environment', 12)->nullable()->after('voip_token_hash');
            // The Business the phone is signed into Telnyx for. A phone holds ONE credential, so only calls to this Business can wake it.
            $table->string('voip_business_uid', 64)->nullable()->after('voip_environment');
            $table->timestamp('voip_registered_at')->nullable()->after('voip_environment');
        });
    }

    public function down(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->dropColumn(['voip_provider', 'voip_token', 'voip_token_hash', 'voip_environment', 'voip_business_uid', 'voip_registered_at']);
        });
    }
};
