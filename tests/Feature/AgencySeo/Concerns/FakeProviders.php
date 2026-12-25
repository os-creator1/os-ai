<?php

namespace Tests\Feature\AgencySeo\Concerns;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Library\AgencySeo\Gbp\GbpProfileClient;
use App\Library\AgencySeo\Google\GoogleSeoClient;
use App\Library\AgencySeo\Research\KeywordDataProvider;

final class FakeGoogleSeoClient implements GoogleSeoClient
{
    /** Runs while Google is "answering", once. */
    public ?\Closure $whileAnswering = null;

    public function configured(): bool
    {
        return true;
    }

    public function authorizationUrl(GoogleConnectionProduct $product, string $state): string
    {
        return 'https://accounts.google.test/auth?state='.urlencode($state);
    }

    public function exchangeCode(string $code): array
    {
        return ['refresh_token' => 'refresh-'.$code, 'access_token' => 'access',
            'scope' => GoogleConnectionProduct::SearchConsole->scope().' '.GoogleConnectionProduct::Analytics->scope()];
    }

    public function accessToken(string $refreshToken): string
    {
        return 'access';
    }

    public function properties(GoogleConnectionProduct $product, string $accessToken): array
    {
        return [['id' => $product === GoogleConnectionProduct::SearchConsole ? 'sc-domain:snapbooth.test' : 'properties/123', 'label' => 'Snap Booth']];
    }

    public function searchAnalytics(string $accessToken, string $site, string $dimension, string $from, string $to): array
    {
        if ($this->whileAnswering !== null) {
            [$during, $this->whileAnswering] = [$this->whileAnswering, null];
            $during();
        }

        return [['date' => now()->subDays(3)->toDateString(), 'item' => $dimension === 'total' ? '' : ($dimension === 'query' ? 'photo booth rental toronto' : 'https://snapbooth.test/'),
            'clicks' => 7, 'impressions' => 90, 'position' => 6.4]];
    }

    public function organicSessions(string $accessToken, string $property, string $from, string $to): array
    {
        return [['date' => now()->subDays(3)->toDateString(), 'sessions' => 12, 'conversions' => 2]];
    }
}

final class FakeKeywordData implements KeywordDataProvider
{
    public int $calls = 0;

    public function configured(): bool
    {
        return true;
    }

    public function volumes(array $phrases, int $locationCode): array
    {
        $this->calls++;

        return ['cost' => 90_000, 'items' => [$phrases[0] => ['volume' => 320, 'competition' => 41.0, 'cpc' => 2.1, 'monthly' => []]]];
    }

    public function difficulty(array $phrases, int $countryCode): array
    {
        return ['cost' => 13_000, 'items' => [$phrases[0] => 22]];
    }

    public function competitorDomains(string $domain, int $countryCode, int $limit): array
    {
        return ['cost' => 13_000, 'items' => [['domain' => 'rivalbooths.test', 'shared' => 14, 'avg_position' => 5.2]]];
    }
}

final class FakeGbpProfile implements GbpProfileClient
{
    public array $profile = ['title' => 'Snap Booth Co', 'categories' => ['primaryCategory' => ['name' => 'categories/gcid:party_equipment', 'displayName' => 'Party equipment rental service']],
        'websiteUri' => 'https://old.example.test', 'phoneNumbers' => ['primaryPhone' => '(416) 555-0100'], 'metadata' => ['placeId' => 'ours']];

    public array $links = [];

    public array $writes = [];

    /** 'read' = reads fail once something was written; 'patch' = one write is applied but its answer is lost. */
    public ?string $failure = null;

    public function profile(string $accessToken, string $location): array
    {
        if ($this->failure === 'read' && $this->writes !== []) {
            throw new \RuntimeException('rate limited');
        }

        return $this->profile;
    }

    public function patch(string $accessToken, string $location, array $fields, string $updateMask): array
    {
        $this->writes[] = $updateMask;
        if ($updateMask === 'profile.description') {
            $this->profile['profile'] = $fields['profile'] instanceof \stdClass ? [] : $fields['profile'];
        } else {
            // Google answers a category by its name with its display name.
            if (isset($fields['categories']['primaryCategory']['name'])) {
                $fields['categories']['primaryCategory']['displayName'] = $this->askedCategory;
            }
            foreach ($fields['categories']['additionalCategories'] ?? [] as $i => $c) {
                $fields['categories']['additionalCategories'][$i]['displayName'] = 'Photo booth rental service';
            }
            $this->profile = array_merge($this->profile, $fields);
        }
        if ($this->failure === 'patch') {
            $this->failure = null;
            throw new \RuntimeException('timed out');
        }

        return $this->profile;
    }

    public function actionLinks(string $accessToken, string $location): array
    {
        return $this->links;
    }

    public function createActionLink(string $accessToken, string $location, string $uri): array
    {
        return $this->links[] = ['name' => 'locations/1/placeActionLinks/a', 'uri' => $uri, 'placeActionType' => 'APPOINTMENT'];
    }

    public function deleteActionLink(string $accessToken, string $name): void
    {
        $this->links = [];
    }

    public array $attributes = ['available' => [], 'set' => []];

    public function attributes(string $accessToken, string $location): array
    {
        return $this->attributes;
    }

    public function updateAttributes(string $accessToken, string $location, array $values): void
    {
        $this->writes[] = 'attributes';
        $this->attributes['values'] = array_merge($this->attributes['values'] ?? [], $values);
    }

    public function updateActionLink(string $accessToken, string $name, string $uri): void
    {
        $this->writes[] = 'action_link';
        $this->links = array_map(fn ($l) => $l['name'] === $name ? ['uri' => $uri] + $l : $l, $this->links);
    }

    public array $summary = ['count' => null, 'average' => null];

    public function reviewSummary(string $accessToken, string $parent): array
    {
        return $this->summary;
    }

    public function media(string $accessToken, string $parent): array
    {
        return ['count' => 3, 'newest' => now()->subYear()->toIso8601String()];
    }

    public string $askedCategory = '';

    public function category(string $accessToken, string $displayName, string $regionCode): ?string
    {
        $this->askedCategory = $displayName;

        return 'categories/gcid:photo_booth';
    }

    public function similar(string $accessToken, string $query): array
    {
        return [['location' => ['title' => 'Snap Booth Co', 'metadata' => ['placeId' => 'other'], 'storefrontAddress' => ['locality' => 'Toronto']]]];
    }
}
