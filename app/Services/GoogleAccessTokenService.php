<?php

namespace App\Services;

use App\Exceptions\IntegrationException;
use App\Models\Website;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GoogleAccessTokenService
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    public function forWebsite(Website $website, string $requiredScope): string
    {
        $connection = $website->searchConsoleConnection;
        if (! $connection) {
            throw new IntegrationException('Connect a Google account to this website first.', 409);
        }

        $scopes = preg_split('/\s+/', trim((string) $connection->scopes), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (! in_array($requiredScope, $scopes, true)) {
            throw new IntegrationException('Reconnect Google and grant the requested read-only access.', 409);
        }

        if ($connection->expires_at && $connection->expires_at->gt(now()->addMinute())) {
            return $connection->access_token;
        }

        try {
            $response = Http::asForm()->timeout(15)->post(self::TOKEN_ENDPOINT, [
                'client_id' => config('services.google_search_console.client_id'),
                'client_secret' => config('services.google_search_console.client_secret'),
                'refresh_token' => $connection->refresh_token,
                'grant_type' => 'refresh_token',
            ]);
        } catch (ConnectionException) {
            Log::warning('Google access token refresh could not reach Google.', [
                'website_id' => $website->getKey(),
            ]);

            throw new IntegrationException('Google could not be reached to refresh authorization.');
        }

        $payload = $response->json();
        $accessToken = is_array($payload) ? ($payload['access_token'] ?? null) : null;
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            Log::warning('Google access token refresh was rejected.', [
                'website_id' => $website->getKey(),
                'status' => $response->status(),
            ]);

            throw new IntegrationException('Google authorization expired. Reconnect the Google account.', 409);
        }

        $expiresIn = is_array($payload) && is_numeric($payload['expires_in'] ?? null)
            ? (int) $payload['expires_in']
            : 3600;
        $connection->forceFill([
            'access_token' => $accessToken,
            'expires_at' => now()->addSeconds($expiresIn),
        ])->save();

        return $accessToken;
    }
}
