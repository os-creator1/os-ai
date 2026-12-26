<?php

/*
 * Conversational onboarding ("guided setup"). The existing onboarding wizard is untouched: this is a second,
 * opt-in way in, and everything below is off until GUIDED_SETUP_ENABLED is true.
 */
return [
    'enabled' => (bool) env('GUIDED_SETUP_ENABLED', false),

    // Send brand-new signups to guided setup first (they can always choose the classic steps). Existing customers are
    // never redirected.
    'auto_for_new' => (bool) env('GUIDED_SETUP_AUTO_FOR_NEW', false),

    // Optional AI pass over fetched text. Every value it returns must quote the source verbatim or it is dropped.
    // Costs money per use and needs OpenAI to be active; deterministic extraction always runs.
    'ai_extraction_enabled' => (bool) env('GUIDED_SETUP_AI_EXTRACTION_ENABLED', false),

    // Industry playbooks: add a class implementing PlaybookProvider to extend.
    'playbook_providers' => [App\Library\GuidedSetup\Playbooks\PlaybookLibrary::class],

    // Words from photos and scanned PDFs, read on this server with Tesseract (and pdftoppm for PDFs). Where the
    // programs are not installed, those files are simply refused with an explanation.
    'ocr' => [
        'enabled' => (bool) env('GUIDED_SETUP_OCR_ENABLED', true),
        'tesseract' => env('GUIDED_SETUP_TESSERACT_PATH'),
        'pdftoppm' => env('GUIDED_SETUP_PDFTOPPM_PATH'),
        'max_pages' => 5,
        'timeout_seconds' => 45,
        // For all pages of one file together.
        'total_seconds' => 120,
    ],

    'queue' => env('GUIDED_SETUP_QUEUE', 'default'),

    'website' => [
        'max_pages' => 8,
        'max_seconds' => 60,
    ],

    'uploads' => [
        'max_kilobytes' => 4096,
        'max_sources_per_session' => 12,
        'max_text_chars' => 60000,
        'extensions' => ['txt', 'md', 'csv', 'docx', 'pdf'],
    ],

    'agency' => [
        'max_import_rows' => 50,
        // Client accounts set up per press of "Set up selected".
        'apply_batch' => 5,
    ],

    // A discovery still "working" after this long is offered for retry (a lost worker must never strand a setup).
    'stale_discovery_minutes' => 3,
];
