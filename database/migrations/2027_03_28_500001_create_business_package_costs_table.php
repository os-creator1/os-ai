<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Business's own estimate of what delivering one package costs. Kept apart
 * from catalog_items on purpose: nothing that renders a package to a customer
 * reads this table.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('business_package_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('catalog_item_id')->unique()->constrained('catalog_items')->cascadeOnDelete();
            $table->unsignedBigInteger('labor_minor')->nullable();
            $table->unsignedBigInteger('travel_minor')->nullable();
            $table->unsignedBigInteger('consumables_minor')->nullable();
            $table->unsignedBigInteger('service_minor')->nullable();
            $table->unsignedBigInteger('other_minor')->nullable();
            $table->char('currency_code', 3);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_package_costs');
    }
};
