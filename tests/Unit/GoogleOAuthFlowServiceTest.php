<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\Website;
use App\Services\GoogleOAuthFlowService;
use Tests\TestCase;

class GoogleOAuthFlowServiceTest extends TestCase
{
    public function test_oauth_uses_a_callback_uri_derived_from_the_laravel_app_url(): void
    {
        config([
            'app.url' => 'https://api.example.test/',
            'services.google_search_console.client_id' => 'client-id',
        ]);
        $oauth = app(GoogleOAuthFlowService::class);
        $expectedRedirectUri = 'https://api.example.test/api/oauth/google/search-console/callback';

        $this->assertSame($expectedRedirectUri, $oauth->redirectUri());

        $authorizationUrl = $oauth->start(new User, new Website, []);
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);

        $this->assertSame($expectedRedirectUri, $query['redirect_uri']);
    }
}
