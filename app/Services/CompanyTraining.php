<?php

namespace App\Services;

use App\Models\CompanyRequest;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyTraining
{
    public static function record(Model $subject, string $action, ?string $reason = null, array $details = []): void
    {
        DB::table('training_events')->insert([
            'actor_id' => auth()->id(),
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'action' => $action,
            'reason' => $reason,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function changeDeadline(CompanyRequest $request, string $endDate, string $reason): void
    {
        $previous = $request->end_date->toDateString();
        $request->end_date = $endDate;

        if ($endDate <= $previous || $request->cutoffAt()->lte(now())) {
            throw ValidationException::withMessages(['end_date' => __('Choose a later end date that is today or in the future.')]);
        }

        $request->save();
        self::record($request, 'deadline_extended', $reason, ['previous_end_date' => $previous, 'end_date' => $endDate]);
    }

    public function assign(CompanyRequest $request, User $learner): Enrollment
    {
        User::query()->whereKey($learner->id)->lockForUpdate()->firstOrFail();
        $enrollments = Enrollment::query()->with(['course', 'trainingRequests'])
            ->where('user_id', $learner->id)
            ->where('course_id', $request->course_id)
            ->whereNull('closed_at')
            ->where('is_approved', true)
            ->latest('id')->lockForUpdate()->get();

        $unfinished = $enrollments->first(fn (Enrollment $enrollment) => !$enrollment->certificationCompletedAt());

        if ($request->recertification && $unfinished) {
            $windows = $unfinished->activeTrainingRequests()->map(fn ($grant) =>
                $grant->reference . ' (' . $grant->start_date?->toDateString() . ' – ' . $grant->end_date?->toDateString() . ')'
            )->implode(', ');
            if (!$windows && $unfinished->individualRequestCourse) {
                $item = $unfinished->individualRequestCourse;
                $windows = $item->start_date?->toDateString() . ' – ' . $item->end_date?->toDateString();
            }

            throw ValidationException::withMessages(['learners' => __(':learner has an unfinished enrollment (:dates).', [
                'learner' => $learner->name,
                'dates' => $windows ?: __('no training dates'),
            ])]);
        }

        $enrollment = $request->recertification ? null : ($unfinished ?? $enrollments->first());
        $enrollment ??= Enrollment::create([
            'user_id' => $learner->id,
            'course_id' => $request->course_id,
            'delivery_course_id' => app(CourseVersion::class)->capture($request->course)->id,
            'company_request_id' => $request->id,
            'company_id' => $request->company_id,
            'access_type' => 'company',
            'status' => 'not_started',
            'is_approved' => true,
            'attempts_rest' => 3,
            'duree_validite_formation' => $request->duree_validite_formation,
            'certificate_visible_to_learner' => true,
        ]);

        $request->users()->syncWithoutDetaching([$learner->id => [
            'status' => 'approved',
            'enrollment_id' => $enrollment->id,
            'access_approved_at' => now(),
        ]]);

        if ($completed = $enrollment->certificationCompletedAt()) {
            $enrollment->unsetRelation('trainingRequests');
            app(TrainingCertificates::class)->issue($enrollment, $completed);
        }

        return $enrollment;
    }

    public function synchronizeAttempts(CompanyRequest $request, bool $beforeChange): void
    {
        $ids = $request->users()->pluck('company_request_user.enrollment_id')->filter();
        $exams = Exam::query()->with('enrollment')->inProgress()->whereIn('enrollment_id', $ids)
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($exams as $exam) {
            if (!self::expireAttempt($exam) && !$beforeChange) {
                $exam->update(['training_cutoff_at' => $exam->enrollment->companyTrainingAccess()['cutoff']?->utc()]);
            }
        }
    }

    public static function expireAttempt(Exam $exam, ?Carbon $at = null): bool
    {
        $at ??= now();
        $enrollment = $exam->enrollment;
        $cutoff = $exam->training_cutoff_at;
        $blocked = !$enrollment->hasTrainingAccess($at);

        if (!$blocked && !$cutoff?->lte($at)) {
            return false;
        }

        DB::transaction(function () use ($exam, $enrollment) {
            $changed = Exam::query()->whereKey($exam->id)->where('status', Exam::STATUS_IN_PROGRESS)
                ->update(['status' => Exam::STATUS_EXPIRED]);

            if ($changed) {
                $enrollment->increment('attempts_rest');
                $exam->refresh();
            }
        });

        return true;
    }
}
