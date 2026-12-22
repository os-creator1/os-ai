<?php

    use App\Http\Middleware\EnsureUserIsAdministrator;

    /*
     * All routes for admin portal
     *
     * Item Name: Ultimate SMS - Bulk SMS Application For Marketing
     * Author: Codeglen
     * Author URL: https://codecanyon.net/user/codeglen
     */

    // Retired inherited dashboard: `/dashboard` only redirects to the user's current landing page (see AdminBaseController).
    Route::get('/dashboard', 'AdminHomeController@index')->name('home');
    Route::get('/staff-home', 'AdminHomeController@staffHome')->name('staff-home');

    /*
    |--------------------------------------------------------------------------
    | Customer module
    |--------------------------------------------------------------------------
    |
    | Route for Customer module
    |
    */

    Route::post('customers/search', 'CustomerController@search')->name('customers.search');
    Route::get('customers/import', 'CustomerController@import')->name('customers.import');
    Route::post('customers/import', 'CustomerController@importPost');
    Route::get('customers/download-customer-sample-file', 'CustomerController@downloadCustomerSampleFile')->name('customers.download_customer_sample_file');
    Route::post('customers/import-mapping', 'CustomerController@importMapping')->name('customers.import-mapping');
    Route::post('customers/import-run', 'CustomerController@importRun')->name('customers.import-run');
    Route::get('customers/export', 'CustomerController@export')->name('customers.export');
    Route::get('customers/{customer}/show', 'CustomerController@show')->name('customers.show');
    Route::get('customers/{customer}/impersonate', 'CustomerController@impersonate')->name('customers.login_as');
    Route::get('customers/{customer}/assign-plan', 'CustomerController@show')->name('customers.assign_plan');
    Route::get('customers/{customer}/avatar', 'CustomerController@avatar')->name('customers.avatar');
    Route::post('customers/{customer}/avatar', 'CustomerController@updateAvatar');
    Route::post('customers/{customer}/remove-avatar', 'CustomerController@removeAvatar');
    Route::post('customers/{customer}/add-unit', 'CustomerController@addUnit')->name('customers.add_unit');
    Route::post('customers/{customer}/remove-unit', 'CustomerController@removeUnit')->name('customers.remove_unit');
    Route::post('customers/{customer}/update-information', 'CustomerController@updateInformation')->name('customers.update_information');
    Route::post('customers/{customer}/permissions', 'CustomerController@permissions')->name('customers.permissions');
    Route::post('customers/{customer}/active', 'CustomerController@activeToggle')->name('customers.active');
    Route::post('customers/batch_action', 'CustomerController@batchAction')->name('customers.batch_action');

    Route::resource('customers', 'CustomerController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*Version 3.7*/

    Route::post('customers/{customer}/pricing', 'CustomerController@pricing')->name('customers.pricing');
    Route::get('customers/{customer}/coverage', 'CustomerController@coverage')->name('customers.coverage');
    Route::post('customers/{customer}/coverage', 'CustomerController@postCoverage');

    Route::get('customers/{customer}/edit-coverage/{coverage}', 'CustomerController@editCoverage')->name('customers.edit_coverage');
    Route::post('customers/{customer}/edit-coverage/{coverage}', 'CustomerController@editCoveragePost');

    Route::post('customers/{customer}/coverage/{coverage}/active', 'CustomerController@activeCoverageToggle')->name('customers.coverage.active');
    Route::post('customers/{customer}/coverage/{coverage}/delete', 'CustomerController@deleteCoverage')->name('customers.coverage.delete');

    /*Version 3.8*/
    Route::post('customers/{customer}/sending-server', 'CustomerController@addSendingServer')->name('customers.sending-server');
    Route::post('customers/{customer}/delete-sending-server', 'CustomerController@deleteSendingServer')->name('customers.sending-server.delete');
    Route::post('customers/{customer}/dlt-entity-id', 'CustomerController@dltEntityId')->name('customers.dlt-entity-id');
    Route::post('customers/{customer}/dlt-telemarketer-id', 'CustomerController@dltTelemarketerId')->name('customers.dlt-telemarketer-id');

    /*
    |--------------------------------------------------------------------------
    | Subscription module
    |--------------------------------------------------------------------------
    |
    | Route for Subscription module
    |
    */

    Route::post('subscriptions/search', 'SubscriptionController@search')->name('subscriptions.search');
    Route::post('subscriptions/{subscription}/approve-pending', 'SubscriptionController@approvePending')->name('subscriptions.approve_pending');
    Route::post('subscriptions/{subscription}/reject-pending', 'SubscriptionController@rejectPending')->name('subscriptions.reject_pending');
    Route::post('subscriptions/{subscription}/cancel', 'SubscriptionController@cancel')->name('subscriptions.cancel');
    Route::get('subscriptions/{subscription}/logs', 'SubscriptionController@logs')->name('subscriptions.logs');
    Route::post('subscriptions/batch_action', 'SubscriptionController@batchAction')->name('subscriptions.batch_action');

    Route::resource('subscriptions', 'SubscriptionController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Currency module
    |--------------------------------------------------------------------------
    |
    | Route for Currency module
    |
    */

    Route::post('currencies/search', 'CurrencyController@search')->name('currencies.search');
    Route::get('currencies/export', 'CurrencyController@export')->name('currencies.export');
    Route::get('currencies/{currency}/show', 'CurrencyController@show')->name('currencies.show');
    Route::post('currencies/{currency}/active', 'CurrencyController@activeToggle')->name('currencies.active');
    Route::post('currencies/batch_action', 'CurrencyController@batchAction')->name('currencies.batch_action');

    Route::resource('currencies', 'CurrencyController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Sending servers module
    |--------------------------------------------------------------------------
    |
    | Route for Sending servers module
    |
    */

    Route::post('sending-servers/search', 'SendingServerController@search')->name('sending-servers.search');
    Route::get('sending-servers/select', 'SendingServerController@select')->name('sending-servers.select');
    Route::get('sending-servers/create/{type}', 'SendingServerController@create')->name('sending-servers.create');
    Route::get('sending-servers/export', 'SendingServerController@export')->name('sending-servers.export');
    Route::get('sending-servers/{server}/show', 'SendingServerController@show')->name('sending-servers.show');
    Route::post('sending-servers/{server}/active', 'SendingServerController@activeToggle')->name('sending-servers.active');
    Route::post('sending-servers/custom-server/create', 'SendingServerController@addCustomServer')->name('sending-servers.add.custom');
    Route::post('sending-servers/custom-server/update/{sending_server}', 'SendingServerController@updateCustomServer')->name('sending-servers.update.custom');
    Route::post('sending-servers/batch_action', 'SendingServerController@batchAction')->name('sending-servers.batch_action');

    /*For WhatSender Only*/

    Route::get('sending-servers/{server}/devices', 'SendingServerController@devices')->name('sending-servers.devices');
    Route::post('sending-servers/{server}/reboot', 'SendingServerController@reboot')->name('sending-servers.reboot');
    Route::post('sending-servers/{server}/reset', 'SendingServerController@reset')->name('sending-servers.reset');
    Route::post('sending-servers/{server}/scan', 'SendingServerController@scan')->name('sending-servers.scan');
    Route::post('sending-servers/{server}/sync', 'SendingServerController@sync')->name('sending-servers.sync');
    Route::post('sending-servers/{server}/start', 'SendingServerController@start')->name('sending-servers.start');

    /*WhatSender Route End here*/

    Route::resource('sending-servers', 'SendingServerController', [
        'only' => ['index', 'store', 'update', 'destroy'],
    ]);

    /*Version 3.13*/
    Route::get('sending-servers/{server}/billing', 'SendingServerController@billing')->name('sending-servers.billing');
    Route::post('sending-servers/{server}/coverage', 'SendingServerController@coverage')->name('sending-servers.coverage');
    Route::get('sending-servers/{server}/add-coverage', 'SendingServerController@addCoverage')->name('sending-servers.add-coverage');
    Route::post('sending-servers/{server}/add-coverage', 'SendingServerController@postAddCoverage');
    Route::get('sending-servers/{server}/edit-coverage/{country}', 'SendingServerController@editCoverage')->name('sending-servers.edit-coverage');
    Route::post('sending-servers/{server}/edit-coverage/{country}', 'SendingServerController@editCoveragePost');
    Route::post('sending-servers/{server}/coverage/{coverage}/active', 'SendingServerController@activeCoverageToggle')->name('sending-servers.coverage.active');
    Route::post('sending-servers/{server}/coverage/{coverage}/delete', 'SendingServerController@deleteCoverage')->name('sending-servers.coverage.delete');
    Route::post('sending-servers/{server}/coverage-bulk-actions', 'SendingServerController@coverageBulkActions')->name('sending-server.coverage-bulk-actions');


//Plan For Plan module
    /**
     * Plan details
     * 1. Name of plan
     * 2. Price for plan
     * 3. description (optional)
     * 4. Billing cycle (Daily, Monthly, yearly, custom - [integer amount with day, week, month, year]
     * 5. Currency
     * 6. Billing Information (optional)
     *
     * Quota
     * 1. SMS Sending Credits
     * 2. Max List/Phone book
     * 3. Max Subscriber
     * 4. Max subscriber per list
     *
     * Plan features
     * 1. Customer can import list
     * 2. Customer can export list
     * 3. Customer can use API
     * 4. Customer can create own sending server
     * 5. Customer can create sub-accounts
     * 6. Customer can delete sms history
     * 7. Add Previous sms balance on next subscription
     * 8. Sender ID Verification
     *
     * Pricing
     * 1. Coverage country
     * 2. plain, voice, mms, whatsapp message price
     *
     *Speed Limit
     * 1. Set a limit [unlimited, 100 sms per minute, 10000 sms per hour, 10000 sms per hour, 10,000 sms per day, 50,000 sms per day, custom - Sending Credits - Time Value - Time unit]
     * 2. Max Number of processes [1,2,3]
     *
     * Sending Servers
     * 1. Add multiple sending server (Rotate sending server when message will send)
     * 2. Set probability
     */
    Route::post('plans/search', 'PlanController@search')->name('plans.search');
    Route::get('plans/export', 'PlanController@export')->name('plans.export');
    Route::get('plans/{plan}/show', 'PlanController@show')->name('plans.show');
    Route::post('plans/{plan}/active', 'PlanController@activeToggle')->name('plans.active');
    Route::post('plans/{plan}/settings', 'PlanController@settingFeatures')->name('plans.settings.features');
    Route::post('plans/{plan}/speed-limit', 'PlanController@updateSpeedLimit')->name('plans.settings.speed-limit');
    Route::post('plans/{plan}/pricing', 'PlanController@updatePricing')->name('plans.settings.pricing');
    Route::get('plans/{plan}/coverage', 'PlanController@addCoverage')->name('plans.settings.coverage');
    Route::post('plans/{plan}/coverage', 'PlanController@addCoveragePost');
    Route::post('plans/{plan}/search', 'PlanController@searchCoverage')->name('plans.settings.search_coverage');
    Route::get('plans/{plan}/edit-coverage/{coverage}', 'PlanController@editCoverage')->name('plans.settings.edit_coverage');
    Route::post('plans/{plan}/edit-coverage/{coverage}', 'PlanController@editCoveragePost');
    Route::post('plans/{plan}/coverage/{coverage}/active', 'PlanController@activeCoverageToggle')->name('plans.coverage.active');
    Route::post('plans/{plan}/coverage/{coverage}/delete', 'PlanController@deleteCoverage')->name('plans.coverage.delete');

    Route::post('plans/{plan}/copy', 'PlanController@copy')->name('plans.copy');
    Route::post('plans/batch_action', 'PlanController@batchAction')->name('plans.batch_action');

    Route::resource('plans', 'PlanController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*Version 3.5*/
    Route::post('plans/{plan}/sender-id', 'PlanController@updateSenderID')->name('plans.settings.sender_id');

    /*Version 3.9*/
    Route::post('plans/{plan}/update-credit-price', 'PlanController@updateCreditPrice')->name('plans.settings.update-credit-price');
    Route::get('plans/{plan}/add-credit-price-field', 'PlanController@addCreditPriceField')->name('plans.settings.add-credit-price-field');
    Route::post('plans/{plan}/delete-credit-price/{field_id}', 'PlanController@deleteCreditPrice')->name('plans.settings.delete-credit-price');


    /*Version 3.12*/
    Route::post('plans/{plan}/coverage-bulk-actions', 'PlanController@coverageBulkActions')->name('plans.coverage-bulk-actions');
    Route::post('plans/calculate-sms-units', 'PlanController@calculateSMSUnits')->name('plans.calculate.sms.units');
    Route::post('plans/calculate-sms-price', 'PlanController@calculateSMSPrice')->name('plans.calculate.sms.price');

    /*
    |--------------------------------------------------------------------------
    | Keywords module
    |--------------------------------------------------------------------------
    |
    | Route for Keywords module
    |
    */

    Route::post('keywords/search', 'KeywordController@search')->name('keywords.search');
    Route::get('keywords/export', 'KeywordController@export')->name('keywords.export');
    Route::get('keywords/{keyword}/show', 'KeywordController@show')->name('keywords.show');
    Route::post('keywords/{keyword}/remove-mms', 'KeywordController@removeMMS')->name('keywords.remove-mms');
    Route::post('keywords/batch_action', 'KeywordController@batchAction')->name('keywords.batch_action');

    Route::resource('keywords', 'KeywordController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Sender id module
    |--------------------------------------------------------------------------
    |
    | Route for sender id and sender id plan module
    |
    */

    Route::post('senderid/search', 'SenderIDController@search')->name('senderid.search');
    Route::get('senderid/export', 'SenderIDController@export')->name('senderid.export');
    Route::get('senderid/{senderid}/document', 'SenderIDController@document')->name('senderid.document');
    Route::get('senderid/{senderid}/show', 'SenderIDController@show')->name('senderid.show');
    Route::post('senderid/batch_action', 'SenderIDController@batchAction')->name('senderid.batch_action');
    Route::resource('senderid', 'SenderIDController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    Route::get('senderid/plan', 'SenderIDController@plan')->name('senderid.plan');
    Route::post('senderid/search-plan', 'SenderIDController@searchPlan')->name('senderid.search_plan');
    Route::get('senderid/create-plan', 'SenderIDController@createPlan')->name('senderid.create_plan');
    Route::post('senderid/store-plan', 'SenderIDController@storePlan')->name('senderid.store_plan');
    Route::post('senderid/delete-plan/{plan}', 'SenderIDController@deletePlan')->name('senderid.delete_plan');
    Route::post('senderid/delete-batch-plan', 'SenderIDController@deleteBatchPlan')->name('senderid.delete_batch_plan');

    //Version 3.11

    Route::put('senderid/{senderid}/update-status', 'SenderIDController@updateStatus')->name('senderid.update_status');

    //Version 3.13

    /*
    |--------------------------------------------------------------------------
    | Block Sender ID
    |--------------------------------------------------------------------------
    |
    | These routes works with Block Sender IDs.
    |
    */

    Route::post('block-senderid/search', 'BlockSenderIdController@search')->name('block-senderid.search');
    Route::get('block-senderid/export', 'BlockSenderIdController@export')->name('block-senderid.export');
    Route::post('block-senderid/batch_action', 'BlockSenderIdController@batchAction')->name('block-senderid.batch_action');
    Route::resource('block-senderid', 'BlockSenderIdController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Phone number module
    |--------------------------------------------------------------------------
    |
    | Route for phone number module
    |
    */

    Route::post('phone-numbers/search', 'PhoneNumberController@search')->name('phone-numbers.search');
    Route::get('phone-numbers/export', 'PhoneNumberController@export')->name('phone-numbers.export');
    Route::get('phone-numbers/{number}/show', 'PhoneNumberController@show')->name('phone-numbers.show');
    Route::post('phone-numbers/batch_action', 'PhoneNumberController@batchAction')->name('phone-numbers.batch_action');
    Route::resource('phone-numbers', 'PhoneNumberController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

// Template tags Module Routes
    Route::post('tags/search', 'TemplateTagsController@search')->name('tags.search');
    Route::get('tags/export', 'TemplateTagsController@export')->name('tags.export');
    Route::get('tags/{tag}/show', 'TemplateTagsController@show')->name('tags.show');
    Route::post('tags/{tag}/active', 'TemplateTagsController@activeToggle')->name('tags.active');
    Route::post('tags/batch_action', 'TemplateTagsController@batchAction')->name('tags.batch_action');
    Route::resource('tags', 'TemplateTagsController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*
    |-------------------------------------------------------------------------
    | Security module
    |-------------------------------------------------------------------------
    |
    | working with blacklists and spam word features in this module
    |
    */

// Blacklists Module Routes
    Route::post('blacklists/search', 'BlacklistsController@search')->name('blacklists.search');
    Route::get('blacklists/export', 'BlacklistsController@export')->name('blacklists.export');
    Route::post('blacklists/batch_action', 'BlacklistsController@batchAction')->name('blacklists.batch_action');
    Route::resource('blacklists', 'BlacklistsController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

// Spam word Module Routes
    Route::post('spam-word/search', 'SpamWordController@search')->name('spam-word.search');
    Route::get('spam-word/export', 'SpamWordController@export')->name('spam-word.export');
    Route::post('spam-word/batch_action', 'SpamWordController@batchAction')->name('spam-word.batch_action');
    Route::resource('spam-word', 'SpamWordController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Administrator Module
    |--------------------------------------------------------------------------
    |
    | working with different types of admin and associate admin role
    |
    */

//Admin Role Module
    Route::post('roles/search', 'RoleController@search')->name('roles.search');
    Route::get('roles/export', 'RoleController@export')->name('roles.export');
    Route::get('roles/{role}/show', 'RoleController@show')->name('roles.show');
    Route::post('roles/{role}/active', 'RoleController@activeToggle')->name('roles.active');
    Route::post('roles/batch_action', 'RoleController@batchAction')->name('roles.batch_action');
    Route::resource('roles', 'RoleController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

//Administrator Module
    Route::post('administrators/search', 'AdministratorController@search')->name('administrators.search');
    Route::get('administrators/export', 'AdministratorController@export')->name('administrators.export');
    Route::get('administrators/{administrator}/show', 'AdministratorController@show')->name('administrators.show');
    Route::post('administrators/{administrator}/active', 'AdministratorController@activeToggle')->name('administrators.active');
    Route::post('administrators/{administrator}/resend-invitation', 'AdministratorController@resendInvitation')->name('administrators.resend-invitation');
    Route::post('administrators/{administrator}/status', 'AdministratorController@setStatus')->name('administrators.status');
    Route::post('administrators/batch_action', 'AdministratorController@batchAction')->name('administrators.batch_action');
    Route::resource('administrators', 'AdministratorController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | settings module
    |--------------------------------------------------------------------------
    |
    | All settings related routes describe here
    |
    */

//All Settings
    Route::get('settings', 'SettingsController@general')->name('settings.general');
    Route::post('settings', 'SettingsController@postGeneral');
    Route::post('settings/branding-remove', 'SettingsController@removeBrandingAsset')->name('settings.branding.remove');
    Route::post('settings/email', 'SettingsController@email')->name('settings.email');
    Route::post('settings/email/test', 'SettingsController@testEmail')->name('settings.email.test');
    Route::post('settings/authentication', 'SettingsController@authentication')->name('settings.authentication');
    Route::post('settings/permissions', 'SettingsController@permissions')->name('settings.permissions');
    Route::post('settings/notifications', 'SettingsController@notifications')->name('settings.notifications');
    Route::post('settings/pusher', 'SettingsController@pusher')->name('settings.pusher');

    /*Version 3.5*/
    Route::post('settings/dlt', 'SettingsController@dlt')->name('settings.dlt');

    /*Version 3.13*/
    Route::post('settings/gateway-wise-billing', 'SettingsController@gatewayWiseBilling')->name('settings.gateway-wise-billing');

//Language module
    Route::post('languages/{language}/active', 'LanguageController@activeToggle')->name('languages.active');
    Route::get('languages/{language}/download', 'LanguageController@download')->name('languages.download');
    Route::get('languages/{language}/upload', 'LanguageController@upload')->name('languages.upload');
    Route::post('languages/{language}/upload', 'LanguageController@uploadLanguage');
    Route::get('languages/{language}/show', 'LanguageController@show')->name('languages.show');

    Route::resource('languages', 'LanguageController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

//country module
    Route::post('countries/search', 'CountriesController@search')->name('countries.search');
    Route::post('countries/{country}/active', 'CountriesController@activeToggle')->name('countries.active');
    Route::resource('countries', 'CountriesController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

// Payment gateways
    Route::post('payment-gateways/{gateway}/active', 'PaymentMethodController@activeToggle')->name('payment-gateways.active');
    Route::get('payment-gateways/{gateway}/show', 'PaymentMethodController@show')->name('payment-gateways.show');

    Route::resource('payment-gateways', 'PaymentMethodController', [
        'only' => ['index', 'update'],
    ]);

// Email Templates
    Route::post('email-templates/{template}/active', 'EmailTemplateController@activeToggle')->name('email-templates.active');
    Route::get('email-templates/{template}/show', 'EmailTemplateController@show')->name('email-templates.show');

    Route::resource('email-templates', 'EmailTemplateController', [
        'only' => ['index', 'update'],
    ]);

    Route::post('invoices/search', 'InvoiceController@search')->name('invoices.search');
    Route::get('invoices/{invoice}/view', 'InvoiceController@view')->name('invoices.view');
    Route::get('invoices/{invoice}/print', 'InvoiceController@print')->name('invoices.print');
    Route::post('invoices/{invoice}/approve', 'InvoiceController@approve')->name('invoices.approve');
    Route::post('invoices/batch_action', 'InvoiceController@batchAction')->name('invoices.batch_action');
    Route::resource('invoices', 'InvoiceController', [
        'only' => ['index', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Reports module
    |--------------------------------------------------------------------------
    |
    |
    |
    */

    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/history', 'ReportsController@reports')->name('all');
        Route::post('/search', 'ReportsController@searchAllMessages')->name('search.all');
        Route::post('/{uid}/view', 'ReportsController@viewReports');
        Route::post('/export', 'ReportsController@export')->name('export');
        Route::post('/{uid}/destroy', 'ReportsController@destroy');
        Route::post('batch_action', 'ReportsController@batchAction')->name('batch_action');

        /*Version 3.7*/

        Route::get('/dashboard', 'ReportsController@dashboard')->name('dashboard');
        Route::post('/dashboard', 'ReportsController@postDashboard');
        Route::get('/export/{campaign}', 'ReportsController@exportCampaign')->name('export.campaign');

        Route::get('/campaigns', 'ReportsController@campaigns')->name('campaigns');
        Route::post('/search/campaigns', 'ReportsController@searchCampaigns')->name('search.campaigns');

        Route::get('/campaigns/{campaign}/overview', 'ReportsController@campaignOverview')->name('campaign.overview');
        Route::post('/campaigns/{campaign}/reports', 'ReportsController@campaignReports')->name('campaign.reports');
        Route::post('/campaigns/{campaign}/delete', 'ReportsController@campaignDelete')->name('campaign.delete');
        Route::post('/campaigns/{campaign}/mark-delivered', 'ReportsController@campaignMarkDelivered')->name('campaigns.mark-delivered');
        Route::post('/campaign/batch_action', 'ReportsController@campaignBatchAction')->name('campaign.batch_action');
        Route::get('/campaign/export', 'ReportsController@campaignExport')->name('campaign.export');

        Route::post('/{uid}/dlr', 'ReportsController@dlrReports');

    });

    /*
    |--------------------------------------------------------------------------
    | Templates
    |--------------------------------------------------------------------------
    |
    | Templates for DLT
    |
    */

    Route::post('templates/search', 'TemplateController@search')->name('templates.search');
    Route::get('templates/{template}/show', 'TemplateController@show')->name('templates.show');
    Route::post('templates/{template}/active', 'TemplateController@activeToggle')->name('templates.active');
    Route::post('templates/batch_action', 'TemplateController@batchAction')->name('templates.batch_action');

    Route::resource('templates', 'TemplateController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Announcements
    |--------------------------------------------------------------------------
    |
    | Send Announcements to customers using Email or SMS
    |
    */

    Route::post('announcements/search', 'AnnouncementsController@search')->name('announcements.search');
    Route::get('announcements/{announcement}/show', 'AnnouncementsController@show')->name('announcements.show');
    Route::post('announcements/batch_action', 'AnnouncementsController@batchAction')->name('announcements.batch_action');

    Route::resource('announcements', 'AnnouncementsController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);


    /*
    |--------------------------------------------------------------------------
    | Tax Settings
    |--------------------------------------------------------------------------
    |
    |
    |
    */
    Route::delete('tax/remove/{code}', 'TaxController@removeCountry')->name('tax.remove_country');
    Route::match(['get', 'post'], 'tax/add', 'TaxController@addTax')->name('tax.add_tax');
    Route::get('tax/countries', 'TaxController@countries')->name('tax.countries');
    Route::match(['get', 'post'], 'tax/settings', 'TaxController@settings')->name('tax.settings');


    /*
    |--------------------------------------------------------------------------
    | Privacy Policy and Terms of Use
    |--------------------------------------------------------------------------
    |
    |
    |
    */
    Route::get('terms-of-use', 'SettingsController@termsOfUse')->name('settings.terms-of-use');
    Route::post('terms-of-use', 'SettingsController@postTermsOfUse');
    Route::get('privacy-policy', 'SettingsController@privacyPolicy')->name('settings.privacy-policy');
    Route::post('privacy-policy', 'SettingsController@postPrivacyPolicy');


    /*
    |--------------------------------------------------------------------------
    | maintenance-mode
    |--------------------------------------------------------------------------
    |
    |
    |
    */
    Route::get('maintenance-mode', 'SettingsController@maintenanceMode')->name('settings.maintenance-mode');
    Route::post('maintenance-mode', 'SettingsController@postMaintenanceMode');


    /*
    |--------------------------------------------------------------------------
    | AI Settings
    |--------------------------------------------------------------------------
    |
    | Working with OpenAI API.
    |
    */
    Route::get('ai-settings', 'SettingsController@aiSettings')->name('settings.ai-settings');
    Route::post('ai-settings', 'SettingsController@postAiSettings');


    /*
    |--------------------------------------------------------------------------
    | Business module (RFC-001)
    |--------------------------------------------------------------------------
    |
    | Admin-only, intentionally cross-tenant Business management. No create
    | or delete route — the RFC does not permit either from the admin surface.
    |
    | EnsureUserIsAdministrator is an explicit, independent admin-account-type
    | boundary layered on top of the group's blanket 'can:access backend'
    | gate — defense in depth so cross-tenant Business data can never be
    | reached by a non-admin account regardless of what any permission
    | string resolves to. Applied to every action (index/show/edit/update/
    | status) so it cannot be accidentally omitted from one route.
    |
    */
    Route::middleware(EnsureUserIsAdministrator::class)->group(function () {
        // Platform Owner / Admin V1 — ->missing() on the Business routes so an
        // unknown {business} is a plain 404, never the 500 the global handler
        // would otherwise produce outside the local environment (see the usage-
        // billing routes below for the same rule).
        Route::resource('businesses', 'BusinessController', [
            'only' => ['index', 'show', 'edit', 'update'],
        ])->missing(fn (\Illuminate\Http\Request $request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request));
        Route::patch('businesses/{business}/status', 'BusinessController@updateStatus')->name('businesses.status.update')
            ->missing(fn (\Illuminate\Http\Request $request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request));

        // RFC-005 Admin Usage Billing Surface Contract — remediation #5.
        //
        // Each route's own ->missing() callback fires when implicit
        // {business} route-model binding fails to resolve a row, letting
        // it abort(404) directly instead of letting the unresolved
        // ModelNotFoundException reach the global exception Handler
        // (which maps that exception to a 500 response outside the
        // local environment, per its own pre-existing, unmodified
        // behavior) — RFC §24 line 1078's "fail closed with a
        // 404-shaped response" for an unrelated/nonexistent resource.
        Route::prefix('businesses/{business}/usage-billing')->name('businesses.usage-billing.')->group(function () {
            Route::get('/', 'UsageBillingController@show')->name('show')
                ->missing(fn () => abort(404));
            Route::post('credit', 'UsageBillingController@issueManualCredit')->name('credit')
                ->missing(fn () => abort(404));
            Route::post('suspend', 'UsageBillingController@suspendBilling')->name('suspend')
                ->missing(fn () => abort(404));
            Route::post('resume', 'UsageBillingController@resumeBilling')->name('resume')
                ->missing(fn () => abort(404));
            Route::post('funding-attempts/{attempt}/retry', 'UsageBillingController@retryFundingAttempt')
                ->name('funding-attempts.retry')->whereNumber('attempt')
                ->missing(fn () => abort(404));
        });
        Route::get('usage-billing/safety-limits', 'UsageBillingController@safetyLimits')->name('usage-billing.safety-limits.index');
        Route::post('usage-billing/safety-limits', 'UsageBillingController@setSafetyLimit')->name('usage-billing.safety-limits.update');

        // Unified Business Home & COO contract §10.3 C-9 (slice AI-2) — the
        // admin-only AI usage ledger summary. Read-only, paginated, and inside
        // this EnsureUserIsAdministrator group so no customer can reach it.
        Route::get('ai-usage', 'AiUsageController@summary')->name('ai-usage.index');

        // SEO Keyword Rank Tracking V1 §24 — admin-only, read-only platform
        // provider-cost summary ("how much did rank tracking cost this month?").
        Route::get('seo-rank-cost', 'SeoRankCostController@summary')->name('seo-rank-cost.index');
    });
    Route::post('ai-settings-toggle', 'SettingsController@toggleAiSettings')->name('settings.ai-settings.toggle');


    /*
    |--------------------------------------------------------------------------
    | Opportunity module (RFC-002)
    |--------------------------------------------------------------------------
    |
    | Admin-only, intentionally cross-tenant Opportunity inspection plus
    | snooze/dismiss/reopen mutation on the customer's behalf. Read-only
    | index, detail, and run/candidate inspection routes require 'view
    | opportunities'; the three mutation routes require 'edit opportunities'.
    | No approval/configuration/execution/retry/attestation/create/delete
    | route exists.
    |
    | EnsureUserIsAdministrator is the same independent, explicit admin-account-
    | type boundary layered on top of the group's blanket 'can:access backend'
    | gate as the Business module above (defense in depth).
    |
    | The literal 'opportunities/runs' routes are registered before
    | 'opportunities/{opportunity}', and {opportunity} is additionally
    | constrained to whereNumber(), so 'runs' can never be captured by that
    | wildcard regardless of registration order — a non-numeric segment
    | simply fails the constraint and falls through.
    |
    */
    Route::middleware(EnsureUserIsAdministrator::class)->group(function () {
        Route::get('opportunities/runs', 'OpportunityRunController@index')->name('opportunities.runs.index');
        Route::get('opportunities/runs/{run}', 'OpportunityRunController@show')
            ->whereNumber('run')
            ->name('opportunities.runs.show');

        Route::get('opportunities', 'OpportunityController@index')->name('opportunities.index');
        Route::get('opportunities/{opportunity}', 'OpportunityController@show')
            ->whereNumber('opportunity')
            ->name('opportunities.show');

        Route::post('opportunities/{opportunity}/snooze', 'OpportunityController@snooze')
            ->whereNumber('opportunity')
            ->name('opportunities.snooze');
        Route::post('opportunities/{opportunity}/dismiss', 'OpportunityController@dismiss')
            ->whereNumber('opportunity')
            ->name('opportunities.dismiss');
        Route::post('opportunities/{opportunity}/reopen', 'OpportunityController@reopen')
            ->whereNumber('opportunity')
            ->name('opportunities.reopen');
    });


    /*
    |--------------------------------------------------------------------------
    | Workspace module (RFC-003 Milestone 5)
    |--------------------------------------------------------------------------
    |
    | Admin-only, intentionally cross-tenant, READ-ONLY Workspace inspection
    | (docs/automation/RFC-003-M5-CONTRACT.md). No create/rename/deactivate/
    | reactivate/member/business/ownership-transfer route exists — those
    | remain exclusively the customer-side RFC-003 Milestone 4 surfaces.
    |
    | EnsureUserIsAdministrator is the same independent, explicit admin-account-
    | type boundary layered on top of the group's blanket 'can:access backend'
    | gate as the Business and Opportunity modules above (defense in depth).
    |
    */
    Route::middleware(EnsureUserIsAdministrator::class)->group(function () {
        Route::get('workspaces', 'WorkspaceController@index')->name('workspaces.index');
        Route::get('workspaces/{workspace}/assign-agency', 'AgencyAssignmentController@review')
            ->whereUuid('workspace')->name('workspaces.agency.review')
            ->missing(fn ($request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request));
        Route::post('workspaces/{workspace}/assign-agency', 'AgencyAssignmentController@assign')
            ->whereUuid('workspace')->name('workspaces.agency.assign')
            ->missing(fn ($request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request));
        Route::get('workspaces/{workspace}', 'WorkspaceController@show')
            ->whereUuid('workspace')
            ->name('workspaces.show')
            ->missing(fn (\Illuminate\Http\Request $request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request));

        /*
        |--------------------------------------------------------------------------
        | Platform Owner overview and audit (Platform Owner / Admin V1)
        |--------------------------------------------------------------------------
        |
        | docs/product/implementation-contracts/22-PLATFORM-OWNER-ADMIN-V1.md.
        | Read-only. Same no-literal-"admin/"-segment, no-"admin."-name-prefix
        | shape as the routes above; EnsureUserIsAdministrator
        | (PlatformOwnerAuthority) is this group's own boundary. The Workspace
        | page is the support cockpit; these two are the entry and the trail.
        |
        */
        Route::get('platform-owner', 'PlatformOwnerController@overview')->name('platform-owner.overview');
        Route::get('platform-owner/audit', 'PlatformOwnerController@audit')->name('platform-owner.audit');

        // Marketing Website → Demo Form: the Platform Owner edits the questions on the public /book-demo form.
        Route::get('platform-owner/marketing/demo-form', 'DemoFormController@edit')->name('platform-owner.demo-form');
        Route::get('platform-owner/marketing/demo-form/preview', 'DemoFormController@preview')->name('platform-owner.demo-form.preview');
        Route::post('platform-owner/marketing/demo-form', 'DemoFormController@save')->name('platform-owner.demo-form.save');
        Route::post('platform-owner/marketing/demo-form/publish', 'DemoFormController@publish')->name('platform-owner.demo-form.publish');
        Route::post('platform-owner/marketing/demo-form/discard', 'DemoFormController@discard')->name('platform-owner.demo-form.discard');

        // Marketing Website → Website Analytics: traffic and CTA clicks of the public marketing site (read-only).
        Route::get('platform-owner/marketing/website-analytics', 'PlatformWebsiteAnalyticsController@show')->name('platform-owner.website-analytics');

        // Settings → Legal Company Information: the operator's registered identity shown on the public legal pages.
        Route::post('platform-owner/legal-company', 'LegalCompanyController@save')->name('platform-owner.legal-company.save');

        // Settings → System email: the one SMS number every business's Notify-your-team staff text alerts are sent from.
        Route::post('platform-owner/staff-alert-sms-sender', 'StaffAlertSmsSenderController@save')->name('platform-owner.staff-alert-sms-sender.save');

        // The one lifecycle control on the support page
        // (EntitlementManager::recoverAccess(), through PlatformOwnerAccountActions).
        // Named outside the `admin.workspaces.` family on purpose: that family
        // is pinned to the RFC-004 M3 entitlement surface.
        Route::post('platform-owner/workspaces/{workspace}/restore-access', 'WorkspaceAccessController@restore')
            ->whereUuid('workspace')
            ->name('platform-owner.workspaces.restore-access')
            ->missing(fn (\Illuminate\Http\Request $request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request));

        /*
        |--------------------------------------------------------------------------
        | Workspace plan catalog / entitlement mutation (RFC-004 Milestone 3)
        |--------------------------------------------------------------------------
        |
        | docs/automation/RFC-004-M3-CONTRACT.md §11. Declared here with no
        | literal "admin/" URI segment and no "admin." name prefix -- both are
        | applied externally by RouteServiceProvider's
        | ->prefix(config('app.admin_path'))->as('admin.') wrapper, exactly
        | like workspaces.index/workspaces.show above.
        |
        */
        /*
        |--------------------------------------------------------------------------
        | Platform Automations + Announcements (Platform Owner only)
        |--------------------------------------------------------------------------
        |
        | The platform-scoped automation engine (its own tables and runner; see the
        | 2026_11_03_090001 migration) and the Announcements system. Same
        | no-"admin/"-segment shape as the routes above; this group's
        | EnsureUserIsAdministrator is the boundary and every action re-checks the
        | Platform Owner marker.
        |
        */
        Route::get('platform-automations', 'PlatformAutomationController@list')->name('platform-automations.index');
        Route::get('platform-automations/create', 'PlatformAutomationController@create')->name('platform-automations.create');
        Route::post('platform-automations', 'PlatformAutomationController@store')->name('platform-automations.store');
        Route::post('platform-automations/recipes/{recipe}', 'PlatformAutomationController@useRecipe')
            ->where('recipe', '[a-z_]+')->name('platform-automations.recipes.use');
        Route::get('platform-automations/runs/{run}', 'PlatformAutomationController@showRun')
            ->whereUuid('run')->name('platform-automations.runs.show');
        Route::post('platform-automations/runs/{run}/retry', 'PlatformAutomationController@retryRun')
            ->whereUuid('run')->name('platform-automations.runs.retry');
        Route::post('platform-automations/runs/{run}/steps/{index}/approve', 'PlatformAutomationController@approveStep')
            ->whereUuid('run')->whereNumber('index')->name('platform-automations.runs.approve');
        Route::post('platform-automations/runs/{run}/steps/{index}/reject', 'PlatformAutomationController@rejectStep')
            ->whereUuid('run')->whereNumber('index')->name('platform-automations.runs.reject');
        Route::get('platform-automations/{automation}/edit', 'PlatformAutomationController@edit')
            ->whereUuid('automation')->name('platform-automations.edit');
        Route::put('platform-automations/{automation}', 'PlatformAutomationController@update')
            ->whereUuid('automation')->name('platform-automations.update');
        foreach (['enable', 'disable', 'duplicate', 'archive'] as $verb) {
            Route::post('platform-automations/{automation}/' . $verb, 'PlatformAutomationController@' . $verb)
                ->whereUuid('automation')->name('platform-automations.' . $verb);
        }

        Route::get('workspace-plan-catalog', 'WorkspacePlanCatalogController@index')->name('workspace-plan-catalog.index');

        /*
        |--------------------------------------------------------------------------
        | Implementation Contract 21 §11 — Platform Owner lane-A commercial controls
        |--------------------------------------------------------------------------
        |
        | Price, currency, billing cycle, trial policy, signup availability and
        | the Stripe Price identity per tier, plus the Billing & Revenue view.
        | No database edit is required to put a plan on sale.
        |
        | NO SECRET IS EVER WRITABLE OR RENDERABLE HERE (§5.1): the API key and
        | the webhook signing secret stay in secure runtime configuration, and
        | this surface shows only Configured / Missing, the mode, and the
        | endpoint URL to paste into Stripe.
        |
        | Same no-literal-"admin/"-segment, no-"admin."-name-prefix shape as
        | workspace-plan-catalog.index above; EnsureUserIsAdministrator is the
        | group's own middleware.
        |
        */
        Route::get('platform-billing', 'PlatformBillingController@index')->name('platform-billing.index');
        Route::post('platform-billing/{tier}', 'PlatformBillingController@update')->where('tier', 'core|growth|agency')->name('platform-billing.update');
        Route::post('platform-billing/{tier}/price', 'PlatformBillingController@provisionPrice')->where('tier', 'core|growth|agency')->name('platform-billing.provision-price');

        /*
        | Private Offers — special terms for ONE customer (a trial of any length,
        | a negotiated recurring price, a fixed or percentage discount for
        | forever / one / N 28-day periods), delivered as a unique expiring
        | link. Platform Owner → Billing & Revenue → Private Offers → Create
        | Offer → Copy Link. The owner never opens Stripe: the Prices are
        | created and verified by MotionGrove.
        */
        Route::get('platform-billing/offers', 'PlatformPrivateOffersController@index')->middleware('private.offers')->name('platform-billing.offers.index');
        Route::post('platform-billing/offers', 'PlatformPrivateOffersController@store')->middleware('private.offers')->name('platform-billing.offers.store');
        Route::get('platform-billing/offers/{offer}', 'PlatformPrivateOffersController@show')->whereUuid('offer')->middleware('private.offers')->name('platform-billing.offers.show');
        Route::post('platform-billing/offers/{offer}/revoke', 'PlatformPrivateOffersController@revoke')->whereUuid('offer')->name('platform-billing.offers.revoke');
        Route::post('platform-billing/offers/{offer}/link', 'PlatformPrivateOffersController@newLink')->whereUuid('offer')->middleware('private.offers')->name('platform-billing.offers.new-link');
        Route::post('platform-billing/offers/{offer}/apply', 'PlatformPrivateOffersController@applyChange')->whereUuid('offer')->middleware('private.offers')->name('platform-billing.offers.apply');

        /*
        | Platform Owner V1 final — Plans: the one plan authority. Edit name,
        | price, cycle, trial, signup availability, slots, feature packaging;
        | archive instead of delete (PlatformPlanAdministrator).
        */
        Route::get('platform-plans', 'PlatformPlansController@index')->name('platform-plans.index');
        Route::get('platform-plans/{tier}', 'PlatformPlansController@edit')->name('platform-plans.edit');
        Route::put('platform-plans/{tier}', 'PlatformPlansController@update')->name('platform-plans.update');

        /*
        | Platform Owner V1 final — Users, Support and Announcements management.
        | Inside the EnsureUserIsAdministrator group; each controller also
        | authorizes a permission string (second, independent layer).
        */
        Route::get('platform-users', 'PlatformUsersController@index')->name('platform-users.index');
        Route::get('platform-users/{uid}', 'PlatformUsersController@show')->name('platform-users.show');
        Route::get('platform-users/{uid}/delete', 'PlatformUsersController@confirmDelete')->name('platform-users.delete');
        Route::post('platform-users/{uid}/delete', 'PlatformUsersController@destroy')->name('platform-users.destroy');
        Route::get('platform-users/{uid}/permanent-delete', 'PlatformUsersController@confirmPermanentDelete')->name('platform-users.permanent-delete');
        Route::post('platform-users/{uid}/permanent-delete', 'PlatformUsersController@destroyPermanent')->name('platform-users.permanent-destroy');
        Route::get('platform-users/{uid}/deletion', 'PlatformUsersController@deletionStatus')->name('platform-users.deletion');
        Route::post('platform-users/{uid}/closure/retry', 'PlatformUsersController@retryClosure')->name('platform-users.closure.retry');
        Route::post('platform-users/{uid}/{action}', 'PlatformUsersController@act')
            ->where('action', 'password-reset|resend-verification|suspend|reactivate|revoke-sessions')->name('platform-users.act');
        Route::get('platform-support', 'PlatformSupportController@index')->name('platform-support.index');
        Route::get('platform-features', 'PlatformFeaturesController@index')->name('platform-features.index');

        Route::get('platform-announcements', 'PlatformAnnouncementsController@index')->name('platform-announcements.index');
        Route::get('platform-announcements/create', 'PlatformAnnouncementsController@create')->name('platform-announcements.create');
        Route::post('platform-announcements', 'PlatformAnnouncementsController@store')->name('platform-announcements.store');
        Route::get('platform-announcements/{uid}/edit', 'PlatformAnnouncementsController@edit')->whereUuid('uid')->name('platform-announcements.edit');
        Route::put('platform-announcements/{uid}', 'PlatformAnnouncementsController@update')->whereUuid('uid')->name('platform-announcements.update');
        Route::post('platform-announcements/{uid}/{action}', 'PlatformAnnouncementsController@transition')->whereUuid('uid')
            ->where('action', 'publish|cancel|schedule')->name('platform-announcements.transition');

        /*
        |--------------------------------------------------------------------------
        | Payment provider events (RFC-005 Milestone 3, Correction Round 1, item 109)
        |--------------------------------------------------------------------------
        |
        | Same no-literal-"admin/"-segment, no-"admin."-name-prefix shape as
        | workspace-plan-catalog.index above.
        |
        */
        Route::get('provider-events', 'PaymentProviderEventController@index')->name('provider-events.index');
        Route::post('provider-events/{event}/dispose', 'PaymentProviderEventController@dispose')->name('provider-events.dispose');

        /*
        |--------------------------------------------------------------------------
        | Messaging provisioning incidents (Phone Numbers + A2P lane)
        |--------------------------------------------------------------------------
        |
        | Support/ops reconciliation for business_messaging_provisioning_incidents
        | (ProvisioningIncidentRecorder, PR #295 Correction Round 1, item 3).
        | Same no-literal-"admin/"-segment, no-"admin."-name-prefix shape and the
        | same EnsureUserIsAdministrator + 'can:access backend' defense-in-depth
        | as provider-events above. Never a customer-facing route.
        |
        */
        Route::get('messaging-provisioning-incidents', 'MessagingProvisioningIncidentController@index')->name('messaging-provisioning-incidents.index');
        Route::post('messaging-provisioning-incidents/{incident}/resolve', 'MessagingProvisioningIncidentController@resolve')
            ->whereNumber('incident')
            ->name('messaging-provisioning-incidents.resolve');

        /*
        |--------------------------------------------------------------------------
        | Messaging number port-out requests (Phone Numbers + A2P lane,
        | messaging contract §13.4)
        |--------------------------------------------------------------------------
        |
        | Read-only platform-ops visibility only — this slice performs no
        | mutation here. Same EnsureUserIsAdministrator + 'can:access
        | backend' defense-in-depth as every other entry in this group.
        |
        */
        Route::get('messaging-port-out-requests', 'MessagingPortOutRequestController@index')->name('messaging-port-out-requests.index');

        /*
        |--------------------------------------------------------------------------
        | Messaging number lifecycle (Phone Numbers + A2P lane, messaging
        | contract §13.2/§13.3)
        |--------------------------------------------------------------------------
        |
        | Read-only visibility plus two distinct, sequential human actions:
        | an explicit, audited release DECISION for a suspended number
        | whose grace period has expired and whose release notice was
        | confirmed delivered for the required minimum notice period
        | (never itself a claim of carrier release — status stays
        | Suspended), and a later, separate carrier-release confirmation
        | that makes the real (or explicitly-faked-in-a-test) carrier call
        | and only on confirmation transitions status to Released.
        | NumberLifecycleManager::recordReleaseDecision()/
        | confirmCarrierRelease() themselves refuse every precondition
        | this route does not separately re-check — same
        | EnsureUserIsAdministrator + 'can:access backend' defense-in-depth
        | as every other entry in this group.
        |
        */
        Route::get('messaging-number-lifecycle', 'MessagingNumberLifecycleController@index')->name('messaging-number-lifecycle.index');
        Route::post('messaging-number-lifecycle/{number}/release', 'MessagingNumberLifecycleController@release')
            ->whereNumber('number')
            ->name('messaging-number-lifecycle.release');
        Route::post('messaging-number-lifecycle/{number}/confirm-carrier-release', 'MessagingNumberLifecycleController@confirmCarrierRelease')
            ->whereNumber('number')
            ->name('messaging-number-lifecycle.confirm-carrier-release');

        /*
        |--------------------------------------------------------------------------
        | Additional-slot agreements (RFC-005 Milestone 4, §3 item 14)
        |--------------------------------------------------------------------------
        |
        | Same no-literal-"admin/"-segment, no-"admin."-name-prefix shape as
        | provider-events above. Narrowly scoped to M4's own three admin
        | capabilities; no unified Usage Billing admin controller.
        |
        */
        Route::get('additional-business-slot-agreements', 'AdditionalBusinessSlotAgreementController@index')->name('additional-business-slot-agreements.index');
        Route::get('additional-business-slot-agreements/{agreement}', 'AdditionalBusinessSlotAgreementController@show')->name('additional-business-slot-agreements.show')->whereNumber('agreement');
        Route::post('additional-business-slot-agreements/{agreement}/renewals/{charge}/retry', 'AdditionalBusinessSlotAgreementController@retryRenewal')->name('additional-business-slot-agreements.retry-renewal')->whereNumber('agreement')->whereNumber('charge');
        Route::post('additional-business-slot-agreements/{agreement}/allocate', 'AdditionalBusinessSlotAgreementController@allocate')->name('additional-business-slot-agreements.allocate')->whereNumber('agreement');
        Route::post('additional-business-slot-agreements/{agreement}/cancel', 'AdditionalBusinessSlotAgreementController@cancel')->name('additional-business-slot-agreements.cancel')->whereNumber('agreement');

        Route::prefix('workspaces/{workspace}')->name('workspaces.')->whereUuid('workspace')->group(function () {
            Route::post('plan', 'WorkspaceEntitlementController@assignPlan')->name('plan.assign');
            Route::post('plan/change', 'WorkspaceEntitlementController@changePlan')->name('plan.change');
            Route::post('plan/status', 'WorkspaceEntitlementController@changeStatus')->name('plan.status');
            Route::post('plan/complimentary', 'WorkspaceEntitlementController@grantComplimentary')->name('plan.complimentary.grant');
            Route::delete('plan/complimentary', 'WorkspaceEntitlementController@revokeComplimentary')->name('plan.complimentary.revoke');
            Route::post('plan/additional-slots', 'WorkspaceEntitlementController@updateAdditionalSlots')->name('plan.additional-slots');
            Route::post('entitlement-overrides', 'WorkspaceEntitlementController@storeOverride')->name('entitlement-overrides.store');
            Route::put('module-access', 'WorkspaceEntitlementController@updateModuleAccess')->name('module-access.update');
            Route::delete('entitlement-overrides/{featureKey}', 'WorkspaceEntitlementController@revertOverride')->name('entitlement-overrides.revert');
        });

        /*
        |--------------------------------------------------------------------------
        | Platform theme presets (Design System Milestone 2)
        |--------------------------------------------------------------------------
        |
        | docs/automation/DESIGN-SYSTEM-M2-CONTRACT.md §9 item 30. {preset}
        | binds via uid (§6.1's HasUid convention), same whereUuid()
        | constraint shape as {workspace} above.
        |
        */
        Route::prefix('theme-presets')->name('theme-presets.')->group(function () {
            Route::get('/', 'PlatformThemePresetController@index')->name('index');
            Route::post('/', 'PlatformThemePresetController@store')->name('store');
            Route::post('validate', 'PlatformThemePresetController@validateTokens')->name('validate');

            Route::prefix('{preset}')->whereUuid('preset')->group(function () {
                Route::get('/', 'PlatformThemePresetController@show')->name('show');
                Route::put('/', 'PlatformThemePresetController@update')->name('update');
                Route::post('duplicate', 'PlatformThemePresetController@duplicate')->name('duplicate');
                Route::post('rename', 'PlatformThemePresetController@rename')->name('rename');
                Route::post('activate', 'PlatformThemePresetController@activate')->name('activate');
                Route::delete('/', 'PlatformThemePresetController@destroy')->name('destroy');
            });
        });

        /*
        |--------------------------------------------------------------------------
        | Platform theme fonts (Design System Milestone 2)
        |--------------------------------------------------------------------------
        |
        | §9 item 30. "Replace" (§4.6) reuses `upload` — a fresh upload
        | always produces its own content-addressed row (§6.9), so no
        | separate replace route exists. The public active-font route
        | lives in routes/public.php (§9 item 31); servePreview here is
        | the 'manage theme'-protected inactive-font preview (§6.18).
        |
        */
        Route::prefix('theme-fonts')->name('theme-fonts.')->group(function () {
            Route::post('/', 'PlatformThemeFontController@upload')->name('upload');
            Route::delete('{font}', 'PlatformThemeFontController@destroy')->name('destroy');
            Route::get('{font}/preview', 'PlatformThemeFontController@servePreview')->name('preview');
        });

        /*
        |--------------------------------------------------------------------------
        | Niche Blueprints + Template Library (Contract 20 §12.F / §18.F)
        |--------------------------------------------------------------------------
        |
        | Blueprint §30 names TWO distinct Platform Owner sidebar surfaces —
        | "Niche Blueprints" and "Template Library" — sharing the same
        | underlying domain authority (NicheBlueprintPublisher, Sub-slice B)
        | but never collapsed into one route group or one controller.
        |
        | Niche Blueprints is the authoring surface: create/inspect a
        | Blueprint, manage its single draft version and components, publish,
        | supersede. EVERY write goes through NicheBlueprintPublisher — no
        | route here ever touches a niche_blueprint_* table directly.
        |
        | Template Library is the read-only catalog surface: inspect Blueprint
        | identities, their published/draft/superseded versions and component
        | inventory, in an admin-readable representation. It owns no writes at
        | all and no second persistence model — it reads the exact same
        | niche_blueprints/niche_blueprint_versions/niche_blueprint_components
        | rows Niche Blueprints authors.
        |
        | Same no-literal-"admin/"-segment, no-"admin."-name-prefix shape as
        | workspace-plan-catalog.index above, and the same
        | EnsureUserIsAdministrator + 'can:access backend' defense-in-depth as
        | every other entry in this group. No Agency or customer path exists
        | to either surface (§6.1, §15).
        |
        */
        Route::prefix('niche-blueprints')->name('niche-blueprints.')->group(function () {
            Route::get('/', 'NicheBlueprintController@index')->name('index');
            Route::get('create', 'NicheBlueprintController@create')->name('create');
            Route::post('/', 'NicheBlueprintController@store')->name('store');

            // Every route below binds {blueprint}/{version}/{component}
            // implicitly. `->missing()` is the established pattern this file
            // already uses (see UsageBillingController's business routes
            // above): without it, a syntactically valid but nonexistent
            // identifier lets ModelNotFoundException reach the global
            // Handler, which renders that as a literal 500 in every
            // non-local environment (Handler::render()) rather than a 404.
            // This does not replace the version-belongs-to-blueprint /
            // component-belongs-to-version checks the controller itself
            // still performs via abort(404) — those guard a resolved-but-
            // mismatched pair, a different failure this does not reach.
            Route::prefix('{blueprint}')->whereUuid('blueprint')->group(function () {
                Route::get('/', 'NicheBlueprintController@show')->name('show')
                    ->missing(fn () => abort(404));
                Route::patch('/', 'NicheBlueprintController@update')->name('update')
                    ->missing(fn () => abort(404));
                Route::post('activate', 'NicheBlueprintController@activate')->name('activate')
                    ->missing(fn () => abort(404));
                Route::post('deactivate', 'NicheBlueprintController@deactivate')->name('deactivate')
                    ->missing(fn () => abort(404));

                // Blueprint Workspace (Niche Blueprint V2). Every route runs under
                // EnterBlueprintMode (Blueprint Safety Mode): nothing reached from
                // here may send, charge, connect a provider or publish for real.
                Route::prefix('workspace')->name('workspace.')
                    ->middleware(\App\Http\Middleware\EnterBlueprintMode::class)
                    ->group(function () {
                        Route::post('enter', 'NicheBlueprintWorkspaceController@enter')->name('enter')->missing(fn () => abort(404));
                        Route::post('save', 'NicheBlueprintWorkspaceController@saveDraft')->name('save')->missing(fn () => abort(404));
                        Route::post('publish', 'NicheBlueprintWorkspaceController@publish')->name('publish')->missing(fn () => abort(404));
                        Route::post('exit', 'NicheBlueprintWorkspaceController@exit')->name('exit')->missing(fn () => abort(404));
                        Route::get('{surface?}', 'NicheBlueprintWorkspaceController@show')->name('show')
                            ->where('surface', '[a-z]+')->missing(fn () => abort(404));
                        Route::post('{surface}/components', 'NicheBlueprintWorkspaceController@storeComponent')->name('components.store')
                            ->where('surface', '[a-z]+')->missing(fn () => abort(404));
                        Route::patch('{surface}/components/{component}', 'NicheBlueprintWorkspaceController@updateComponent')->name('components.update')
                            ->where('surface', '[a-z]+')->whereNumber('component')->missing(fn () => abort(404));
                        Route::delete('{surface}/components/{component}', 'NicheBlueprintWorkspaceController@destroyComponent')->name('components.destroy')
                            ->where('surface', '[a-z]+')->whereNumber('component')->missing(fn () => abort(404));
                    });

                Route::post('versions', 'NicheBlueprintController@storeVersion')->name('versions.store')
                    ->missing(fn () => abort(404));

                Route::prefix('versions/{version}')->whereUuid('version')->group(function () {
                    Route::patch('/', 'NicheBlueprintController@updateVersion')->name('versions.update')
                        ->missing(fn () => abort(404));
                    Route::delete('/', 'NicheBlueprintController@destroyVersion')->name('versions.destroy')
                        ->missing(fn () => abort(404));
                    Route::post('publish', 'NicheBlueprintController@publishVersion')->name('versions.publish')
                        ->missing(fn () => abort(404));
                    Route::post('supersede', 'NicheBlueprintController@supersedeVersion')->name('versions.supersede')
                        ->missing(fn () => abort(404));

                    Route::post('components', 'NicheBlueprintController@storeComponent')->name('components.store')
                        ->missing(fn () => abort(404));

                    Route::prefix('components/{component}')->whereNumber('component')->group(function () {
                        Route::patch('/', 'NicheBlueprintController@updateComponent')->name('components.update')
                            ->missing(fn () => abort(404));
                        Route::delete('/', 'NicheBlueprintController@destroyComponent')->name('components.destroy')
                            ->missing(fn () => abort(404));
                    });
                });
            });
        });

        // Citations V1 — the Platform Owner's directory catalog and the
        // per-niche recommendations. Writes go through
        // SeoCitationCatalogManager, which re-checks is_admin itself.
        Route::prefix('citation-directories')->name('citation-directories.')->group(function () {
            Route::get('/', 'SeoCitationCatalogController@directories')->name('index');
            Route::get('create', 'SeoCitationCatalogController@createDirectory')->name('create');
            Route::post('/', 'SeoCitationCatalogController@storeDirectory')->name('store');
            Route::prefix('{uid}')->whereUuid('uid')->group(function () {
                Route::get('edit', 'SeoCitationCatalogController@editDirectory')->name('edit');
                Route::put('/', 'SeoCitationCatalogController@updateDirectory')->name('update');
                Route::post('active', 'SeoCitationCatalogController@setDirectoryActive')->name('active');
            });
        });

        Route::prefix('citation-niches')->name('citation-niches.')->group(function () {
            Route::get('/', 'SeoCitationCatalogController@niches')->name('index');
            Route::prefix('{niche}')->where(['niche' => '[a-z_]+'])->group(function () {
                Route::get('/', 'SeoCitationCatalogController@showNiche')->name('show');
                Route::post('recommendations', 'SeoCitationCatalogController@recommend')->name('recommendations.store');
                Route::put('recommendations/{uid}', 'SeoCitationCatalogController@updateRecommendation')->whereUuid('uid')->name('recommendations.update');
                Route::delete('recommendations/{uid}', 'SeoCitationCatalogController@removeRecommendation')->whereUuid('uid')->name('recommendations.destroy');
            });
        });

        Route::prefix('template-library')->name('template-library.')->group(function () {
            Route::get('/', 'BlueprintTemplateLibraryController@index')->name('index');

            // Same `->missing()` boundary as the Niche Blueprints group above.
            Route::prefix('{blueprint}')->whereUuid('blueprint')->group(function () {
                Route::get('/', 'BlueprintTemplateLibraryController@show')->name('show')
                    ->missing(fn () => abort(404));
                Route::get('versions/{version}', 'BlueprintTemplateLibraryController@showVersion')
                    ->whereUuid('version')
                    ->name('versions.show')
                    ->missing(fn () => abort(404));
            });
        });

        /*
        |--------------------------------------------------------------------------
        | Proposal / contract templates (Implementation Contract 17B §6b)
        |--------------------------------------------------------------------------
        |
        | The Platform Owner's own surface for platform-owned templates
        | (document_templates.business_id IS NULL): create, edit in the shared
        | visual editor bundle (mode `platform_template`), preview, publish /
        | disable, and "Assign to niches". Distinct from Template Library above
        | (that one is the read-only niche-blueprint catalog); an assignment is
        | written as a `document_template` blueprint component, through
        | NicheBlueprintPublisher only, in two explicit steps (save to the
        | draft, then publish the blueprint version).
        |
        | Same EnsureUserIsAdministrator group as everything here; {template}
        | binds by uid and an unresolved uid goes through refuseMissingTarget()
        | so a non-owner never learns whether it exists. A Business-owned uid
        | resolves but is 404ed by the controller. No Business route reaches
        | any of these.
        |
        */
        Route::prefix('document-templates')->name('document-templates.')->group(function () {
            Route::get('/', 'DocumentTemplateController@index')->name('index');
            Route::get('create', 'DocumentTemplateController@create')->name('create');
            Route::post('/', 'DocumentTemplateController@store')->middleware('throttle:30,1')->name('store');

            Route::prefix('{template}')->whereUuid('template')->group(function () {
                $missing = fn (\Illuminate\Http\Request $request) => app(\App\Library\PlatformOwner\PlatformOwnerAuthority::class)->refuseMissingTarget($request);

                Route::get('editor', 'DocumentTemplateController@edit')->name('edit')->missing($missing);
                Route::put('blocks', 'DocumentTemplateController@blocks')->middleware('throttle:240,1')->name('blocks')->missing($missing);
                Route::get('preview', 'DocumentTemplateController@preview')->middleware('throttle:60,1')->name('preview')->missing($missing);
                Route::post('publish', 'DocumentTemplateController@publish')->middleware('throttle:30,1')->name('publish')->missing($missing);
                Route::post('disable', 'DocumentTemplateController@disable')->middleware('throttle:30,1')->name('disable')->missing($missing);
                Route::get('niches', 'DocumentTemplateController@niches')->name('niches')->missing($missing);
                Route::put('niches', 'DocumentTemplateController@assignNiches')->middleware('throttle:30,1')->name('niches.update')->missing($missing);
                Route::post('niches/publish', 'DocumentTemplateController@publishBlueprint')->middleware('throttle:30,1')->name('niches.publish')->missing($missing);
            });
        });
    });
