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
            $table->string('dns_verification_status', 32)->default('awaiting_dns_configuration')->change();
            $table->string('connection_status', 32)->default('awaiting_dns_configuration')->change();
            $table->string('validated_domain', 253)->nullable()->after('pending_domain');
            $table->timestamp('domain_validated_at')->nullable()->after('validated_domain');
            $table->string('ssl_status', 24)->default('not_started')->after('connection_status');
        });

        DB::table('websites')
            ->whereNull('domain')
            ->whereNull('pending_domain')
            ->whereIn('connection_status', ['disconnected', 'pending'])
            ->update([
                'connection_status' => 'awaiting_dns_configuration',
                'dns_verification_status' => 'awaiting_dns_configuration',
            ]);
    }

    public function down(): void
    {
        DB::table('websites')
            ->where('connection_status', 'awaiting_dns_configuration')
            ->update([
                'connection_status' => 'disconnected',
                'dns_verification_status' => 'pending',
            ]);

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn(['validated_domain', 'domain_validated_at', 'ssl_status']);
            $table->string('dns_verification_status', 32)->default('pending')->change();
            $table->string('connection_status', 32)->default('disconnected')->change();
        });
    }
};
