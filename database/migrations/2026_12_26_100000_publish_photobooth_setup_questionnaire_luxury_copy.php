<?php

use App\Models\QuestionnaireDefinition;
use Database\Seeders\PhotoboothWebsiteSetupQuestionnaireSeeder;
use Database\Seeders\PhotoboothWebsiteSetupQuestionnaireV3Seeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The guided Photo Booth setup gained optional wording for the Luxury Photo Booth design (a small line, an introduction and a label around
 * the booths) and a heading hint for setting words in script. The seeder publishes the step tree as the NEXT immutable version; every
 * existing response stays pinned to the version it started on, so in-progress setups, completed responses and generated websites are
 * untouched. Only NEW setups see the new questions.
 */
return new class extends Migration
{
    public function up(): void
    {
        $provisioned = QuestionnaireDefinition::where('key', PhotoboothWebsiteSetupQuestionnaireSeeder::KEY)->first();

        if ($provisioned === null || $provisioned->publishedVersion() === null) {
            return;
        }

        (new PhotoboothWebsiteSetupQuestionnaireV3Seeder())->run();
    }

    public function down(): void
    {
        // Published questionnaire versions are immutable history; nothing to undo.
    }
};
