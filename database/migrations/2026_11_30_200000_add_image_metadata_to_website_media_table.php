<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_media', function (Blueprint $table) {
            $table->string('title')->nullable()->after('original_name');
            $table->string('alt_text')->nullable()->after('title');
            $table->text('description')->nullable()->after('alt_text');
        });

        DB::table('website_media')
            ->whereNull('title')
            ->update(['title' => DB::raw('original_name')]);
    }

    public function down(): void
    {
        Schema::table('website_media', function (Blueprint $table) {
            $table->dropColumn(['title', 'alt_text', 'description']);
        });
    }
};
