<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_posts', function (Blueprint $table): void {
            $table->json('layout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_posts', function (Blueprint $table): void {
            $table->dropColumn('layout');
        });
    }
};
