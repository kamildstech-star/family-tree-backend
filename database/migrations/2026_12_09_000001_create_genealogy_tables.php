<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('display_name', 120);
            $table->text('description')->nullable();
            $table->string('display_timezone', 80)->default('Asia/Karachi');
            $table->unsignedTinyInteger('default_tree_depth')->default(3);
            $table->timestamps();
        });
        DB::table('family_settings')->insert(['id' => 1, 'display_name' => 'Family Tree', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('family_graph_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });
        DB::table('family_graph_state')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('persons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('full_name', 200);
            $table->string('alternate_name', 200)->nullable();
            $table->string('gender', 16)->default('unknown');
            $table->string('life_status', 16)->default('unknown');
            foreach (['birth', 'death'] as $date) {
                $table->unsignedSmallInteger($date.'_year')->nullable();
                $table->unsignedTinyInteger($date.'_month')->nullable();
                $table->unsignedTinyInteger($date.'_day')->nullable();
                $table->string($date.'_precision', 10)->default('unknown');
                $table->string($date.'_qualifier', 10)->default('exact');
            }
            $table->string('birthplace', 240)->nullable();
            $table->text('biography')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archive_reason', 240)->nullable();
            $table->index(['archived_at', 'full_name']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 16)->default('viewer');
            $table->boolean('is_active')->default(true);
            $table->foreignUlid('person_id')->nullable()->unique()->constrained('persons')->nullOnDelete();
        });
        Schema::create('parent_child_relationships', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('parent_id')->constrained('persons')->restrictOnDelete();
            $table->foreignUlid('child_id')->constrained('persons')->restrictOnDelete();
            $table->string('parent_role', 10);
            $table->string('lineage_kind', 16)->default('unspecified');
            $table->string('source_note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['child_id', 'parent_role'], 'parent_child_unique_role');
            $table->unique(['parent_id', 'child_id'], 'parent_child_unique_pair');
        });
        Schema::create('partnerships', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('person_a_id')->constrained('persons')->restrictOnDelete();
            $table->foreignUlid('person_b_id')->constrained('persons')->restrictOnDelete();
            $table->string('status', 24)->default('unknown');
            $table->json('start_date')->nullable();
            $table->json('end_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['person_a_id', 'person_b_id'], 'partnership_unique_pair');
        });
        Schema::create('featured_elders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('person_id')->unique()->constrained('persons')->restrictOnDelete();
            $table->string('title', 150)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_enabled')->default(true);
            $table->unsignedTinyInteger('default_depth')->default(3);
            $table->timestamps();
            $table->index(['is_enabled', 'sort_order']);
        });
        Schema::create('media', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('person_id')->nullable()->constrained('persons')->restrictOnDelete();
            $table->string('disk', 30);
            $table->string('object_key', 255)->unique();
            $table->string('thumbnail_key', 255)->unique();
            $table->string('original_filename', 255);
            $table->string('detected_mime', 40);
            $table->unsignedBigInteger('byte_size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('status', 16)->default('pending');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('caption', 240)->nullable();
            $table->timestamps();
            $table->index(['person_id', 'created_at']);
        });
        Schema::table('persons', function (Blueprint $table) {
            $table->foreignUlid('profile_media_id')->nullable()->constrained('media')->nullOnDelete();
        });
        Schema::create('audit_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 60);
            $table->string('target_type', 30);
            $table->string('target_id', 30);
            $table->json('related_person_ids');
            $table->json('change_summary');
            $table->uuid('correlation_id');
            $table->timestamp('created_at');
            $table->index(['event_type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::table('persons', fn (Blueprint $table) => $table->dropConstrainedForeignId('profile_media_id'));
        Schema::dropIfExists('media');
        Schema::dropIfExists('featured_elders');
        Schema::dropIfExists('partnerships');
        Schema::dropIfExists('parent_child_relationships');
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['person_id']);
            $table->dropUnique(['person_id']);
            $table->dropColumn(['person_id', 'role', 'is_active']);
        });
        Schema::dropIfExists('persons');
        Schema::dropIfExists('family_graph_state');
        Schema::dropIfExists('family_settings');
    }
};
