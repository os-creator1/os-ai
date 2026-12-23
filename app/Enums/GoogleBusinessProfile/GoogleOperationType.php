<?php

namespace App\Enums\GoogleBusinessProfile;

/**
 * GBP Slice A contract §11.3.2 — closed set. Every value describes a READ
 * or a local lifecycle transition; there is deliberately no mutation
 * operation type, because Slice A writes nothing to Google (§6, §14.2).
 */
enum GoogleOperationType: string
{
    case ConnectInitiated = 'connect_initiated';
    case ConnectCompleted = 'connect_completed';
    case ConnectFailed = 'connect_failed';
    case TokenRefreshed = 'token_refreshed';
    case Disconnected = 'disconnected';
    case AccountsEnumerated = 'accounts_enumerated';
    case LocationsEnumerated = 'locations_enumerated';
    case LocationBound = 'location_bound';
    case LocationUnbound = 'location_unbound';
    case MirrorRefreshed = 'mirror_refreshed';
    case MirrorPurged = 'mirror_purged';

    /**
     * SEO Contract 18 §7.3 / §21.B — extended ADDITIVELY for the second
     * Google product. The operations ledger is SHARED across products
     * (§7.3), so Search Console work is recorded in the same table with its
     * own types rather than in a parallel ledger.
     *
     * ADDITIVE MEANS ADDITIVE: every case above keeps its exact value, and
     * nothing here renames, reuses or repurposes one. Persisted rows written
     * before this change therefore still resolve, which is what makes the
     * shared ledger safe to extend.
     *
     * The connect/token/disconnect lifecycle above is deliberately NOT
     * duplicated per product: those types are product-neutral and the
     * connection row they reference already carries the product, so a
     * `search_console` connect is `connect_completed` on a `search_console`
     * row. Only the operations that have no Business Profile equivalent get
     * new types, and each mirrors its GBP sibling's naming:
     *
     *   properties_enumerated  <- accounts_enumerated / locations_enumerated
     *   property_bound         <- location_bound
     *   property_unbound       <- location_unbound
     *   metrics_synced         <- mirror_refreshed
     *   metrics_purged         <- mirror_purged
     *
     * Nothing in Sub-slice B emits these; Sub-slice C does. They are
     * declared now because §7.3 assigns the additive extension to this
     * sub-slice, and because a value that exists before its first writer
     * cannot be invented ad hoc at the call site later.
     *
     * All values fit `business_google_operations.operation_type`
     * (varchar(40)).
     */
    case PropertiesEnumerated = 'properties_enumerated';

    case PropertyBound = 'property_bound';

    case PropertyUnbound = 'property_unbound';

    case MetricsSynced = 'metrics_synced';

    case MetricsPurged = 'metrics_purged';

    /**
     * Google Ads Module V1 contract §15 — extended ADDITIVELY for the third
     * Google product, on the same rules as the Search Console block above
     * (no existing value renamed or repurposed; all <= varchar(40)).
     * Connect / refresh / disconnect reuse the product-neutral types.
     */
    case AdsAccountsListed = 'ads_accounts_listed';

    case AdsAccountSelected = 'ads_account_selected';

    case AdsSync = 'ads_sync';

    case AdsCampaignStatusChanged = 'ads_campaign_status_changed';

    case AdsKeywordStatusChanged = 'ads_keyword_status_changed';

    case AdsNegativeKeywordAdded = 'ads_negative_keyword_added';

    /**
     * Google publishing queue (docs/product/GBP-PUBLISHING.md) — extended ADDITIVELY on the same rules.
     * Each publishing type is a write a person approved item by item; reviews_read is the one read.
     */
    case GbpReviewsRead = 'gbp_reviews_read';

    case GbpPostPublished = 'gbp_post_published';

    case GbpPhotoUploaded = 'gbp_photo_uploaded';

    case GbpReviewReplyPublished = 'gbp_review_reply_published';
    /** Agency SEO: reading the whole profile for an audit, and sending one approved profile edit. */
    case GbpProfileRead = 'gbp_profile_read';
    case GbpProfileUpdated = 'gbp_profile_updated';
}
