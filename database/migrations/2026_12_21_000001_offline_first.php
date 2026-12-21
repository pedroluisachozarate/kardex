<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interventions', function (Blueprint $t) {
            $t->unsignedBigInteger('version')->default(1);
            $t->foreignId('reserved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->boolean('has_conflict')->default(false);
            $t->uuid('pending_uuid')->nullable()->index();
            $t->boolean('pending_review')->default(false);
            $t->timestamp('opened_online_at')->nullable();
        });
        foreach (['project_equipment', 'interventions', 'photos'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('remote_id')->nullable()->unique());
        }
        Schema::table('photos', fn (Blueprint $t) => $t->timestamp('synced_at')->nullable());
        Schema::create('sync_operations', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('intervention_id')->index();
            $t->json('payload')->nullable();
            $t->json('receipt')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('sync_uploads', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('project_id');
            $t->string('path');
            $t->timestamp('created_at');
        });
        Schema::create('device_state', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->primary();
            $t->timestamp('verified_at')->nullable();
            $t->boolean('online')->default(false);
            $t->string('digest')->nullable();
        });
        Schema::create('sync_discards', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('project_id');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['sync_discards', 'device_state', 'sync_uploads', 'sync_operations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('photos', fn (Blueprint $t) => $t->dropColumn('synced_at'));
        foreach (['project_equipment', 'interventions', 'photos'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropUnique(['remote_id']);
                $t->dropColumn('remote_id');
            });
        }
        Schema::table('interventions', function (Blueprint $t) {
            $t->dropIndex(['pending_uuid']);
            $t->dropConstrainedForeignId('reserved_by');
            $t->dropColumn(['version', 'has_conflict', 'pending_uuid', 'pending_review', 'opened_online_at']);
        });
    }
};
