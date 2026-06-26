<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prestashop_connections', function (Blueprint $table) {
            $table->string('prestashop_shop_id', 64)->nullable()->after('api_key');
            $table->string('prestashop_shop_name', 255)->nullable()->after('prestashop_shop_id');
        });
    }

    public function down(): void
    {
        Schema::table('prestashop_connections', function (Blueprint $table) {
            $table->dropColumn(['prestashop_shop_id', 'prestashop_shop_name']);
        });
    }
};