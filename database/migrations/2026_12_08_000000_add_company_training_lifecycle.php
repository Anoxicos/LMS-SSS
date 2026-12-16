<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Models\Course;
use App\Services\CourseVersion;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->string('timezone')->nullable());
        Schema::table('company_requests', function (Blueprint $table) {
            $table->string('timezone')->nullable();
            $table->boolean('recertification')->default(false);
        });
        Schema::table('company_request_user', function (Blueprint $table) {
            $table->foreignId('enrollment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('access_approved_at')->nullable();
        });
        Schema::table('enrollments', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('delivery_course_id')->nullable()->constrained('courses')->restrictOnDelete();
        });
        Schema::table('exams', fn (Blueprint $table) => $table->timestamp('training_cutoff_at')->nullable());
        Schema::table('courses', function (Blueprint $table) {
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->string('assessment_type')->default('final_exam');
            $table->unsignedBigInteger('source_course_id')->nullable();
            $table->string('version', 64)->nullable();
            $table->json('version_mapping')->nullable();
            $table->unique(['source_course_id', 'version']);
        });
        Schema::table('certificates', function (Blueprint $table) {
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->string('course_version', 64)->nullable();
        });
        Schema::create('training_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->index(['subject_type', 'subject_id']);
            $table->string('action');
            $table->text('reason')->nullable();
            $table->json('details');
            $table->timestamp('created_at');
        });

        DB::table('enrollments')->whereNotNull('company_request_id')->chunkById(500, function ($enrollments) {
            foreach ($enrollments as $enrollment) {
                DB::table('company_request_user')->where('company_request_id', $enrollment->company_request_id)
                    ->where('user_id', $enrollment->user_id)->update(['enrollment_id' => $enrollment->id]);
            }
        });

        $versions = new CourseVersion();
        Course::whereHas('enrollments')->eachById(function (Course $course) use ($versions) {
            DB::transaction(fn () => $versions->migrateEnrollments($versions->capture($course)));
        });
    }

    public function down(): void
    {
        $versions = new CourseVersion();
        Course::withoutGlobalScope('catalog_course')->whereNotNull('source_course_id')->eachById(function (Course $course) use ($versions) {
            DB::transaction(fn () => $versions->migrateEnrollments($course, true));
        });
        Schema::dropIfExists('training_events');
        Schema::table('certificates', fn (Blueprint $table) => $table->dropColumn(['revoked_at', 'revocation_reason', 'course_version']));
        Schema::table('exams', fn (Blueprint $table) => $table->dropColumn('training_cutoff_at'));
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_course_id');
            $table->dropColumn('closed_at');
        });
        DB::table('courses')->whereNotNull('source_course_id')->delete();
        Schema::table('courses', function (Blueprint $table) {
            $table->dropUnique(['source_course_id', 'version']);
            $table->dropColumn(['withdrawn_at', 'withdrawal_reason', 'assessment_type', 'source_course_id', 'version', 'version_mapping']);
        });
        Schema::table('company_request_user', function (Blueprint $table) {
            $table->dropConstrainedForeignId('enrollment_id');
            $table->dropColumn('access_approved_at');
        });
        Schema::table('company_requests', fn (Blueprint $table) => $table->dropColumn(['timezone', 'recertification']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('timezone'));
    }
};
