<?php

use Illuminate\Support\Facades\Route;

/*
| Business Intelligence (required from routes/customer.php). Every controller
| action 404s while business_insights.enabled is off.
*/

Route::get('{workspaceUid}/agency-insights', 'Agency\AgencyInsightsController@clients')->name('agency-insights.index');

Route::prefix('{workspaceUid}/businesses/{businessUid}/insights')->name('businesses.insights.')->group(function () {
    Route::get('/', 'Business\InsightsController@today')->name('index');
    Route::get('/feed', 'Business\InsightsController@feed')->name('feed');
    Route::get('/briefing', 'Business\InsightsController@briefing')->name('briefing');
    Route::get('/reports/{period}', 'Business\InsightsController@report')->middleware('throttle:30,1')->name('report');
    Route::post('/preferences', 'Business\InsightsController@preferences')->middleware('throttle:30,1')->name('preferences');
    Route::get('/items/{insightUid}', 'Business\InsightsController@show')->name('show');
    Route::post('/items/{insightUid}/dismiss', 'Business\InsightsController@dismiss')->middleware('throttle:30,1')->name('dismiss');
    Route::post('/items/{insightUid}/snooze', 'Business\InsightsController@snooze')->middleware('throttle:30,1')->name('snooze');
    Route::post('/items/{insightUid}/resolve', 'Business\InsightsController@resolve')->middleware('throttle:30,1')->name('resolve');
});
