<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_visit_plan_items', function (Blueprint $table) {
            $table->json('warnings')->nullable()->after('errors');
            $table->timestamp('sent_at')->nullable()->after('row_number');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_visit_plan_items', function (Blueprint $table) {
            $table->dropColumn(['warnings', 'sent_at']);
        });
    }
};
