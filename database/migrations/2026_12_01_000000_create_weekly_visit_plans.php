<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('weekly_visit_plans')) {
            Schema::create('weekly_visit_plans', function (Blueprint $table) {
                $table->id();
                $table->date('week_start')->unique();
                $table->timestamp('published_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('weekly_visit_plan_items')) {
            Schema::create('weekly_visit_plan_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('weekly_visit_plan_id')
                    ->constrained('weekly_visit_plans')
                    ->cascadeOnDelete();
                $table->date('scheduled_date')->nullable();
                $table->foreignId('sales_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('sales_name')->nullable();
                $table->unsignedBigInteger('partner_id')->nullable();
                $table->string('partner_identifier')->nullable();
                $table->string('customer_name')->nullable();
                $table->string('priority')->nullable();
                $table->text('task')->nullable();
                $table->json('errors')->nullable();
                $table->unsignedInteger('row_number');
                $table->timestamps();

                $table->index(['weekly_visit_plan_id', 'scheduled_date']);
                $table->index(['sales_user_id', 'scheduled_date']);
                $table->index(['partner_id', 'scheduled_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_visit_plan_items');
        Schema::dropIfExists('weekly_visit_plans');
    }
};
