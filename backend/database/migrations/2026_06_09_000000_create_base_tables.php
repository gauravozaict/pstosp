<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->string('shop_domain')->unique();
            $table->text('access_token');
            $table->text('scopes')->nullable();
            $table->string('location_gid')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamp('uninstalled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('prestashop_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('api_url');
            $table->text('api_key');
            $table->boolean('debug_mode')->default(false);
            $table->timestamps();
        });

        Schema::create('migration_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('status');
            $table->string('shopify_location_gid')->nullable();
            $table->json('redirect_config')->nullable();
            $table->string('report_path')->nullable();
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('succeeded')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'type', 'status']);
        });

        Schema::create('migration_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('migration_run_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type');
            $table->string('source_id');
            $table->string('shopify_gid')->nullable();
            $table->string('status');
            $table->string('fingerprint', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->json('error_context')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['migration_run_id', 'entity_type', 'source_id'], 'mig_item_run_entity_source_unique');
            $table->index(['migration_run_id', 'status']);
            $table->index(['migration_run_id', 'entity_type', 'shopify_gid'], 'mig_item_run_entity_gid_idx');
        });

        Schema::create('shopify_id_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type');
            $table->string('source_id');
            $table->string('shopify_gid');
            $table->timestamps();
            $table->unique(['shop_id', 'entity_type', 'source_id']);
            $table->index(['shop_id', 'entity_type']);
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('state_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('state_type', 64);
            $table->string('prestashop_state', 128);
            $table->string('shopify_status', 64);
            $table->timestamps();
            $table->unique(['shop_id', 'state_type', 'prestashop_state'], 'state_mappings_shop_type_state_unique');
        });

        Schema::create('url_redirect_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('migration_run_id')->nullable()->constrained()->onDelete('set null');
            $table->string('source_type');
            $table->string('prestashop_source_id');
            $table->string('old_url', 1024);
            $table->string('new_url', 1024);
            $table->string('shopify_redirect_id')->nullable();
            $table->string('status')->default('pending');
            $table->text('error_message')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'source_type', 'prestashop_source_id'], 'urm_shop_type_source_unique');
            $table->index(['shop_id', 'source_type'], 'urm_shop_type_idx');
            $table->index(['shop_id', 'status'], 'urm_shop_status_idx');
        });

        Schema::create('shopify_media_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('source_type');
            $table->string('prestashop_product_id');
            $table->string('prestashop_image_id');
            $table->string('prestashop_variant_id')->nullable();
            $table->string('shopify_media_id')->nullable();
            $table->string('shopify_product_id');
            $table->string('alt_text')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->string('status')->default('pending');
            $table->text('error_message')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'prestashop_product_id', 'prestashop_image_id', 'source_type'], 'media_unique');
        });

        Schema::create('order_status_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('prestashop_state_id', 64);
            $table->string('prestashop_state_name');
            $table->string('shopify_financial_status', 64)->default('');
            $table->string('shopify_fulfillment_status', 64)->default('');
            $table->string('shopify_order_status', 64)->default('open');
            $table->timestamps();
            $table->unique(['shop_id', 'prestashop_state_id'], 'order_status_mappings_shop_state_unique');
        });

        Schema::create('customer_group_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('prestashop_group_id', 64);
            $table->string('prestashop_group_name');
            $table->string('shopify_tag')->default('');
            $table->timestamps();
            $table->unique(['shop_id', 'prestashop_group_id'], 'cust_group_mappings_shop_group_unique');
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('customer_group_mappings');
        Schema::dropIfExists('order_status_mappings');
        Schema::dropIfExists('shopify_media_mappings');
        Schema::dropIfExists('url_redirect_mappings');
        Schema::dropIfExists('state_mappings');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('shopify_id_mappings');
        Schema::dropIfExists('migration_items');
        Schema::dropIfExists('migration_runs');
        Schema::dropIfExists('prestashop_connections');
        Schema::dropIfExists('shops');
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('jobs');
        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
