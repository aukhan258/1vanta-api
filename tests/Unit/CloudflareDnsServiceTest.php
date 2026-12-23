<?php

namespace Tests\Unit;

use App\Exceptions\IntegrationException;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Services\CloudflareDnsService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudflareDnsServiceTest extends TestCase
{
    public function test_active_nameserver_websites_can_use_dns_management(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response([
                    'success' => true,
                    'result' => [],
                    'result_info' => ['total_pages' => 1],
                ]);
            }

            return Http::response([
                'success' => true,
                'result' => ['id' => 'zone-id', 'name' => 'example.com', 'status' => 'active'],
            ]);
        });

        $website = new Website([
            'domain_connection_method' => 'NAMESERVER',
            'connection_status' => 'active',
            'cloudflare_zone_id' => 'zone-id',
        ]);
        $website->setRelation('domains', collect());

        $this->assertSame(
            ['zone' => 'example.com', 'records' => []],
            (new CloudflareDnsService)->records($website),
        );
    }

    public function test_primary_active_nameserver_domain_supplies_the_dns_zone(): void
    {
        config(['services.cloudflare.api_token' => 'platform-token']);
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response([
                    'success' => true,
                    'result' => [],
                    'result_info' => ['total_pages' => 1],
                ]);
            }

            return Http::response([
                'success' => true,
                'result' => ['id' => 'primary-zone-id', 'name' => 'primary.example.com', 'status' => 'active'],
            ]);
        });

        $website = new Website([
            'domain_connection_method' => 'A_RECORD',
            'connection_status' => 'active',
        ]);
        $website->setRelation('domains', collect([
            new WebsiteDomain([
                'method' => 'NAMESERVER',
                'connection_status' => 'active',
                'cloudflare_zone_id' => 'primary-zone-id',
                'is_primary' => true,
            ]),
        ]));

        $this->assertSame(
            ['zone' => 'primary.example.com', 'records' => []],
            (new CloudflareDnsService)->records($website),
        );
    }

    public function test_active_a_record_websites_cannot_use_cloudflare_dns_management(): void
    {
        Http::fake();
        $website = new Website([
            'domain_connection_method' => 'A_RECORD',
            'connection_status' => 'active',
        ]);
        $website->setRelation('domains', collect());

        try {
            (new CloudflareDnsService)->records($website);
            $this->fail('A-record domains must not access the Cloudflare DNS zone editor.');
        } catch (IntegrationException $exception) {
            $this->assertSame(403, $exception->statusCode);
        }

        Http::assertNothingSent();
    }
}
