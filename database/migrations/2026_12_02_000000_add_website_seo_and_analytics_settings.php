<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('google_analytics_property_id', 32)->nullable();
        });

        Schema::table('website_search_console_connections', function (Blueprint $table) {
            $table->string('search_console_site_url', 2048)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_search_console_connections', function (Blueprint $table) {
            $table->dropColumn('search_console_site_url');
        });

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn('google_analytics_property_id');
        });
    }
};
