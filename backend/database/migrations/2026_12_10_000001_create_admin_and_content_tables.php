<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared admin, content, media and audit tables.
 * Mirrors the PostgreSQL schema (migrations 0000–0004) column for column so data can be copied across.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('key', 60)->unique();
            $t->string('name', 100);
            $t->text('description')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('key', 120)->unique();
            $t->string('resource', 80);
            $t->string('action', 60);
            $t->text('description')->nullable();
        });

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->foreignUuid('role_id')->constrained('roles')->cascadeOnDelete();
            $t->foreignUuid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        Schema::create('admin_users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            // utf8mb4_0900_ai_ci is case-insensitive, so this unique index also blocks case variants.
            $t->string('email', 320)->unique();
            $t->string('full_name', 160);
            $t->text('password_hash')->nullable();
            $t->string('status', 24)->default('invited')->index();
            $t->timestamp('last_login_at')->nullable();
            $t->unsignedInteger('failed_login_count')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('password_changed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('user_roles', function (Blueprint $t) {
            $t->foreignUuid('user_id')->constrained('admin_users')->cascadeOnDelete();
            $t->foreignUuid('role_id')->constrained('roles')->restrictOnDelete();
            $t->foreignUuid('assigned_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->timestamp('assigned_at')->useCurrent();
            $t->primary(['user_id', 'role_id']);
        });

        Schema::create('admin_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('admin_users')->cascadeOnDelete();
            $t->string('token_hash', 128)->unique();
            $t->timestamp('expires_at')->index();
            $t->timestamp('last_seen_at')->useCurrent();
            $t->timestamp('revoked_at')->nullable()->index();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('content_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('content_type', 80);
            $t->string('slug', 180)->nullable();
            $t->string('title', 240);
            $t->string('status', 24)->default('draft');
            $t->json('payload');
            $t->integer('sort_order')->default(0);
            $t->uuid('published_revision_id')->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->foreignUuid('updated_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->index(['content_type', 'status']);
            $t->index(['content_type', 'sort_order']);
            // MySQL treats NULLs as distinct, matching the PostgreSQL partial unique index.
            $t->unique(['content_type', 'slug']);
        });

        Schema::create('content_revisions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('content_entry_id')->constrained('content_entries')->cascadeOnDelete();
            $t->unsignedInteger('revision_number');
            $t->json('payload');
            $t->string('title', 240);
            $t->string('status', 24);
            $t->text('change_note')->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['content_entry_id', 'revision_number']);
            $t->index(['content_entry_id', 'created_at']);
        });

        Schema::create('media_assets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('blob_path', 500)->unique();
            $t->string('original_filename', 255);
            $t->string('content_type', 120);
            $t->unsignedInteger('byte_size');
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->text('alt_text');
            $t->text('caption');
            $t->text('credit');
            $t->string('permission_status', 24)->default('not_recorded');
            $t->text('permission_notes');
            $t->string('status', 24)->default('draft')->index();
            $t->foreignUuid('uploaded_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('media_usage', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $t->foreignUuid('content_entry_id')->constrained('content_entries')->cascadeOnDelete();
            $t->string('field_key', 120);
            $t->string('placement', 120)->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('audit_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('actor_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->string('action', 120);
            $t->string('resource_type', 100);
            $t->string('resource_id', 180)->nullable();
            $t->json('metadata');
            $t->timestamp('created_at')->useCurrent()->index();
            $t->index(['resource_type', 'resource_id']);
        });

        Schema::create('site_settings', function (Blueprint $t) {
            $t->string('key', 120)->primary();
            $t->json('value');
            $t->foreignUuid('updated_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        $checks = [
            'admin_users' => [
                'admin_users_status_check' => "status IN ('invited', 'active', 'suspended', 'disabled')",
            ],
            'admin_sessions' => [
                'admin_sessions_expiry_check' => 'expires_at > created_at',
            ],
            'content_entries' => [
                'content_entries_status_check' => "status IN ('draft', 'published', 'unpublished', 'archived', 'submitted', 'reviewing', 'contacted', 'closed')",
            ],
            'media_assets' => [
                'media_assets_status_check' => "status IN ('draft', 'published', 'archived')",
                'media_assets_permission_status_check' => "permission_status IN ('not_recorded', 'pending', 'approved', 'denied', 'not_required')",
            ],
        ];
        foreach ($checks as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
            }
        }
    }

    public function down(): void
    {
        foreach (['site_settings', 'audit_events', 'media_usage', 'media_assets', 'content_revisions', 'content_entries',
            'admin_sessions', 'user_roles', 'admin_users', 'role_permissions', 'permissions', 'roles'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
