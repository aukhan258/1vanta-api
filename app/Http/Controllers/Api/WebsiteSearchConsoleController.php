<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Website;
use App\Services\GoogleAccessTokenService;
use App\Services\GoogleOAuthFlowService;
use App\Services\WebsiteContentToolsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebsiteSearchConsoleController extends Controller
{
    private const SEARCH_CONSOLE_SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    private const SITES_ENDPOINT = 'https://www.googleapis.com/webmasters/v3/sites';

    public function __construct(
        private GoogleOAuthFlowService $oauth,
        private GoogleAccessTokenService $tokens,
        private WebsiteContentToolsService $contentTools,
    ) {}

    public function status(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);
        $connection = $website->searchConsoleConnection;
        $scopes = $this->scopes($connection?->scopes);

        return response()->json([
            'configured' => $this->oauth->isConfigured(),
            'connected' => $connection !== null,
            'has_scope' => in_array(self::SEARCH_CONSOLE_SCOPE, $scopes, true),
            'site_url' => $connection?->search_console_site_url,
            'connected_at' => $connection?->connected_at?->toIso8601String(),
        ]);
    }

    public function connect(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);
        if (! $this->oauth->isConfigured()) {
            return response()->json([
                'message' => 'Google Search Console OAuth is not configured on the server.',
            ], 503);
        }

        return response()->json([
            'authorization_url' => $this->oauth->start(
                $request->user(),
                $website,
                [self::SEARCH_CONSOLE_SCOPE],
            ),
        ]);
    }

    public function callback(Request $request): JsonResponse|Response
    {
        $state = $request->query('state');
        if (! is_string($state) || $state === '') {
            return response()->json(['message' => 'OAuth state is missing or invalid.'], 400);
        }

        $context = $this->oauth->consume($state);
        if (! $context) {
            return response()->json(['message' => 'OAuth state is expired or invalid.'], 400);
        }

        $website = Website::query()->find($context['website_id']);
        $user = User::query()->find($context['user_id']);
        if (! $website || ! $user || ! Gate::forUser($user)->allows('update', $website)) {
            return response()->json(['message' => 'The website connection is no longer authorized.'], 403);
        }

        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || trim($code) === '') {
            return $this->popupResponse($website, 'error');
        }
        if (! $this->oauth->isConfigured()) {
            Log::warning('Google Search Console OAuth configuration is incomplete.', [
                'website_id' => $website->getKey(),
            ]);

            return $this->popupResponse($website, 'error');
        }

        try {
            $response = Http::asForm()
                ->timeout(15)
                ->post('https://oauth2.googleapis.com/token', [
                    'code' => $code,
                    'client_id' => config('services.google_search_console.client_id'),
                    'client_secret' => config('services.google_search_console.client_secret'),
                    'redirect_uri' => config('services.google_search_console.redirect_uri'),
                    'grant_type' => 'authorization_code',
                ]);
        } catch (ConnectionException) {
            Log::warning('Google Search Console token exchange could not reach Google.', [
                'website_id' => $website->getKey(),
            ]);

            return $this->popupResponse($website, 'error');
        }

        $tokens = $response->json();
        $accessToken = is_array($tokens) ? ($tokens['access_token'] ?? null) : null;
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            Log::warning('Google Search Console token exchange was rejected.', [
                'website_id' => $website->getKey(),
                'status' => $response->status(),
            ]);

            return $this->popupResponse($website, 'error');
        }

        $connection = $website->searchConsoleConnection()->firstOrNew();
        $refreshToken = is_array($tokens) && is_string($tokens['refresh_token'] ?? null)
            ? $tokens['refresh_token']
            : $connection->refresh_token;
        if (! is_string($refreshToken) || $refreshToken === '') {
            Log::warning('Google did not provide a refresh token for Search Console.', [
                'website_id' => $website->getKey(),
            ]);

            return $this->popupResponse($website, 'error');
        }

        $expiresIn = is_array($tokens) && is_numeric($tokens['expires_in'] ?? null)
            ? (int) $tokens['expires_in']
            : null;
        $existingScopes = $this->scopes($connection->scopes);
        $grantedScopes = is_array($tokens) && is_string($tokens['scope'] ?? null)
            ? $this->scopes($tokens['scope'])
            : $context['scopes'];
        $connection->fill([
            'user_id' => $user->getKey(),
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => $expiresIn !== null ? now()->addSeconds($expiresIn) : null,
            'scopes' => implode(' ', array_values(array_unique(array_merge($existingScopes, $grantedScopes, $context['scopes'])))),
            'connected_at' => now(),
        ])->save();

        return $this->popupResponse($website, 'connected');
    }

    public function sites(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        try {
            $accessToken = $this->tokens->forWebsite($website, self::SEARCH_CONSOLE_SCOPE);
            $response = Http::withToken($accessToken)->timeout(15)->get(self::SITES_ENDPOINT);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        } catch (ConnectionException) {
            return $this->googleUnavailable($website, 'Search Console sites');
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            return $this->googleRejected($website, $response->status(), 'Search Console sites');
        }

        $sites = collect($payload['siteEntry'] ?? [])
            ->filter(fn ($site): bool => is_array($site) && $this->siteMatchesWebsite($site['siteUrl'] ?? null, $website))
            ->map(fn (array $site): array => [
                'site_url' => $site['siteUrl'],
                'permission_level' => $site['permissionLevel'] ?? null,
            ])
            ->values();

        return response()->json([
            'sites' => $sites,
            'selected_site_url' => $website->searchConsoleConnection?->search_console_site_url,
        ]);
    }

    public function selectSite(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);
        $validated = $request->validate([
            'site_url' => ['required', 'string', 'max:2048'],
        ]);

        try {
            $accessToken = $this->tokens->forWebsite($website, self::SEARCH_CONSOLE_SCOPE);
            $response = Http::withToken($accessToken)->timeout(15)->get(self::SITES_ENDPOINT);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        } catch (ConnectionException) {
            return $this->googleUnavailable($website, 'Search Console site selection');
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            return $this->googleRejected($website, $response->status(), 'Search Console site selection');
        }

        $allowed = collect($payload['siteEntry'] ?? [])->contains(
            fn ($site): bool => is_array($site)
                && ($site['siteUrl'] ?? null) === $validated['site_url']
                && $this->siteMatchesWebsite($site['siteUrl'], $website),
        );
        if (! $allowed) {
            return response()->json([
                'message' => 'Choose a Search Console property belonging to this website.',
            ], 422);
        }

        $connection = $website->searchConsoleConnection;
        if (! $connection) {
            return response()->json(['message' => 'Connect a Google account first.'], 409);
        }
        $connection->forceFill(['search_console_site_url' => $validated['site_url']])->save();

        return response()->json(['site_url' => $validated['site_url']]);
    }

    public function report(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);
        $siteUrl = $website->searchConsoleConnection?->search_console_site_url;
        if (! $siteUrl) {
            return response()->json(['message' => 'Select this website’s Search Console property first.'], 409);
        }

        $startDate = now()->subDays(28)->toDateString();
        $endDate = now()->subDay()->toDateString();

        try {
            $accessToken = $this->tokens->forWebsite($website, self::SEARCH_CONSOLE_SCOPE);
            $response = Http::withToken($accessToken)->timeout(15)->post(
                self::SITES_ENDPOINT.'/'.rawurlencode($siteUrl).'/searchAnalytics/query',
                [
                    'startDate' => $startDate,
                    'endDate' => $endDate,
                    'dimensions' => ['date'],
                    'rowLimit' => 28,
                    'searchType' => 'web',
                ],
            );
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        } catch (ConnectionException) {
            return $this->googleUnavailable($website, 'Search Console report');
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            return $this->googleRejected($website, $response->status(), 'Search Console report');
        }

        $rows = collect($payload['rows'] ?? [])->map(fn (array $row): array => [
            'date' => $row['keys'][0] ?? null,
            'clicks' => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'ctr' => (float) ($row['ctr'] ?? 0),
            'position' => (float) ($row['position'] ?? 0),
        ])->values();
        $clicks = $rows->sum('clicks');
        $impressions = $rows->sum('impressions');

        return response()->json([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'totals' => [
                'clicks' => $clicks,
                'impressions' => $impressions,
                'ctr' => $impressions > 0 ? $clicks / $impressions : 0,
                'position' => $impressions > 0
                    ? $rows->sum(fn (array $row): float => $row['position'] * $row['impressions']) / $impressions
                    : 0,
            ],
            'rows' => $rows,
        ]);
    }

    /**
     * @return list<string>
     */
    private function scopes(?string $scopes): array
    {
        return preg_split('/\s+/', trim((string) $scopes), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function siteMatchesWebsite(mixed $siteUrl, Website $website): bool
    {
        if (! is_string($siteUrl)) {
            return false;
        }

        $websiteHost = strtolower((string) (parse_url($this->contentTools->baseUrl($website), PHP_URL_HOST) ?: ''));
        if ($websiteHost === '') {
            return false;
        }

        if (str_starts_with($siteUrl, 'sc-domain:')) {
            $propertyDomain = strtolower(substr($siteUrl, strlen('sc-domain:')));

            return $websiteHost === $propertyDomain || str_ends_with($websiteHost, '.'.$propertyDomain);
        }

        return strtolower((string) parse_url($siteUrl, PHP_URL_HOST)) === $websiteHost;
    }

    private function googleUnavailable(Website $website, string $operation): JsonResponse
    {
        Log::warning('Google API request could not reach Google.', [
            'website_id' => $website->getKey(),
            'operation' => $operation,
        ]);

        return response()->json(['message' => 'Google could not be reached. Please try again.'], 502);
    }

    private function googleRejected(Website $website, int $status, string $operation): JsonResponse
    {
        Log::warning('Google API request was rejected.', [
            'website_id' => $website->getKey(),
            'operation' => $operation,
            'status' => $status,
        ]);

        return response()->json([
            'message' => 'Google rejected the request. Check that the API is enabled and the connected account has access.',
        ], $status === 403 ? 403 : 502);
    }

    private function popupResponse(Website $website, string $status): Response
    {
        $frontendUrl = rtrim((string) config('services.google_search_console.frontend_url'), '/');
        $targetOrigin = json_encode(
            $frontendUrl,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $message = json_encode([
            'type' => 'google-search-console-oauth',
            'websiteId' => (string) $website->getKey(),
            'status' => $status,
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $html = <<<HTML
            <!doctype html>
            <html lang="en">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Google connection</title></head>
            <body>
                <p>Google authorization finished. You can close this window.</p>
                <script>
                    if (window.opener && !window.opener.closed) {
                        window.opener.postMessage($message, $targetOrigin);
                        window.setTimeout(() => window.close(), 150);
                    }
                </script>
            </body>
            </html>
            HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; script-src 'unsafe-inline'",
        ]);
    }
}
