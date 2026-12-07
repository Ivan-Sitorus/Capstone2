<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-04: additive operational tables for rate limiting, audit, and
 * idempotency. This migration creates schema only; consumers (P9-02 and
 * later tasks) own every read and write.
 *
 * - rate_limits: durable, atomic rate-limit counters for environments where
 *   the cache is not shared (Vercel uses an array cache per request).
 * - audit_events: append-only credential/business audit trail. It has no
 *   updated_at column and no database triggers; append-only is an
 *   application invariant so SQLite/libSQL stays portable.
 * - idempotency_keys: stored response for a (key, scope) pair. The unique
 *   index is the concurrency backstop; expires_at supports daily pruning.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rate_limits')) {
            Schema::create('rate_limits', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 255);
                $table->string('scope', 64)->default('default');
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->unique(['key', 'scope'], 'rate_limits_key_scope_unique');
                $table->index('expires_at', 'rate_limits_expires_at_index');
            });
        }

        if (! Schema::hasTable('audit_events')) {
            Schema::create('audit_events', function (Blueprint $table): void {
                $table->id();
                $table->timestamp('occurred_at')->useCurrent();
                $table->string('event', 100);
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('subject_type', 100)->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('request_id', 64)->nullable();
                $table->text('context')->nullable()->comment('JSON object encoded as TEXT');

                $table->index('occurred_at', 'audit_events_occurred_at_index');
                $table->index('event', 'audit_events_event_index');
                $table->index('actor_id', 'audit_events_actor_id_index');
                $table->index(['subject_type', 'subject_id'], 'audit_events_subject_index');
                $table->index('request_id', 'audit_events_request_id_index');
            });
        }

        if (! Schema::hasTable('idempotency_keys')) {
            Schema::create('idempotency_keys', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 255);
                $table->string('scope', 64)->default('default');
                $table->string('request_hash', 64);
                $table->unsignedSmallInteger('response_code')->nullable();
                $table->text('response_body')->nullable();
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->unique(['key', 'scope'], 'idempotency_keys_key_scope_unique');
                $table->index('expires_at', 'idempotency_keys_expires_at_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('rate_limits');
    }
};
