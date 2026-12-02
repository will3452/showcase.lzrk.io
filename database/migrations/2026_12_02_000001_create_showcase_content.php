<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_owner')->default(false);
        });

        Schema::create('content_entries', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 24);
            $table->string('slug', 160);
            $table->json('draft')->nullable();
            $table->unsignedBigInteger('published_revision_id')->nullable();
            $table->timestamp('first_published_at')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'slug']);
            $table->index(['kind', 'first_published_at']);
        });

        Schema::create('content_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_entry_id')->constrained()->cascadeOnDelete();
            $table->json('payload');
            $table->timestamp('published_at');
        });

        Schema::table('content_entries', function (Blueprint $table) {
            $table->foreign('published_revision_id')->references('id')->on('content_revisions')->nullOnDelete();
        });

        Schema::create('showcase_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('pinned_note_id')->nullable()->constrained('content_entries')->nullOnDelete();
        });

        DB::table('showcase_settings')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('showcase_settings');

        Schema::table('content_entries', function (Blueprint $table) {
            $table->dropForeign(['published_revision_id']);
        });

        Schema::dropIfExists('content_revisions');
        Schema::dropIfExists('content_entries');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_owner');
        });
    }
};
