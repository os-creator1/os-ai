<?php

namespace App\Library\AgencySeo\Google;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\GoogleBusinessProfile\GoogleOAuthStateSigner;
use App\Models\Business;
use App\Models\BusinessGoogleConnection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Search Console and Analytics connections, stored in the existing product-keyed business_google_connections table
 * with the same signed, single-use OAuth state. Only the encrypted refresh token is kept.
 */
final class GoogleSeoConnector
{
    public const PRODUCTS = [GoogleConnectionProduct::SearchConsole, GoogleConnectionProduct::Analytics];

    public function __construct(private readonly GoogleSeoClient $client, private readonly GoogleOAuthStateSigner $signer) {}

    public function connection(Business $business, GoogleConnectionProduct $product): ?BusinessGoogleConnection
    {
        return BusinessGoogleConnection::query()->where('business_id', $business->id)->where('product', $product->value)->first();
    }

    /** @return string the Google consent URL */
    public function begin(Business $business, GoogleConnectionProduct $product, int $actorUserId): string
    {
        $this->assertProduct($product);
        if (! $this->client->configured()) {
            throw new ExecutionRefused('Google sign-in is not configured on this server (AGENCY_SEO_GOOGLE_REDIRECT and the OAuth client).');
        }
        $connection = $this->connection($business, $product) ?? BusinessGoogleConnection::query()->create([
            'business_id' => $business->id, 'product' => $product, 'state' => GoogleConnectionState::Pending, 'connected_by_user_id' => $actorUserId,
        ]);
        $connection->forceFill(['state' => GoogleConnectionState::Pending, 'connected_by_user_id' => $actorUserId,
            'refresh_token_encrypted' => null, 'granted_scopes' => null, 'failure_classification' => null])->save();

        return $this->client->authorizationUrl($product, $this->signer->issue($connection));
    }

    /**
     * Completes a callback. The caller has verified the state and the actor's authority over the Business.
     *
     * @param  array{b: int, p: string, n: string, e: int}  $state
     */
    public function complete(Business $business, array $state, string $code, int $actorUserId): BusinessGoogleConnection
    {
        $product = GoogleConnectionProduct::from($state['p']);
        $this->assertProduct($product);
        $connection = $this->connection($business, $product);
        if ($connection === null || (int) $connection->connected_by_user_id !== $actorUserId || ! $this->signer->consume((int) $business->id, $product, $state['n'])) {
            throw new ExecutionRefused('This sign-in link is no longer valid. Start again.');
        }
        $grant = $this->client->exchangeCode($code);
        if (($grant['refresh_token'] ?? null) === null || ! in_array($product->scope(), explode(' ', $grant['scope']), true)) {
            throw new ExecutionRefused('Google did not grant access. Start again and allow the requested permission.');
        }
        $connection->refresh()->forceFill(['state' => GoogleConnectionState::Active, 'refresh_token_encrypted' => Crypt::encryptString($grant['refresh_token']),
            'granted_scopes' => mb_substr($grant['scope'], 0, 512), 'connected_at' => now(), 'disconnected_at' => null, 'revoked_at' => null])->save();

        return $connection;
    }

    public function accessToken(BusinessGoogleConnection $connection): string
    {
        if ($connection->state !== GoogleConnectionState::Active || $connection->getRawOriginal('refresh_token_encrypted') === null) {
            throw new GoogleSeoError('Not connected.');
        }
        try {
            return $this->client->accessToken(Crypt::decryptString($connection->getRawOriginal('refresh_token_encrypted')));
        } catch (GoogleSeoError $e) {
            if ($e->revoked) {
                $connection->forceFill(['state' => GoogleConnectionState::Revoked, 'refresh_token_encrypted' => null, 'revoked_at' => now()])->save();
            }
            throw $e;
        }
    }

    /** @return list<array{id: string, label: string}> */
    public function properties(Business $business, GoogleConnectionProduct $product): array
    {
        $connection = $this->connection($business, $product) ?? throw new ExecutionRefused('Connect the Google account first.');

        return $this->client->properties($product, $this->accessToken($connection));
    }

    /** Only a property the grant can actually read may be chosen. */
    public function select(Business $business, GoogleConnectionProduct $product, string $propertyId, int $actorUserId): void
    {
        $match = collect($this->properties($business, $product))->firstWhere('id', $propertyId)
            ?? throw new ExecutionRefused('That property is not available to the connected Google account.');
        // One step with respect to a running sync, which locks the same row before it stores anything.
        DB::transaction(function () use ($business, $product, $propertyId, $actorUserId, $match): void {
            $previous = DB::table('seo_google_properties')->where('business_id', $business->id)->where('product', $product->value)->lockForUpdate()->value('property_id');
            // Also after a disconnect, when nothing says which property the stored numbers came from.
            if ($previous !== $propertyId) {
                DB::table('seo_google_metrics')->where('business_id', $business->id)->where('product', $product->value)->delete();
            }
            DB::table('seo_google_properties')->updateOrInsert(['business_id' => $business->id, 'product' => $product->value],
                ['property_id' => $propertyId, 'label' => mb_substr($match['label'], 0, 255), 'selected_by_user_id' => $actorUserId,
                    'last_synced_at' => null, 'last_error' => null, 'updated_at' => now(), 'created_at' => now()]);
        });
    }

    public function disconnect(Business $business, GoogleConnectionProduct $product): void
    {
        $this->assertProduct($product);
        $this->connection($business, $product)?->forceFill(['state' => GoogleConnectionState::Disconnected, 'refresh_token_encrypted' => null,
            'oauth_state_nonce' => null, 'oauth_state_expires_at' => null, 'disconnected_at' => now()])->save();
        DB::table('seo_google_properties')->where('business_id', $business->id)->where('product', $product->value)->delete();
    }

    private function assertProduct(GoogleConnectionProduct $product): void
    {
        if (! in_array($product, self::PRODUCTS, true)) {
            throw new \LogicException('Not an Agency SEO Google product.');
        }
    }
}
