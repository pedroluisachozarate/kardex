<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interventions', function (Blueprint $table) {
            $table->string('reservation_device', 64)->nullable();
            $table->boolean('duplicate_pending')->default(false);
        });
        Schema::create('equipment_reviews', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('template_id');
            $table->string('serial')->nullable();
            $table->string('code')->nullable();
            $table->json('candidates');
            $table->unsignedBigInteger('selected_asset')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_reviews');
        Schema::table('interventions', fn (Blueprint $table) => $table->dropColumn(['reservation_device', 'duplicate_pending']));
    }
};
