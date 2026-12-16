<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_details', function (Blueprint $table) {
            $table->boolean('uses_assigned_questions')->default(false);
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->foreignId('plan_detail_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_detail_id');
        });

        Schema::table('plan_details', function (Blueprint $table) {
            $table->dropColumn('uses_assigned_questions');
        });
    }
};
