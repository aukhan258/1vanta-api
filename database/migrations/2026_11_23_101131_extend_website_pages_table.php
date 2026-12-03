<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('website_pages', function (Blueprint $table) {
            $table->string('path', 255)->nullable()->after('slug');
            $table->string('status', 20)->default('published')->after('path');
            $table->unsignedInteger('sort_order')->default(0)->after('status');
            $table->string('seo_title', 120)->nullable()->after('sort_order');
            $table->text('meta_description')->nullable()->after('seo_title');
            $table->string('featured_image', 2048)->nullable()->after('meta_description');
            $table->index(['website_id', 'path'], 'website_pages_website_id_path_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('website_pages', function (Blueprint $table) {
            $table->dropIndex('website_pages_website_id_path_index');
            $table->dropColumn([
                'path',
                'status',
                'sort_order',
                'seo_title',
                'meta_description',
                'featured_image',
            ]);
        });
    }
};
