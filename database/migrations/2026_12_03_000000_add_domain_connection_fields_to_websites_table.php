<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('pending_domain', 253)->nullable()->unique()->after('domain');
            $table->string('domain_connection_method', 20)->nullable()->after('pending_domain');
            $table->string('cloudflare_zone_id', 64)->nullable()->after('domain_connection_method');
            $table->json('cloudflare_nameservers')->nullable()->after('cloudflare_zone_id');
            $table->string('dns_verification_status', 32)->default('pending')->after('cloudflare_nameservers');
            $table->string('connection_status', 32)->default('disconnected')->after('dns_verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropUnique(['pending_domain']);
            $table->dropColumn([
                'pending_domain',
                'domain_connection_method',
                'cloudflare_zone_id',
                'cloudflare_nameservers',
                'dns_verification_status',
                'connection_status',
            ]);
        });
    }
};
