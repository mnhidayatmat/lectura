<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->boolean('allow_resubmission')->default(false)->after('notify_students');
        });

        Schema::table('assessment_submissions', function (Blueprint $table) {
            $table->unsignedInteger('resubmission_count')->default(0);
            $table->json('previous_files')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->dropColumn('allow_resubmission');
        });

        Schema::table('assessment_submissions', function (Blueprint $table) {
            $table->dropColumn(['resubmission_count', 'previous_files']);
        });
    }
};
