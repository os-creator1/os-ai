<?php

namespace App\Http\Controllers\Admin;

use App\Library\WebsiteAnalytics\AnalyticsProperties;
use App\Library\WebsiteAnalytics\PlatformSiteReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Platform Owner → Marketing Website → Website Analytics: traffic and CTA clicks of the public MotionGrove websites (getmotiongrove.com,
 * and each niche domain such as the photo booth and photographer sites), one at a time or combined (the `landing` query value).
 *
 * Read-only, inside the EnsureUserIsAdministrator (Platform Owner) route group; the property is the one platform-owned
 * property, never something named in the request. Only the date range comes from the query string.
 */
class PlatformWebsiteAnalyticsController extends AdminBaseController
{
    public function __construct(
        private readonly AnalyticsProperties $properties,
        private readonly PlatformSiteReport $reports,
    ) {}

    public function show(Request $request): View
    {
        $this->authorize('access backend');

        $property = $this->properties->findForPlatform();
        $range = $request->query('range');

        return view('admin.platform-owner.website-analytics', [
            'report' => $property === null ? null : $this->reports->build($property, is_string($range) ? $range : null, (string) config('app.timezone', 'UTC'), is_string($request->query('landing')) ? $request->query('landing') : null),
            'mode' => 'platform',
            'filterAction' => route('admin.platform-owner.website-analytics'),
            'breadcrumbs' => [
                ['link' => \App\Helpers\Helper::adminHomeUrl(), 'name' => __('locale.menu.Dashboard')],
                ['name' => 'Platform Owner — Website Analytics'],
            ],
        ]);
    }
}
