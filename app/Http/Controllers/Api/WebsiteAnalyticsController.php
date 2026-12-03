<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Services\GoogleAccessTokenService;
use App\Services\GoogleOAuthFlowService;
use App\Services\WebsiteContentToolsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebsiteAnalyticsController extends Controller
{
    private const ANALYTICS_SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    private const ACCOUNT_SUMMARIES_ENDPOINT = 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries';

    public function __construct(
        private GoogleOAuthFlowService $oauth,
        private GoogleAccessTokenService $tokens,
        private WebsiteContentToolsService $contentTools,
    ) {}

    public function status(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);
        $connection = $website->searchConsoleConnection;
        $scopes = preg_split('/\s+/', trim((string) $connection?->scopes), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return response()->json([
            'configured' => $this->oauth->isConfigured(),
            'connected' => $connection !== null
                && in_array(self::ANALYTICS_SCOPE, $scopes, true),
            'property_id' => $website->google_analytics_property_id,
        ]);
    }

    public function connect(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);
        if (! $this->oauth->isConfigured()) {
            return response()->json([
                'message' => 'Google Analytics OAuth is not configured on the server.',
            ], 503);
        }

        return response()->json([
            'authorization_url' => $this->oauth->start(
                $request->user(),
                $website,
                [self::ANALYTICS_SCOPE],
            ),
        ]);
    }

    public function properties(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        try {
            $accessToken = $this->tokens->forWebsite($website, self::ANALYTICS_SCOPE);
            $response = Http::withToken($accessToken)->timeout(15)->get(self::ACCOUNT_SUMMARIES_ENDPOINT, [
                'pageSize' => 200,
            ]);
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        } catch (ConnectionException) {
            return $this->googleUnavailable($website, 'Google Analytics properties');
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            return $this->googleRejected($website, $response->status(), 'Google Analytics properties');
        }

        $properties = collect($payload['accountSummaries'] ?? [])
            ->filter(fn ($account): bool => is_array($account))
            ->flatMap(fn (array $account): array => is_array($account['propertySummaries'] ?? null)
                ? $account['propertySummaries']
                : [])
            ->filter(fn ($property): bool => is_array($property)
                && preg_match('/\Aproperties\/\d+\z/', (string) ($property['property'] ?? '')))
            ->map(fn (array $property): array => [
                'property_id' => substr($property['property'], strlen('properties/')),
                'display_name' => $property['displayName'] ?? $property['property'],
            ])
            ->values();

        return response()->json([
            'properties' => $properties,
            'selected_property_id' => $website->google_analytics_property_id,
        ]);
    }

    public function selectProperty(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('update', $website);
        $validated = $request->validate([
            'property_id' => ['required', 'string', 'regex:/\A\d{1,32}\z/'],
        ]);

        try {
            $accessToken = $this->tokens->forWebsite($website, self::ANALYTICS_SCOPE);
            $response = Http::withToken($accessToken)->timeout(15)->get(
                'https://analyticsadmin.googleapis.com/v1beta/properties/'.$validated['property_id'].'/dataStreams',
                ['pageSize' => 200],
            );
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        } catch (ConnectionException) {
            return $this->googleUnavailable($website, 'Google Analytics property validation');
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            return $this->googleRejected($website, $response->status(), 'Google Analytics property validation');
        }

        $websiteHost = strtolower((string) parse_url(
            $this->contentTools->baseUrl($website),
            PHP_URL_HOST,
        ));
        $matchesWebsite = collect($payload['dataStreams'] ?? [])->contains(
            fn ($stream): bool => is_array($stream)
                && isset($stream['webStreamData']['defaultUri'])
                && strtolower((string) parse_url($stream['webStreamData']['defaultUri'], PHP_URL_HOST)) === $websiteHost,
        );
        if (! $matchesWebsite) {
            return response()->json([
                'message' => 'Select a Google Analytics property whose web stream matches this website domain.',
            ], 422);
        }

        $website->forceFill([
            'google_analytics_property_id' => $validated['property_id'],
        ])->save();

        return response()->json(['property_id' => $validated['property_id']]);
    }

    public function report(Website $website): JsonResponse
    {
        Gate::authorize('view', $website);
        $propertyId = $website->google_analytics_property_id;
        if (! $propertyId) {
            return response()->json(['message' => 'Connect a Google Analytics 4 property for this website first.'], 409);
        }

        $startDate = now()->subDays(28)->toDateString();
        $endDate = now()->subDay()->toDateString();
        try {
            $accessToken = $this->tokens->forWebsite($website, self::ANALYTICS_SCOPE);
            $response = Http::withToken($accessToken)->timeout(15)->post(
                'https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport',
                [
                    'dateRanges' => [['startDate' => $startDate, 'endDate' => $endDate]],
                    'dimensions' => [['name' => 'date']],
                    'metrics' => [
                        ['name' => 'activeUsers'],
                        ['name' => 'sessions'],
                        ['name' => 'screenPageViews'],
                    ],
                    'limit' => 28,
                    'orderBys' => [['dimension' => ['dimensionName' => 'date']]],
                ],
            );
        } catch (IntegrationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        } catch (ConnectionException) {
            return $this->googleUnavailable($website, 'Google Analytics report');
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            return $this->googleRejected($website, $response->status(), 'Google Analytics report');
        }

        $readValues = fn ($row): array => array_map(
            fn ($value): int => (int) ($value['value'] ?? 0),
            is_array($row['metricValues'] ?? null) ? $row['metricValues'] : [],
        );
        $rows = collect($payload['rows'] ?? [])->map(function (array $row) use ($readValues): array {
            $metrics = $readValues($row);

            return [
                'date' => $row['dimensionValues'][0]['value'] ?? null,
                'active_users' => $metrics[0] ?? 0,
                'sessions' => $metrics[1] ?? 0,
                'page_views' => $metrics[2] ?? 0,
            ];
        })->values();
        $totals = $readValues(($payload['totals'][0] ?? []));

        return response()->json([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'totals' => [
                'active_users' => $totals[0] ?? $rows->sum('active_users'),
                'sessions' => $totals[1] ?? $rows->sum('sessions'),
                'page_views' => $totals[2] ?? $rows->sum('page_views'),
            ],
            'rows' => $rows,
        ]);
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
            'message' => 'Google rejected the request. Check that the required Google API is enabled and the connected account has access.',
        ], $status === 403 ? 403 : 502);
    }
}
