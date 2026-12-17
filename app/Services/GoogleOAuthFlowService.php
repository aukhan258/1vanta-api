<?php

namespace App\Services;

use App\Models\User;
use App\Models\Website;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class GoogleOAuthFlowService
{
    private const AUTHORIZATION_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const CALLBACK_PATH = '/api/oauth/google/search-console/callback';

    public function isConfigured(): bool
    {
        $clientId = config('services.google_search_console.client_id');
        $clientSecret = config('services.google_search_console.client_secret');
        $redirectUri = $this->redirectUri();
        $frontendUrl = config('services.google_search_console.frontend_url');

        return is_string($clientId) && trim($clientId) !== ''
            && is_string($clientSecret) && trim($clientSecret) !== ''
            && is_string($redirectUri) && filter_var($redirectUri, FILTER_VALIDATE_URL) !== false
            && is_string($frontendUrl) && filter_var($frontendUrl, FILTER_VALIDATE_URL) !== false;
    }

    public function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').self::CALLBACK_PATH;
    }

    /**
     * @param  list<string>  $scopes
     */
    public function start(User $user, Website $website, array $scopes): string
    {
        $state = Str::random(64);
        Cache::put($this->stateCacheKey($state), [
            'user_id' => $user->getAuthIdentifier(),
            'website_id' => $website->getKey(),
            'scopes' => $scopes,
        ], now()->addMinutes(10));

        return self::AUTHORIZATION_ENDPOINT.'?'.http_build_query([
            'client_id' => config('services.google_search_console.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{user_id: int|string, website_id: int|string, scopes: list<string>}|null
     */
    public function consume(string $state): ?array
    {
        $context = Cache::pull($this->stateCacheKey($state));
        if (
            ! is_array($context)
            || ! isset($context['user_id'], $context['website_id'])
        ) {
            return null;
        }

        $scopes = $context['scopes'] ?? [];
        if (! is_array($scopes) || array_filter($scopes, 'is_string') !== $scopes) {
            return null;
        }

        return [
            'user_id' => $context['user_id'],
            'website_id' => $context['website_id'],
            'scopes' => array_values($scopes),
        ];
    }

    private function stateCacheKey(string $state): string
    {
        return 'oauth.google-search-console.'.hash('sha256', $state);
    }
}
