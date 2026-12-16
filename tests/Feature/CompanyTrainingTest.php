<?php

use App\Models\Accreditation;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Vinkla\Hashids\Facades\Hashids;

beforeEach(function () {
    $this->seed();
    Mail::fake();
    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
    $this->superAdmin = User::factory()->create()->assignRole('Super-admin');
    $this->company = Company::create(['name' => 'SafeSky test', 'email' => 'training@example.test', 'timezone' => 'America/New_York']);
    $this->learner = User::factory()->create(['company_id' => $this->company->id])->assignRole('Learner');
    $category = Category::create(['name' => 'Training', 'is_active' => true]);
    $this->course = Course::create(['category_id' => $category->id, 'title' => 'Training', 'is_published' => true]);
    $this->newRequest = function (array $attributes = []) {
        $request = CompanyRequest::create($attributes + [
            'company_id' => $this->company->id,
            'course_id' => $this->course->id,
            'requested_by_id' => $this->superAdmin->id,
            'reference' => 'TEST-' . str()->random(8),
            'status' => 'pending',
            'start_date' => '2026-12-08',
            'end_date' => '2026-12-09',
        ]);
        $request->users()->attach($this->learner);
        $request->accreditations()->attach(Accreditation::query()->firstOrFail());

        return Hashids::encode($request->id);
    };
    $this->actingAs($this->superAdmin);
});

test('overlapping requests share enrollment and removal leaves the other grant open', function () {
    $first = ($this->newRequest)();
    $second = ($this->newRequest)(['start_date' => '2026-12-09', 'end_date' => '2026-12-10']);
    foreach ([$first, $second, $first] as $hash) {
        $this->post(route('company-requests.approve', $hash))->assertSessionHasNoErrors();
    }

    $enrollment = Enrollment::sole();
    expect($enrollment->trainingRequests)->toHaveCount(2)
        ->and($enrollment->course->version)->not->toBeNull()
        ->and($enrollment->companyTrainingAccess()['cutoff']->utc()->toDateTimeString())->toBe('2026-12-11 05:00:00');

    $this->post(route('company-requests.learners.remove', [$first, $this->learner->id]), ['reason' => 'Reassigned'])
        ->assertSessionHasNoErrors();
    expect($enrollment->fresh()->companyTrainingAccess()['open'])->toBeFalse();
    $this->travelTo(now()->addDay());
    expect($enrollment->fresh()->companyTrainingAccess()['open'])->toBeTrue();
    $this->actingAs($this->learner)->get(route('learner-space.my-courses'))->assertOk();
});

test('a deadline extension reopens training with a refunded expired attempt', function () {
    $replacement = User::factory()->create([
        'company_id' => $this->company->id, 'first_name' => 'Meryem', 'middle_name' => 'Aya', 'last_name' => 'Naciri',
    ])->assignRole('Learner');
    $hash = ($this->newRequest)(['end_date' => '2026-12-08']);
    $this->post(route('company-requests.approve', $hash))->assertSessionHasNoErrors();
    $enrollment = Enrollment::sole();
    $enrollment->update(['attempts_rest' => 2]);
    $exam = $enrollment->exams()->create([
        'title' => 'Final exam', 'status' => Exam::STATUS_IN_PROGRESS, 'started_at' => now(),
        'training_cutoff_at' => $enrollment->companyTrainingAccess()['cutoff']->utc(),
    ]);

    $this->travelTo(now()->addDay()->setTime(5, 0));
    $this->post(route('company-requests.extend', $hash), ['end_date' => '2026-12-10', 'reason' => 'Added training day'])
        ->assertSessionHasNoErrors();

    expect($exam->fresh()->status)->toBe(Exam::STATUS_EXPIRED)
        ->and($exam->fresh()->score)->toBeNull()
        ->and($enrollment->fresh()->attempts_rest)->toBe(3)
        ->and($enrollment->fresh()->companyTrainingAccess()['open'])->toBeTrue();
    $this->assertDatabaseHas('training_events', ['action' => 'deadline_extended', 'reason' => 'Added training day']);
    $inertiaVersion = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(\Illuminate\Http\Request::create('/'));
    $this->get(route('company-requests.show', $hash), array_filter(['X-Inertia' => 'true', 'X-Inertia-Version' => $inertiaVersion]))
        ->assertOk()
        ->assertJsonPath('props.companyRequest.replacement_learners', [['id' => $replacement->id, 'name' => 'Meryem Aya Naciri']])
        ->assertJsonPath('props.companyRequest.training_events.0.details.previous_end_date', '2026-12-08')
        ->assertJsonPath('props.companyRequest.training_events.0.details.end_date', '2026-12-10');
});

test('SCORM completion requires the configured pass and withdrawal preserves the issued version', function () {
    $this->course->update(['content_type' => 'scorm', 'assessment_type' => 'scorm']);
    $hash = ($this->newRequest)();
    $this->post(route('company-requests.approve', $hash))->assertSessionHasNoErrors();
    $enrollment = Enrollment::sole();
    $commit = route('learner-space.scorm.commit', $enrollment->hashid);
    $this->actingAs($this->learner)->postJson($commit, [
        'version' => '2004', 'values' => ['cmi.completion_status' => 'completed', 'cmi.success_status' => 'failed'],
    ])->assertOk();
    expect($enrollment->fresh()->certificationCompletedAt())->toBeNull();

    $this->postJson($commit, ['version' => '2004', 'values' => ['cmi.success_status' => 'passed']])->assertOk();
    $certificate = $enrollment->certificates()->sole();
    expect($certificate->course_version)->toBe($enrollment->course->version);

    $this->actingAs($this->superAdmin)->post(route('courses.withdraw', $this->course->hashid), ['reason' => 'Obsolete training'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->learner)->postJson($commit, ['values' => ['cmi.completion_status' => 'completed']])->assertForbidden();
    expect($certificate->fresh()->status)->toBe('issued');

    $this->actingAs($this->superAdmin)
        ->post(route('company-requests.certificates.revoke', [$hash, $certificate->hashid]), ['reason' => 'Issuance error'])
        ->assertSessionHasNoErrors();
    expect($certificate->fresh()->status)->toBe('revoked');
    $this->actingAs($this->learner)->get(route('learner-space.certificate.download', [
        'enrollmentHashid' => $enrollment->hashid, 'certificate' => $certificate->hashid,
    ]))->assertForbidden();
});

test('recertification requires an unfinished enrollment to be closed and captures the current course', function () {
    $this->post(route('company-requests.approve', ($this->newRequest)()))->assertSessionHasNoErrors();
    $first = Enrollment::sole();
    $this->course->update(['title' => 'Revised course']);
    $hash = ($this->newRequest)(['recertification' => true]);

    $this->post(route('company-requests.approve', $hash))->assertSessionHasErrors('learners');
    $this->post(route('company-requests.enrollments.close', [$hash, $first->hashid]), ['reason' => 'Restart approved'])
        ->assertSessionHasNoErrors();
    $this->post(route('company-requests.approve', $hash))->assertSessionHasNoErrors();

    expect($first->fresh()->closed_at)->not->toBeNull()
        ->and($first->course->title)->toBe('Training')
        ->and(Enrollment::latest('id')->first()->course->title)->toBe('Revised course');
});

test('an unlisted course keeps approved media access until the local deadline', function () {
    Storage::fake('local')->put('courses/scorm/packages/test/lesson/start.html', '<h1>Training</h1>');
    $this->course->update([
        'content_type' => 'scorm', 'scorm_extract_path' => 'courses/scorm/packages/test', 'scorm_entry_file' => 'lesson/start.html',
    ]);
    $this->post(route('company-requests.approve', ($this->newRequest)()))->assertSessionHasNoErrors();
    $enrollment = Enrollment::sole();
    $asset = route('learner-space.assets.scorm', [$enrollment->hashid, 'lesson/start.html']);
    $this->course->update(['is_published' => false]);
    $this->post(route('company-requests.approve', ($this->newRequest)()))->assertSessionHasErrors('course_id');

    $this->actingAs($this->learner)->get($asset)->assertOk();
    $this->travelTo(now()->addDays(2)->setTime(5, 0));
    $this->get($asset)->assertForbidden();
});

test('completion is reported separately for each shared request', function () {
    $this->course->update(['assessment_type' => 'none']);
    $early = ($this->newRequest)(['end_date' => '2026-12-08']);
    $overlap = ($this->newRequest)();
    $future = ($this->newRequest)(['start_date' => '2026-12-10', 'end_date' => '2026-12-11']);
    foreach ([$early, $overlap, $future] as $hash) {
        $this->post(route('company-requests.approve', $hash))->assertSessionHasNoErrors();
    }
    $enrollment = Enrollment::sole();
    $enrollment->update(['status' => 'completed', 'completed_at' => now()->addDay()]);

    foreach ([$early => 'Completed late', $overlap => 'Completed on time', $future => 'Previously completed'] as $hash => $status) {
        expect(CompanyRequest::findOrFail(Hashids::decode($hash)[0])->completionStatus($enrollment))->toBe($status);
    }
});

test('a submitted attempt at the local cutoff expires without grading', function () {
    $hash = ($this->newRequest)(['end_date' => '2026-12-08']);
    $this->post(route('company-requests.approve', $hash))->assertSessionHasNoErrors();
    $enrollment = Enrollment::sole();
    $enrollment->update(['attempts_rest' => 2]);
    $exam = $enrollment->exams()->create([
        'title' => 'Final exam', 'status' => Exam::STATUS_IN_PROGRESS, 'started_at' => now(),
        'training_cutoff_at' => $enrollment->companyTrainingAccess()['cutoff']->utc(),
    ]);

    $this->travelTo($exam->training_cutoff_at);
    $this->actingAs($this->learner)->post(route('learner-space.exam.submit', Hashids::encode($exam->id)))
        ->assertRedirect(route('learner-space.exam.show', Hashids::encode($exam->id)));

    expect($exam->fresh()->status)->toBe(Exam::STATUS_EXPIRED)
        ->and($exam->fresh()->score)->toBeNull()
        ->and($exam->fresh()->submitted_at)->toBeNull()
        ->and($enrollment->fresh()->attempts_rest)->toBe(3);
});

test('legacy training assets move to private storage and the operation can be retried', function () {
    $path = 'courses/scorm/packages/test/lesson/start.html';
    $public = Storage::fake('public');
    $private = Storage::fake('local');
    $public->put($path, '<h1>Training</h1>');

    $this->artisan('training:privatize-assets')->assertSuccessful();
    $this->artisan('training:privatize-assets')->assertSuccessful();
    $public->assertMissing($path);
    expect($private->get($path))->toBe('<h1>Training</h1>');
});
