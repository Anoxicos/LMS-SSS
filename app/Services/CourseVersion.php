<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Slide;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CourseVersion
{
    public static function usesCourseAsset(string $column, string $path): bool
    {
        return Course::withoutGlobalScope('catalog_course')->whereNotNull('source_course_id')->where($column, $path)->exists();
    }

    public static function usesSlideAsset(string $column, string $path): bool
    {
        return Slide::query()->join('chapters', 'slides.chapter_id', '=', 'chapters.id')
            ->join('courses', 'chapters.course_id', '=', 'courses.id')
            ->whereNotNull('courses.source_course_id')->where('slides.' . $column, $path)->exists();
    }

    public function capture(Course $source): Course
    {
        $source->load(['chapters.slides.questions', 'banks.questions', 'plan.details']);
        $relations = array_intersect_key($source->getRelations(), array_flip(['chapters', 'banks', 'plan']));
        $version = hash('sha256', serialize([
            $this->attributes($source),
            $this->records($relations),
        ]));

        $existing = Course::withoutGlobalScope('catalog_course')
            ->where('source_course_id', $source->id)->where('version', $version)->first();
        if ($existing) {
            return $existing;
        }

        $course = $this->copy($source, [
            'source_course_id' => $source->id,
            'version' => $version,
            'ref' => 'version-' . $source->id . '-' . $version,
            'is_published' => false,
        ]);
        $mapping = ['chapters' => [], 'slides' => [], 'questions' => []];

        foreach ($source->chapters as $chapter) {
            $chapterCopy = $this->copy($chapter, ['course_id' => $course->id]);
            $mapping['chapters'][$chapter->id] = $chapterCopy->id;
            foreach ($chapter->slides as $slide) {
                $slideCopy = $this->copy($slide, ['chapter_id' => $chapterCopy->id]);
                $mapping['slides'][$slide->id] = $slideCopy->id;
                foreach ($slide->questions as $question) {
                    $this->copy($question, ['slide_id' => $slideCopy->id]);
                }
            }
        }

        $detailMapping = [];
        if ($source->plan) {
            $plan = $this->copy($source->plan, ['course_id' => $course->id]);
            $details = $source->plan->details->groupBy('parent_id');
            $this->copyDetails($details, $plan->id, $detailMapping);
        }

        foreach ($source->banks as $bank) {
            $bankCopy = $this->copy($bank, ['course_id' => $course->id, 'ref' => 'version-' . $course->id . '-' . $bank->id]);
            foreach ($bank->questions as $question) {
                $overrides = ['bank_id' => $bankCopy->id];
                $detailId = $question->getAttributes()['plan_detail_id'] ?? null;
                if ($detailId !== null) {
                    $overrides['plan_detail_id'] = $detailMapping[$detailId] ?? null;
                }
                $mapping['questions'][$question->id] = $this->copy($question, $overrides)->id;
            }
        }

        $course->forceFill(['version_mapping' => $mapping])->save();

        return $course;
    }

    public function migrateEnrollments(Course $version, bool $reverse = false): void
    {
        $enrollments = DB::table('enrollments')->where('course_id', $version->source_course_id);
        $enrollments = $reverse ? $enrollments->where('delivery_course_id', $version->id) : $enrollments->whereNull('delivery_course_id');

        $enrollments->select('id')->chunkById(250, function ($batch) use ($version, $reverse) {
            $ids = $batch->pluck('id');
            $exams = DB::table('exams')->whereIn('enrollment_id', $ids)->select('id');
            $fields = [
                ['enrollments', 'id', $ids, 'current_chapter_id', 'chapters'],
                ['chapter_progress', 'enrollment_id', $ids, 'chapter_id', 'chapters'],
                ['chapter_progress', 'enrollment_id', $ids, 'last_slide_id', 'slides'],
                ['slide_progress', 'enrollment_id', $ids, 'slide_id', 'slides'],
                ['question_exam', 'exam_id', $exams, 'question_id', 'questions'],
            ];

            foreach ($fields as [$table, $key, $records, $column, $kind]) {
                foreach ($version->version_mapping[$kind] as $original => $copy) {
                    [$from, $to] = $reverse ? [$copy, $original] : [$original, $copy];
                    if ($reverse && !DB::table($kind)->where('id', $to)->exists()) {
                        continue;
                    }
                    DB::table($table)->whereIn($key, $records)->where($column, $from)->update([$column => $to]);
                }
            }

            DB::table('enrollments')->whereIn('id', $ids)->update(['delivery_course_id' => $reverse ? null : $version->id]);
            if (!$reverse) {
                DB::table('certificates')->whereIn('enrollment_id', $ids)->whereNull('course_version')
                    ->update(['course_version' => $version->version]);
            }
        });
    }

    private function copyDetails($details, int $planId, array &$mapping, ?int $parentId = null, ?int $parentCopy = null): void
    {
        foreach ($details->get($parentId ?? '', []) as $detail) {
            $copy = $this->copy($detail, ['plan_id' => $planId, 'parent_id' => $parentCopy]);
            $mapping[$detail->id] = $copy->id;
            $this->copyDetails($details, $planId, $mapping, $detail->id, $copy->id);
        }
    }

    private function copy(Model $model, array $overrides): Model
    {
        $copy = $model->replicate()->withoutRelations();
        $copy->forceFill($overrides)->save();

        return $copy;
    }

    private function attributes(Model $model): array
    {
        $attributes = array_diff_key($model->getAttributes(), array_flip(['created_at', 'updated_at', 'is_published']));
        if (!isset($attributes['plan_detail_id'])) {
            unset($attributes['plan_detail_id']);
        }
        if (empty($attributes['uses_assigned_questions'])) {
            unset($attributes['uses_assigned_questions']);
        }

        return $attributes;
    }

    private function records(iterable $relations): array
    {
        $records = [];
        foreach ($relations as $relation => $models) {
            foreach ($models instanceof Model ? [$models] : ($models ?? []) as $model) {
                $records[$relation][$model->id] = [$this->attributes($model), $this->records($model->getRelations())];
            }
            if (isset($records[$relation])) {
                ksort($records[$relation]);
            }
        }

        return $records;
    }
}
