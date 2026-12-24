<?php

namespace App\Library\GbpAutopilot;

use App\Enums\Website\WebsiteAssetPurpose;
use App\Library\AgencySeo\ExecutionRefused;
use App\Models\Business;
use App\Models\GbpMediaApproval;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\WebsiteAsset;

/**
 * What a person decided about each of the business's own photos: approved (they hold the rights and the client agreed)
 * or excluded (never send it). Only approved photos may be uploaded automatically.
 */
final class MediaRights
{
    public const CATEGORIES = ['ADDITIONAL' => 'Other', 'EXTERIOR' => 'Exterior', 'INTERIOR' => 'Interior', 'PRODUCT' => 'Product',
        'AT_WORK' => 'At work', 'TEAMS' => 'Team', 'COVER' => 'Cover', 'LOGO' => 'Logo'];

    public static function decision(int $businessId, int $assetId): ?GbpMediaApproval
    {
        return GbpMediaApproval::query()->where('business_id', $businessId)->where('website_asset_id', $assetId)->first();
    }

    /** @return list<int> */
    public static function excluded(int $businessId): array
    {
        return GbpMediaApproval::query()->where('business_id', $businessId)->where('decision', 'excluded')->pluck('website_asset_id')->map(fn ($v) => (int) $v)->all();
    }

    /** The newest published photo recorded as approved for Google, preferring the one a draft chose. */
    public static function approvedPhoto(Business $business, ?int $preferred = null): ?WebsiteAsset
    {
        $approved = GbpMediaApproval::query()->where('business_id', $business->id)->where('decision', 'approved')->pluck('website_asset_id')->map(fn ($v) => (int) $v);
        $photos = self::photos($business)->filter(fn (WebsiteAsset $a): bool => $approved->contains((int) $a->id));

        return ($preferred === null ? null : $photos->firstWhere('id', $preferred)) ?? $photos->first();
    }

    /** The business's published gallery photos, newest first. */
    public static function photos(Business $business): \Illuminate\Support\Collection
    {
        return WebsiteAsset::query()->whereHas('website', fn ($q) => $q->where('business_id', $business->id))
            ->where('purpose', WebsiteAssetPurpose::Gallery->value)->whereIn('mime_type', ['image/jpeg', 'image/png'])
            ->whereNotNull('first_published_at')->orderByDesc('id')->limit(60)->get();
    }

    /** @throws ExecutionRefused */
    public function decide(User $actor, Business $business, int $assetId, string $decision, string $category): void
    {
        if (! in_array($decision, ['approved', 'excluded'], true) || ! self::photos($business)->contains('id', $assetId)) {
            throw new ExecutionRefused('That photo is not available.');
        }
        GbpMediaApproval::query()->updateOrCreate(['business_id' => $business->id, 'website_asset_id' => $assetId], [
            'decision' => $decision, 'category' => isset(self::CATEGORIES[$category]) ? $category : 'ADDITIONAL',
            'decided_by_user_id' => $actor->id, 'decided_at' => now(),
        ]);
        if ($decision === 'excluded') {
            GbpPublishItem::query()->where('business_id', $business->id)->where('website_asset_id', $assetId)
                ->whereIn('status', [GbpPublishItem::STATUS_DRAFT, GbpPublishItem::STATUS_APPROVED])
                ->update(['status' => GbpPublishItem::STATUS_REJECTED, 'failure_reason' => 'photo_excluded']);
        }
    }
}
