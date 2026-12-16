<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Plan;
use App\Models\PlanDetail;
use App\Models\Question;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanQuestions
{
    public static function forCourse(Course $course): Builder
    {
        return Question::query()->whereHas('bank', fn ($bank) => $bank->where('course_id', $course->id));
    }

    public static function options(Course $course): Collection
    {
        return self::forCourse($course)->with('bank:id,title')->orderBy('bank_id')->orderBy('id')
            ->get(['id', 'bank_id', 'plan_detail_id', 'name_chapter', 'question'])
            ->map(fn (Question $question) => [
                'id' => $question->id,
                'bank_title' => $question->bank?->title,
                'plan_detail_id' => $question->plan_detail_id === null ? null : (int) $question->plan_detail_id,
                'name_chapter' => $question->name_chapter,
                'question' => $question->question,
            ]);
    }

    public static function forSection(Course $course, PlanDetail $detail): Builder
    {
        $questions = self::forCourse($course);

        return $detail->uses_assigned_questions
            ? $questions->where('plan_detail_id', $detail->id)
            : $questions->whereNull('plan_detail_id')->where('name_chapter', $detail->name);
    }

    public static function saveSection(Course $course, Plan $plan, array $data, ?int $detailId = null): void
    {
        DB::transaction(function () use ($course, $plan, $data, $detailId) {
            $plan->newQuery()->lockForUpdate()->findOrFail($plan->id);
            $detail = $detailId === null ? new PlanDetail : $plan->details()->findOrFail($detailId);

            if ($detailId === null && !empty($data['parent_id'])) {
                $detail->parent_id = $plan->details()->findOrFail($data['parent_id'])->id;
            }

            $detail->fill(['name' => $data['name'], 'own_questions' => $data['own_questions'] ?? 0]);
            $plan->details()->save($detail);

            if (array_key_exists('question_ids', $data)) {
                self::assign($course, $detail, $data['question_ids']);
            }

            self::updateTotals($plan);
        });
    }

    public static function deleteSection(Plan $plan, int $detailId): void
    {
        DB::transaction(function () use ($plan, $detailId) {
            $plan->newQuery()->lockForUpdate()->findOrFail($plan->id);
            self::deleteTree($plan->details()->findOrFail($detailId));
            self::updateTotals($plan);
        });
    }

    private static function deleteTree(PlanDetail $detail): void
    {
        foreach ($detail->children()->get() as $child) {
            self::deleteTree($child);
        }

        $detail->delete();
    }

    private static function updateTotals(Plan $plan): void
    {
        $details = $plan->details()->get()->groupBy('parent_id');

        $calculate = function ($parentId = null) use (&$calculate, $details): int {
            $sum = 0;
            foreach ($details->get($parentId ?? '', []) as $detail) {
                $total = $detail->own_questions + $calculate($detail->id);
                $detail->update(['total_questions' => $total]);
                $sum += $total;
            }

            return $sum;
        };

        $calculate();
    }

    private static function assign(Course $course, PlanDetail $detail, array $ids): void
    {
        $bankIds = $course->banks()->orderBy('id')->lockForUpdate()->pluck('id');
        $selected = Question::query()->whereIn('bank_id', $bankIds)->whereIn('id', $ids)->lockForUpdate()
            ->get(['id', 'plan_detail_id']);

        if ($selected->count() !== count($ids) || $selected->contains(
            fn (Question $question) => $question->plan_detail_id !== null && (int) $question->plan_detail_id !== $detail->id
        )) {
            throw ValidationException::withMessages([
                'question_ids' => __('Some questions are no longer available for this section.'),
            ]);
        }

        Question::query()->where('plan_detail_id', $detail->id)->whereNotIn('id', $ids)
            ->update(['plan_detail_id' => null]);
        Question::query()->whereIn('id', $ids)->update(['plan_detail_id' => $detail->id]);
        $detail->forceFill(['uses_assigned_questions' => true])->save();
    }
}
