<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_files', function (Blueprint $table): void {
            $table->json('export_contact_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_files', function (Blueprint $table): void {
            $table->dropColumn('export_contact_ids');
        });
    }
};
