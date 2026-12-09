<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** People CMS: instrument registry, musicians, leadership, alumni, contributors and revisions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('people_instrument_groups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 120)->unique();
            $t->string('slug', 140)->unique();
            $t->integer('display_order')->default(0)->index();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('people_instruments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('group_id')->constrained('people_instrument_groups')->restrictOnDelete();
            $t->string('name', 120);
            $t->string('slug', 140);
            $t->integer('display_order')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['group_id', 'name']);
            $t->unique(['group_id', 'slug']);
            $t->index(['group_id', 'display_order']);
        });

        Schema::create('people_musicians', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('first_name', 120);
            $t->string('last_name', 120)->default('');
            $t->string('display_name', 240);
            $t->string('musical_role', 180)->default('');
            $t->string('profile_slug', 180)->unique();
            $t->text('biography');
            $t->foreignUuid('portrait_media_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->text('portrait_alt_text');
            $t->string('image_credit', 500)->default('');
            $t->boolean('active')->default(true);
            $t->string('status', 24)->default('draft');
            $t->boolean('review_required')->default(false);
            $t->text('review_reason');
            $t->integer('display_order')->default(0);
            $t->timestamps();
            $t->index(['status', 'display_order']);
        });

        Schema::create('people_musician_instruments', function (Blueprint $t) {
            $t->foreignUuid('musician_id')->constrained('people_musicians')->cascadeOnDelete();
            $t->foreignUuid('instrument_id')->constrained('people_instruments')->restrictOnDelete();
            $t->integer('display_order')->default(0);
            $t->timestamp('created_at')->useCurrent();
            $t->primary(['musician_id', 'instrument_id']);
        });

        Schema::create('people_leadership_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('musician_id')->constrained('people_musicians')->restrictOnDelete();
            $t->string('title', 180);
            $t->string('musical_role', 180)->default('');
            $t->text('description');
            $t->boolean('active')->default(true);
            $t->string('status', 24)->default('draft');
            $t->boolean('review_required')->default(false);
            $t->text('review_reason');
            $t->integer('display_order')->default(0);
            $t->timestamps();
            $t->index(['status', 'display_order']);
        });

        Schema::create('people_record_revisions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('resource', 40);
            $t->uuid('record_id');
            $t->unsignedInteger('revision_number');
            $t->json('snapshot');
            $t->string('status', 24)->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['resource', 'record_id', 'revision_number'], 'people_record_revisions_number_uq');
            $t->index(['resource', 'record_id', 'created_at'], 'people_record_revisions_created_idx');
        });

        Schema::create('people_alumni', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 240);
            $t->string('former_leadership_responsibility', 240)->default('');
            $t->string('instrument', 180)->default('');
            $t->text('biography');
            $t->foreignUuid('portrait_media_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->text('portrait_alt_text');
            $t->string('image_credit', 500)->default('');
            $t->string('profile_link', 2048)->default('');
            $t->string('status', 24)->default('draft');
            $t->integer('display_order')->default(0);
            $t->timestamps();
            $t->index(['status', 'display_order']);
        });

        Schema::create('people_contributors', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 240);
            $t->string('contributor_type', 24);
            $t->text('description');
            $t->foreignUuid('image_media_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->text('image_alt_text');
            $t->string('image_credit', 500)->default('');
            $t->string('external_link', 2048)->default('');
            $t->string('status', 24)->default('draft');
            $t->integer('display_order')->default(0);
            $t->timestamps();
            $t->index(['status', 'display_order']);
        });

        $statuses = "('draft', 'published', 'unpublished', 'archived')";
        foreach ([
            "ALTER TABLE people_musicians ADD CONSTRAINT people_musicians_status_check CHECK (status IN {$statuses})",
            "ALTER TABLE people_musicians ADD CONSTRAINT people_musicians_review_status_check CHECK (NOT review_required OR status <> 'published')",
            "ALTER TABLE people_leadership_assignments ADD CONSTRAINT people_leadership_status_check CHECK (status IN {$statuses})",
            "ALTER TABLE people_leadership_assignments ADD CONSTRAINT people_leadership_review_status_check CHECK (NOT review_required OR status <> 'published')",
            "ALTER TABLE people_alumni ADD CONSTRAINT people_alumni_status_check CHECK (status IN {$statuses})",
            "ALTER TABLE people_contributors ADD CONSTRAINT people_contributors_status_check CHECK (status IN {$statuses})",
            "ALTER TABLE people_contributors ADD CONSTRAINT people_contributors_type_check CHECK (contributor_type IN ('individual', 'organisation'))",
            "ALTER TABLE people_record_revisions ADD CONSTRAINT people_record_revisions_resource_check CHECK (resource IN ('musicians', 'instrument-groups', 'instruments', 'leadership', 'alumni', 'contributors'))",
            'ALTER TABLE people_record_revisions ADD CONSTRAINT people_record_revisions_number_check CHECK (revision_number > 0)',
        ] as $sql) {
            DB::statement($sql);
        }
    }

    public function down(): void
    {
        foreach (['people_contributors', 'people_alumni', 'people_record_revisions', 'people_leadership_assignments',
            'people_musician_instruments', 'people_musicians', 'people_instruments', 'people_instrument_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
