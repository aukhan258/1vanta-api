<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('creation_status', 20)->default('ready');
            $table->timestamp('creation_started_at')->nullable();
            $table->timestamp('creation_ends_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn([
                'creation_status',
                'creation_started_at',
                'creation_ends_at',
            ]);
        });
    }
};
