<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_agents', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->boolean('can_plan')->default(false);
            $table->boolean('can_build')->default(false);
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tickets', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 160);
            $table->string('type', 8);
            $table->longText('prompt');
            $table->string('status', 16)->default('open');
            $table->foreignId('source_plan_id')->nullable()->unique()->constrained('tickets');
            $table->unsignedBigInteger('approved_attempt_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'type', 'id']);
        });

        Schema::create('ticket_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained();
            $table->foreignId('ticket_agent_id')->constrained();
            $table->string('status', 16)->default('active');
            $table->timestamp('expires_at');
            $table->timestamp('finished_at')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at', 'id']);
            $table->index(['ticket_agent_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_attempts');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ticket_agents');
    }
};
