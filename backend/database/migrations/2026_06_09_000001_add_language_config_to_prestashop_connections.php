<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prestashop_connections', function (Blueprint $table) {
            $table->json('language_config')->nullable()->after('api_key');
        });
    }

    public function down(): void
    {
        Schema::table('prestashop_connections', function (Blueprint $table) {
            $table->dropColumn('language_config');
        });
    }
};
