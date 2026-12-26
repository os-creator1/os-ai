<?php

namespace App\Library\Assistant\Tools\Ads;

use App\Library\Assistant\AssistantContext;
use App\Library\GoogleAds\GoogleAdsConnectionManager;
use App\Library\MetaAds\MetaAdsConnectionManager;
use App\Models\GoogleAdsAccount;
use App\Models\MetaAdsAccount;

/** The selected ad accounts, resolved exactly as the Ads pages resolve them: by the Business's own active connection. */
trait SelectsAdAccounts
{
    protected function googleAccount(AssistantContext $context): ?GoogleAdsAccount
    {
        $connection = app(GoogleAdsConnectionManager::class)->findForBusiness($context->business);

        return $connection === null || ! $connection->isActive() ? null : GoogleAdsAccount::query()
            ->where('business_id', $context->business->id)->where('business_google_connection_id', $connection->id)->whereNotNull('selected_at')->first();
    }

    protected function metaAccount(AssistantContext $context): ?MetaAdsAccount
    {
        $connection = app(MetaAdsConnectionManager::class)->findForBusiness($context->business);

        return $connection === null || ! $connection->isActive() ? null : MetaAdsAccount::query()
            ->where('business_id', $context->business->id)->where('business_meta_connection_id', $connection->id)->whereNotNull('selected_at')->first();
    }
}
