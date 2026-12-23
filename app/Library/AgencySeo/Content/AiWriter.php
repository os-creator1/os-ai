<?php

namespace App\Library\AgencySeo\Content;

use App\Library\Ai\AiGateway;
use App\Library\Ai\AiRequest;
use App\Library\Ai\Enums\AiLane;
use App\Library\Ai\Enums\AiModelRoute;
use App\Library\Ai\Enums\AiUsageCategory;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\SpendGate;
use App\Library\AgencySeo\SpendMeter;
use App\Library\Seo\Content\ArticleClaimGuard;
use App\Models\AgencySeoContent;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Support\Facades\Log;

/**
 * Optional paid rewrite of a template draft through the existing AI gateway (the agency's budget, attributed to the
 * client; per-request cap) and the agency's own authorization and monthly maximum. The model is given only recorded facts; a result that states
 * something MotionGrove cannot back (ArticleClaimGuard) or adds a link is thrown away and the template kept.
 */
final class AiWriter
{
    /** Worst case per draft at the route's list price, micro-USD. */
    public const ESTIMATE = ['article' => 70_000, 'other' => 1_500];

    public function __construct(private readonly AiGateway $gateway, private readonly SpendGate $spend, private readonly ArticleClaimGuard $claims) {}

    public static function enabled(): bool
    {
        return (bool) config('agency_seo.ai_content.enabled');
    }

    public function improve(Workspace $agency, Business $business, AgencySeoContent $content, array $facts): bool
    {
        if (! self::enabled() || $content->source !== 'template' || $content->type === 'internal_link'
            || $this->spend->active((int) $agency->id, (int) $business->id, SpendGate::AI_CONTENT) === null) {
            return false;
        }
        $article = $content->type === 'article';
        $route = $article ? AiModelRoute::ContentWriter : AiModelRoute::Routine;
        $estimate = self::ESTIMATE[$article ? 'article' : 'other'];
        $known = json_encode(['business' => $facts['business']['name'], 'description' => $facts['business']['description'], 'services' => $facts['services'],
            'city' => $content->meta['city'] ?? null, 'served_areas' => $facts['locations'][0]['areas'] ?? [], 'phone' => $facts['business']['phone'],
            'photo_descriptions' => array_slice(array_values(array_filter(array_column($facts['photos'] ?? [], 'alt'))), 0, 8)], JSON_UNESCAPED_UNICODE);
        $messages = [
            ['role' => 'system', 'content' => 'You improve a draft for a local business. Use only the facts given. Never state prices, years in business, awards, guarantees, availability, reviews, events or places that are not in the facts. No keyword stuffing, no links, no promises about results. '
                .($content->type === 'gbp_post' ? 'At most 900 characters, plain text, no phone number.' : 'Markdown with ## headings.').' Reply with the improved text only.'],
            ['role' => 'user', 'content' => "FACTS:\n".$known."\n\nTITLE: ".$content->title."\n\nDRAFT:\n".$content->body],
        ];

        try {
            $text = $this->spend->run((int) $agency->id, $business, SpendGate::AI_CONTENT, $estimate, 'ai:'.$content->uid, function (SpendMeter $meter) use ($agency, $business, $route, $messages, $article, $content) {
                $result = $this->gateway->complete(AiRequest::forWorkspace($agency, $business, AiUsageCategory::SeoContent, AiLane::Product, $route,
                    $messages, $article ? 3000 : 600, 'agency-seo:'.$content->uid, null));
                if (! $result->ok) {
                    if (($charged = (int) ($result->ledgerEntry?->actual_cost_microusd ?? 0)) > 0) {
                        $meter->charge($charged);
                    }
                    throw new ExecutionRefused('The AI writer was not available.');
                }

                return [$result->content, (int) ($result->ledgerEntry?->actual_cost_microusd ?? 0)];
            });
        } catch (ExecutionRefused) {
            return false;
        } catch (\Throwable $e) {
            Log::warning('Agency SEO AI rewrite failed.', ['content' => $content->uid, 'exception' => $e::class]);

            return false;
        }
        $text = trim((string) $text);
        if ($text === '' || mb_strlen($text) > ContentTypes::limit($content->type) || preg_match('#https?://|www\.#i', $text)
            || $this->claims->hardFindings($business, $text) !== []) {
            return false;
        }
        $content->update(['body' => $text, 'source' => 'ai', 'cost_micros' => (int) \Illuminate\Support\Facades\DB::table('agency_seo_spend')->where('idempotency_key', 'ai:'.$content->uid)->value('micros')]);

        return true;
    }
}
