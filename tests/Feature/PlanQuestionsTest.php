<?php

use App\Models\Category;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CourseVersion;
use App\Services\PlanQuestions;
use Inertia\Testing\AssertableInertia as Assert;
use Vinkla\Hashids\Facades\Hashids;

test('course editors assign bank questions to sections and preserve legacy pools', function (bool $scorm) {
    $this->seed();
    $admin = User::factory()->create()->assignRole('Super-admin');
    $this->actingAs($admin);
    $category = Category::create(['name' => 'Course plans', 'is_active' => true]);
    $course = Course::create([
        'category_id' => $category->id,
        'title' => 'Safety reporting',
        'content_type' => $scorm ? 'scorm' : 'normal',
    ]);
    $otherCourse = Course::create(['category_id' => $category->id, 'title' => 'Another course']);
    $bank = $course->banks()->create(['ref' => 'REPORTS', 'title' => 'Safety reports']);
    $otherBank = $otherCourse->banks()->create(['ref' => 'OTHER', 'title' => 'Other bank']);
    $answers = ['response1' => 'A', 'response2' => 'B', 'response3' => 'C', 'correct_answer' => 'A'];
    $question = $bank->questions()->create($answers + ['question' => 'What should a report include?']);
    $legacy = $bank->questions()->create($answers + ['question' => 'When do you report?', 'name_chapter' => 'Legacy']);
    $foreign = $otherBank->questions()->create($answers + ['question' => 'From a different course']);

    $prefix = $scorm ? 'courses.scorm' : 'courses';
    $routeKey = $scorm ? $course->hashid : $course->id;
    $step = $scorm ? 2 : 4;
    $store = route("$prefix.plan.details.store", $routeKey);
    $edit = route("$prefix.edit", [$course->hashid, 'step' => $step]);

    $this->get($edit)->assertInertia(fn (Assert $page) => $page
        ->has('bankQuestions', 2)
        ->where('bankQuestions.0.id', $question->id)
        ->missing('bankQuestions.0.correct_answer'));

    $this->post($store, ['name' => 'Scenarios', 'own_questions' => 0])->assertRedirect($edit);
    $parent = $course->plan()->firstOrFail()->details()->sole();
    $this->post($store, [
        'name' => 'Reporting', 'parent_id' => $parent->id, 'own_questions' => 1, 'question_ids' => [$question->id],
    ])->assertRedirect($edit)->assertSessionHasNoErrors();
    $section = $parent->children()->sole();
    expect($question->fresh()->plan_detail_id)->toBe($section->id)
        ->and($parent->fresh()->total_questions)->toBe(1)
        ->and(PlanQuestions::forSection($course, $section)->sole()->id)->toBe($question->id);

    foreach ([$foreign->id, $question->id] as $blockedId) {
        $this->post($store, ['name' => 'Rejected', 'question_ids' => [$blockedId]])
            ->assertSessionHasErrors('question_ids');
    }
    $this->assertDatabaseMissing('plan_details', ['name' => 'Rejected']);

    $this->post($store, ['name' => 'Legacy', 'own_questions' => 1])->assertRedirect($edit);
    $legacySection = $parent->plan->details()->where('name', 'Legacy')->sole();
    expect(PlanQuestions::forSection($course, $legacySection)->sole()->id)->toBe($legacy->id);

    $update = route("$prefix.plan.details.update", [$routeKey, $section->id]);
    $this->post($update, ['name' => 'New name', 'own_questions' => 1])->assertRedirect($edit);
    expect(PlanQuestions::forSection($course, $section->fresh())->sole()->id)->toBe($question->id);

    $version = app(CourseVersion::class)->capture($course);
    $versionSection = $version->plan->details()->where('name', 'New name')->sole();
    expect(PlanQuestions::forSection($version, $versionSection)->sole()->id)
        ->toBe($version->version_mapping['questions'][$question->id]);

    if ($scorm) {
        $learner = User::factory()->create()->assignRole('Learner');
        $enrollment = Enrollment::create([
            'user_id' => $learner->id, 'course_id' => $course->id, 'delivery_course_id' => $version->id,
            'is_approved' => true, 'attempts_rest' => 1, 'status' => 'completed',
        ]);
        $enrollment->scormTracking()->create(['scorm_version' => '1.2', 'is_completed' => true]);
        $response = $this->actingAs($learner)->get(route('learner-space.exam.start', $enrollment->hashid));
        $exam = $enrollment->exams()->sole();
        $examUrl = route('learner-space.exam.show', Hashids::encode($exam->id));
        $response->assertRedirect($examUrl);
        expect($exam->questions()->pluck('questions.id')->sort()->values()->all())->toBe([
            $version->version_mapping['questions'][$question->id],
            $version->version_mapping['questions'][$legacy->id],
        ]);
        $this->get($examUrl)->assertInertia(fn (Assert $page) => $page
            ->has('exam.questions', 2)
            ->missing('exam.questions.0.correct_answer'));
        $this->actingAs($admin);
    }

    $this->post($update, ['name' => 'New name', 'own_questions' => 0, 'question_ids' => []])->assertRedirect($edit);
    expect($question->fresh()->plan_detail_id)->toBeNull()
        ->and(PlanQuestions::forSection($course, $section->fresh())->count())->toBe(0);

    $this->post($update, ['name' => 'New name', 'own_questions' => 1, 'question_ids' => [$question->id]])->assertRedirect($edit);
    $this->delete(route("$prefix.plan.details.delete", [$routeKey, $parent->id]))->assertRedirect($edit);
    $this->assertModelMissing($section);
    expect($question->fresh()->plan_detail_id)->toBeNull();
})->with([false, true]);
