<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('primary_domain', 253)->nullable()->after('domain');
        });

        Schema::create('website_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253)->unique();
            $table->string('method', 20)->nullable();
            $table->string('dns_verification_status', 32)->default('pending');
            $table->string('connection_status', 32)->default('pending');
            $table->string('ssl_status', 24)->default('not_started');
            $table->string('cloudflare_zone_id', 64)->nullable();
            $table->json('cloudflare_nameservers')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamp('domain_validated_at')->nullable();
            $table->timestamps();
            $table->index(['website_id', 'connection_status']);
        });

        $websites = DB::table('websites')->orderBy('id')->get();
        $claimedDomains = [];

        foreach ($websites as $website) {
            if ($website->domain) {
                DB::table('website_domains')->insert([
                    'website_id' => $website->id,
                    'domain' => $website->domain,
                    'method' => $website->domain_connection_method,
                    'dns_verification_status' => $website->dns_verification_status,
                    'connection_status' => $website->connection_status,
                    'ssl_status' => $website->ssl_status ?? 'not_started',
                    'cloudflare_zone_id' => $website->cloudflare_zone_id,
                    'cloudflare_nameservers' => $website->cloudflare_nameservers,
                    'is_primary' => true,
                    'domain_validated_at' => $website->domain_validated_at,
                    'created_at' => $website->created_at,
                    'updated_at' => $website->updated_at,
                ]);
                $claimedDomains[$website->domain] = true;
                DB::table('websites')->where('id', $website->id)->update([
                    'primary_domain' => $website->domain,
                ]);
            }
        }

        foreach ($websites as $website) {
            if ($website->pending_domain && ! isset($claimedDomains[$website->pending_domain])) {
                DB::table('website_domains')->insert([
                    'website_id' => $website->id,
                    'domain' => $website->pending_domain,
                    'method' => $website->domain_connection_method,
                    'dns_verification_status' => $website->dns_verification_status,
                    'connection_status' => $website->connection_status,
                    'ssl_status' => $website->ssl_status ?? 'not_started',
                    'cloudflare_zone_id' => $website->cloudflare_zone_id,
                    'cloudflare_nameservers' => $website->cloudflare_nameservers,
                    'is_primary' => false,
                    'domain_validated_at' => $website->domain_validated_at,
                    'created_at' => $website->created_at,
                    'updated_at' => $website->updated_at,
                ]);
                $claimedDomains[$website->pending_domain] = true;
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('website_domains');

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn('primary_domain');
        });
    }
};
