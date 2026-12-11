<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Owner — "Permanently delete account".
 *
 * `mode`         'close' (the original close/delete flow) or 'permanent'.
 * `scope`        the account's STABLE ids captured when the request is opened
 *                ({user_id, workspace_ids, business_ids}). Every later step of a
 *                permanent deletion, including a retry after the email has been
 *                given to another account, is scoped by these ids and never by
 *                the email address.
 * `released_at`  when the login and the email address were released.
 *
 * `platform_account_exclusions` names the stable ids of retained rows (kept only
 * because financial history must survive) that must no longer count as a
 * signup, customer, trial or conversion in the owner's analytics. It is not
 * foreign-keyed: it has to outlive any row it names.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('platform_account_closures', function (Blueprint $table) {
            $table->string('mode', 16)->default('close')->after('state');
            $table->json('scope')->nullable()->after('preflight');
            $table->timestamp('released_at')->nullable()->after('completed_at');
        });

        Schema::create('platform_account_exclusions', function (Blueprint $table) {
            $table->id();
            $table->uuid('closure_uid')->index();
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_account_exclusions');

        Schema::table('platform_account_closures', function (Blueprint $table) {
            $table->dropColumn(['mode', 'scope', 'released_at']);
        });
    }
};
