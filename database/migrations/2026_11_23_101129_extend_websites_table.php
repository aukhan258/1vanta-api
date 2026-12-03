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
        Schema::table('websites', function (Blueprint $table) {
            $table->foreignId('admin_id')->nullable()->constrained('users')->cascadeOnDelete()->after('id');
            $table->string('domain', 253)->nullable()->unique()->after('url');
            $table->string('category', 120)->nullable()->after('domain');
            $table->text('description')->nullable()->after('category');
            $table->string('logo', 2048)->nullable()->after('description');
            $table->string('favicon', 2048)->nullable()->after('logo');
            $table->string('status', 20)->default('active')->after('favicon');
            $table->string('language', 10)->default('en')->after('status');
            $table->string('timezone', 80)->default('UTC')->after('language');
            $table->json('settings')->nullable()->after('timezone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn([
                'admin_id',
                'domain',
                'category',
                'description',
                'logo',
                'favicon',
                'status',
                'language',
                'timezone',
                'settings',
            ]);
        });
    }
};
