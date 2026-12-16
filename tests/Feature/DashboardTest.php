<?php

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\IndividualRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Vinkla\Hashids\Facades\Hashids;

beforeEach(function () {
    $this->seed();
    $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
    $this->superAdmin = User::factory()->create()->assignRole('Super-admin');
    $this->company = Company::create(['name' => 'SafeSky test', 'email' => 'a@example.test', 'status' => 'active']);
    $this->admin = User::factory()->create(['company_id' => $this->company->id])->assignRole('Admin');
    $this->category = Category::create(['name' => 'Training', 'is_active' => true]);
    $this->newCourse = fn (string $title = 'Training') => Course::create([
        'category_id' => $this->category->id, 'title' => $title, 'is_published' => true,
    ]);
    $this->course = ($this->newCourse)();
    $this->newLearner = fn (?Company $company = null, array $attributes = []) => User::factory()
        ->create(['company_id' => ($company ?? $this->company)->id] + $attributes)->assignRole('Learner');
    $this->newRequest = fn (array $attributes = []) => CompanyRequest::create($attributes + [
        'company_id' => $this->company->id,
        'course_id' => $this->course->id,
        'requested_by_id' => $this->admin->id,
        'reference' => 'TEST-' . str()->random(10),
        'status' => 'pending',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-20',
    ]);
    $this->newEnrollment = fn (array $attributes = []) => Enrollment::create($attributes + [
        'user_id' => $attributes['user_id'] ?? ($this->newLearner)()->id,
        'course_id' => $this->course->id,
        'company_id' => $this->company->id,
        'access_type' => 'company',
        'status' => 'in_progress',
        'is_approved' => true,
    ]);
    // Approves a request window for an enrollment, as CompanyTraining::assign() does.
    $this->grant = function (Enrollment $enrollment, string $start, string $end, array $attributes = []) {
        $request = ($this->newRequest)($attributes + [
            'status' => 'approved', 'start_date' => $start, 'end_date' => $end, 'validated_at' => '2026-10-01 00:00:00',
        ]);
        $request->users()->attach($enrollment->user_id, [
            'status' => 'approved', 'enrollment_id' => $enrollment->id, 'access_approved_at' => '2026-10-01 00:00:00',
        ]);

        return $request;
    };
    $this->dueOn = function (string $end, array $attributes = []) {
        $enrollment = ($this->newEnrollment)($attributes);
        ($this->grant)($enrollment, '2026-10-01', $end);

        return $enrollment;
    };
    $this->props = function (User $user) {
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(\Illuminate\Http\Request::create('/'));

        return $this->actingAs($user)
            ->get(route('dashboard'), array_filter(['X-Inertia' => 'true', 'X-Inertia-Version' => $version]))
            ->assertOk()->json('props');
    };
});

test('the super admin receives platform statistics, activity and company rows', function () {
    $learner = ($this->newLearner)();
    ($this->newLearner)(null, ['status' => 'inactive']);
    $done = ($this->newEnrollment)(['user_id' => $learner->id, 'status' => 'completed', 'completed_at' => now(), 'progress_percent' => 100]);
    Enrollment::whereKey($done->id)->update(['created_at' => '2026-11-02 10:00:00']);
    ($this->newEnrollment)(['user_id' => $learner->id, 'course_id' => ($this->newCourse)('Second')->id, 'progress_percent' => 50]);
    // Delivery versions are not catalog courses.
    $version = ($this->newCourse)('Version');
    $version->forceFill(['source_course_id' => $this->course->id, 'version' => 'v1'])->save();
    foreach ([['status' => 'passed', 'passed' => true], ['status' => 'failed'], ['status' => 'in_progress']] as $exam) {
        $done->exams()->create($exam + ['title' => 'Exam']);
    }
    $done->exams()->create(['title' => 'Deleted', 'status' => 'passed', 'passed' => true])->delete();
    $done->certificates()->create(['name' => 'Certificate', 'issued_at' => now()]);
    Company::create(['name' => 'Idle', 'email' => 'idle@example.test', 'status' => 'inactive']);
    ($this->newRequest)();
    ($this->newRequest)(['status' => 'rejected']);

    $props = ($this->props)($this->superAdmin);

    expect($props['stats']['companies'])->toBe(['total' => Company::count(), 'active' => Company::where('status', 'active')->count(), 'inactive' => 1])
        ->and($props['stats']['users'])->toMatchArray([
            'total' => User::count(), 'admins' => User::role('Admin')->count(), 'learners' => 2, 'inactive' => 1,
        ])
        ->and($props['stats']['requests'])->toBe(['total' => 2, 'pending' => 1, 'approved' => 0, 'rejected' => 1])
        ->and($props['stats']['individual_requests'])->toBe(['pending' => 0])
        ->and($props['stats']['enrollments'])->toEqual([
            'total' => 2, 'not_started' => 0, 'in_progress' => 1, 'completed' => 1, 'expired' => 0, 'average_progress' => 75,
        ])
        ->and($props['stats']['courses'])->toBe(['total' => 2, 'published' => 2, 'draft' => 0, 'normal' => 2, 'scorm' => 0])
        ->and($props['stats']['exams'])->toBe(['total' => 3, 'passed' => 1, 'failed' => 1, 'in_progress' => 1])
        ->and($props['stats']['certificates'])->toBe(1)
        ->and(array_column($props['monthlyActivity'], 'key'))->toBe(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'])
        ->and($props['monthlyActivity'][4])->toBe(['key' => '2026-11', 'enrollments' => 1, 'completions' => 0])
        ->and($props['monthlyActivity'][5])->toBe(['key' => '2026-12', 'enrollments' => 1, 'completions' => 1]);

    $row = collect($props['companies'])->firstWhere('id', $this->company->id);
    expect($row)->toMatchArray([
        'hashid' => $this->company->hashid, 'name' => 'SafeSky test', 'status' => 'active', 'logo_url' => null,
        'admins_count' => 1, 'learners_count' => 2, 'pending_requests' => 1, 'requests_count' => 2,
        'enrollments_count' => 2, 'completed_enrollments' => 1,
        'action_url' => route('companies.show', $this->company->hashid),
    ])->and($row['average_progress'])->toEqual(75)->and($row['completion_rate'])->toEqual(50)
        ->and($props['recentEnrollments'])->toHaveCount(2)
        ->and($props['recentEnrollments'][0])->toHaveKeys(['id', 'status', 'progress_percent', 'created_at'])
        ->and($props['recentEnrollments'][0]['learner'])->toBe(['id' => $learner->id, 'name' => $learner->name, 'photo_url' => null])
        ->and($props['recentEnrollments'][0]['course']['title'])->toBe('Second')
        ->and($props['recentEnrollments'][0]['company'])->toBe(['id' => $this->company->id, 'name' => 'SafeSky test']);

    expect($props['links'])->toBe([
        'companies' => route('companies.index'),
        'users' => route('users.index'),
        'learners' => route('learners.index'),
        'requests' => route('company-requests.index'),
        'individual_requests' => route('individual-requests.index'),
        'courses' => route('courses.index'),
    ]);
});

test('request queues are limited and start with the oldest request', function () {
    $oldest = null;
    foreach (range(1, 9) as $age) {
        $request = ($this->newRequest)();
        $request->forceFill(['created_at' => now()->subDays($age)])->save();
        $oldest = $request;
    }
    [$kept, $removed, $archived] = [($this->newLearner)(), ($this->newLearner)(), ($this->newLearner)()];
    $oldest->users()->attach($kept, ['status' => 'pending']);
    $oldest->users()->attach($removed, ['status' => 'removed']);
    $oldest->users()->attach($archived, ['status' => 'pending']);
    $archived->delete();
    ($this->newRequest)()->forceFill(['created_at' => now()->subYear(), 'deleted_at' => now()])->save();

    foreach (range(1, 6) as $age) {
        $individual = IndividualRequest::create([
            'reference' => "IND-$age", 'user_id' => $kept->id, 'status' => 'pending', 'submitted_at' => now()->subDays($age),
        ]);
        $individual->items()->create(['course_id' => $this->course->id]);
    }
    IndividualRequest::create(['reference' => 'IND-done', 'user_id' => $kept->id, 'status' => 'approved', 'submitted_at' => now()->subYear()]);

    $props = ($this->props)($this->superAdmin);

    expect(array_column($props['pendingRequests'], 'waiting_days'))->toBe([9, 8, 7, 6, 5, 4, 3, 2])
        ->and($props['stats']['requests']['pending'])->toBe(9)
        ->and($props['pendingRequests'][0])->toMatchArray([
            'id' => $oldest->id,
            'hashid' => Hashids::encode($oldest->id),
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-20',
            'learners_count' => 1,
            'url' => route('company-requests.show', Hashids::encode($oldest->id)),
            'company' => ['id' => $this->company->id, 'name' => 'SafeSky test', 'logo_url' => null],
            'course' => ['id' => $this->course->id, 'title' => 'Training', 'content_type' => 'normal'],
            'requested_by' => ['id' => $this->admin->id, 'name' => $this->admin->name],
        ])
        ->and(array_column($props['pendingIndividualRequests'], 'waiting_days'))->toBe([6, 5, 4, 3, 2])
        ->and($props['stats']['individual_requests']['pending'])->toBe(6)
        ->and($props['pendingIndividualRequests'][0])->toMatchArray([
            'reference' => 'IND-6',
            'courses_count' => 1,
            'learner' => ['id' => $kept->id, 'name' => $kept->name],
        ])
        ->and($props['pendingIndividualRequests'][0]['url'])->toContain('/individual-requests/show/');
});

test('deadlines list overdue and upcoming training by the last day with access', function () {
    $soon = ($this->dueOn)('2026-12-10', ['progress_percent' => 40]);
    $today = ($this->dueOn)('2026-12-08');
    $overdue = ($this->dueOn)('2026-12-05');
    $edge = ($this->dueOn)('2027-01-07');
    ($this->dueOn)('2027-01-08');

    foreach ([$this->superAdmin, $this->admin] as $viewer) {
        $props = ($this->props)($viewer);
        expect(array_column($props['deadlines'], 'id'))->toBe([$overdue->id, $today->id, $soon->id, $edge->id])
            ->and(array_column($props['deadlines'], 'days_left'))->toBe([-3, 0, 2, 30])
            ->and(array_column($props['deadlines'], 'due_date'))->toBe(['2026-12-05', '2026-12-08', '2026-12-10', '2027-01-07'])
            ->and($props['deadlineCounts'])->toBe(['overdue' => 1, 'due_soon' => 3])
            ->and($props['deadlines'][2])->toMatchArray([
                'hashid' => $soon->hashid,
                'status' => 'in_progress',
                'url' => route('learners.show', $soon->user->hashid),
                'learner' => ['id' => $soon->user_id, 'name' => $soon->user->name, 'photo_url' => null],
                'course' => ['id' => $this->course->id, 'title' => 'Training'],
                'company' => $viewer->is($this->superAdmin) ? ['id' => $this->company->id, 'name' => 'SafeSky test'] : null,
            ])
            ->and($props['deadlines'][2]['progress_percent'])->toEqual(40);
    }
});

test('deadline lists are capped while the counts stay complete', function () {
    foreach (range(1, 10) as $day) {
        ($this->dueOn)(sprintf('2026-12-%02d', $day));
    }

    expect(($this->props)($this->superAdmin))->deadlines->toHaveCount(5)->deadlineCounts->toBe(['overdue' => 7, 'due_soon' => 3])
        ->and(($this->props)($this->admin))->deadlines->toHaveCount(8)->deadlineCounts->toBe(['overdue' => 7, 'due_soon' => 3]);
});

test('another request extends a deadline and a later separate window replaces an ended one', function () {
    $extended = ($this->dueOn)('2026-12-10');
    ($this->grant)($extended, '2026-12-09', '2026-12-18');
    $beyond = ($this->dueOn)('2026-12-10');
    ($this->grant)($beyond, '2026-12-05', '2027-06-01');
    $reopening = ($this->dueOn)('2026-12-05');
    ($this->grant)($reopening, '2026-12-15', '2026-12-28');
    $gap = ($this->dueOn)('2026-12-12');
    ($this->grant)($gap, '2027-03-01', '2027-04-01');
    $lapsed = ($this->dueOn)('2026-11-01');
    ($this->grant)($lapsed, '2026-11-20', '2026-12-01');

    expect($extended->fresh()->companyTrainingAccess()['cutoff']->toDateString())->toBe('2026-12-19');
    $due = collect(($this->props)($this->admin)['deadlines'])->pluck('due_date', 'id')->all();
    expect($due)->toBe([
        $lapsed->id => '2026-12-01',
        $gap->id => '2026-12-12',
        $extended->id => '2026-12-18',
        $reopening->id => '2026-12-28',
    ]);
});

test('the request timezone decides when a deadline is overdue', function () {
    $this->travelTo(now()->setDate(2026, 12, 9)->setTime(3, 0));
    $newYork = ($this->newEnrollment)();
    ($this->grant)($newYork, '2026-12-01', '2026-12-08', ['timezone' => 'America/New_York']);
    $utc = ($this->dueOn)('2026-12-08');

    $due = collect(($this->props)($this->admin)['deadlines'])->pluck('days_left', 'id')->all();
    expect($newYork->fresh()->companyTrainingAccess()['open'])->toBeTrue()
        ->and($due)->toBe([$utc->id => -1, $newYork->id => 0]);
});

test('finished, closed, withdrawn, removed and archived training has no deadline', function () {
    ($this->dueOn)('2026-12-10', ['status' => 'completed', 'completed_at' => now()]);
    ($this->dueOn)('2026-12-10')->forceFill(['closed_at' => now()])->save();
    ($this->dueOn)('2026-12-10', ['is_approved' => false]);
    ($this->dueOn)('2026-12-10')->exams()->create(['title' => 'Exam', 'status' => Exam::STATUS_PASSED, 'passed' => true]);
    ($this->dueOn)('2026-12-10')->user->delete();
    $removed = ($this->newEnrollment)();
    ($this->grant)($removed, '2026-12-01', '2026-12-10')->users()->updateExistingPivot($removed->user_id, ['status' => 'removed']);
    $withdrawn = ($this->newCourse)('Withdrawn');
    $withdrawn->forceFill(['withdrawn_at' => now()])->save();
    ($this->dueOn)('2026-12-10', ['course_id' => $withdrawn->id]);
    ($this->newEnrollment)(['access_type' => 'individual', 'company_id' => null]);
    $legacyRequest = ($this->newRequest)(['status' => 'approved', 'validated_at' => '2026-12-01 00:00:00', 'end_date' => '2026-12-11']);
    $legacy = ($this->newEnrollment)(['company_request_id' => $legacyRequest->id]);

    foreach ([$this->superAdmin, $this->admin] as $viewer) {
        $props = ($this->props)($viewer);
        expect(array_column($props['deadlines'], 'id'))->toBe([$legacy->id])
            ->and($props['deadlineCounts'])->toBe(['overdue' => 0, 'due_soon' => 1]);
    }
});

test('a company admin only sees data from their own company', function () {
    $other = Company::create(['name' => 'Other', 'email' => 'other@example.test', 'status' => 'active']);
    $foreignLearner = ($this->newLearner)($other);
    $foreign = ['company_id' => $other->id, 'user_id' => $foreignLearner->id];
    $foreignEnrollment = ($this->newEnrollment)($foreign);
    ($this->grant)($foreignEnrollment, '2026-12-01', '2026-12-10', ['company_id' => $other->id]);
    $foreignEnrollment->exams()->create(['title' => 'Exam', 'status' => 'failed']);
    $foreignEnrollment->certificates()->create(['name' => 'Certificate', 'issued_at' => now()]);
    ($this->newEnrollment)($foreign + [
        'course_id' => ($this->newCourse)('Foreign')->id, 'status' => 'completed', 'completed_at' => now(), 'expired_at' => now()->addDays(5),
    ]);
    // This learner left for the other company after training here.
    ($this->dueOn)('2026-12-10', ['user_id' => ($this->newLearner)($other)->id]);

    $mine = ($this->dueOn)('2026-12-12');
    $shared = ($this->newEnrollment)(['company_id' => null, 'access_type' => 'individual']);
    ($this->grant)($shared, '2026-12-01', '2026-12-14');

    $props = ($this->props)($this->admin);

    expect($props['missingCompany'])->toBeFalse()
        ->and($props['company'])->toMatchArray(['id' => $this->company->id, 'name' => 'SafeSky test', 'logo_url' => null])
        ->and(array_column($props['deadlines'], 'id'))->toBe([$mine->id, $shared->id])
        ->and($props['deadlineCounts'])->toBe(['overdue' => 0, 'due_soon' => 2])
        ->and($props['renewals'])->toBe([])
        ->and($props['renewalsCount'])->toBe(0)
        ->and($props['stats']['learners'])->toBe(['total' => 2, 'active' => 2, 'inactive' => 0])
        ->and($props['stats']['requests'])->toBe(['total' => 3, 'pending' => 0, 'approved' => 3, 'rejected' => 0])
        ->and($props['stats']['enrollments'])->toMatchArray(['total' => 2, 'in_progress' => 2, 'assigned_courses' => 1])
        ->and($props['stats']['exams']['total'])->toBe(0)
        ->and($props['stats']['certificates'])->toBe(0)
        ->and($props['recentRequests'])->toHaveCount(3)
        ->and($props['recentRequests'][0])->toMatchArray([
            'status' => 'approved', 'learners_count' => 1, 'start_date' => '2026-12-01', 'end_date' => '2026-12-14',
            'course' => ['id' => $this->course->id, 'title' => 'Training', 'image_url' => null],
        ])
        ->and(array_column($props['recentLearners'], 'id'))->toEqualCanonicalizing([$mine->user_id, $shared->user_id])
        ->and($props['recentLearners'][0])->toHaveKeys(['name', 'email', 'status', 'created_at', 'photo_url', 'enrollments_count', 'completed_courses', 'average_progress', 'url'])
        ->and($props['links'])->toBe([
            'learners' => route('learners.index'),
            'requests' => route('company-requests.index'),
            'create_request' => route('company-requests.create'),
        ]);

    foreach ($props['links'] as $link) {
        $this->get($link)->assertOk();
    }
    $this->get($props['deadlines'][0]['url'])->assertOk();
    $this->get($props['recentRequests'][0]['url'])->assertOk();
});

test('renewals list expiring qualifications that were not renewed', function () {
    $finished = fn (array $attributes) => ($this->newEnrollment)($attributes + ['status' => 'completed', 'completed_at' => '2025-12-20 10:00:00']);
    $soon = $finished(['expired_at' => '2027-01-07 23:59:59']);
    $ended = $finished(['expired_at' => '2026-12-01 23:59:59']);
    // SCORM completions keep expired_at empty; the validity still runs from completion.
    $derived = $finished(['completed_at' => '2026-01-31 10:00:00', 'duree_validite_formation' => 13]);
    $finished(['expired_at' => '2027-03-09 00:00:00']);
    $finished(['duree_validite_formation' => null]);

    foreach ([['status' => 'in_progress'], ['status' => 'completed', 'completed_at' => now()]] as $newer) {
        $renewed = $finished(['expired_at' => '2026-12-20 23:59:59']);
        ($this->newEnrollment)($newer + ['user_id' => $renewed->user_id]);
    }
    $restarted = $finished(['expired_at' => '2026-12-25 23:59:59']);
    ($this->newEnrollment)(['user_id' => $restarted->user_id])->forceFill(['closed_at' => now()])->save();

    $props = ($this->props)($this->admin);

    expect(array_column($props['renewals'], 'id'))->toBe([$ended->id, $restarted->id, $soon->id, $derived->id])
        ->and(array_column($props['renewals'], 'days_left'))->toBe([-7, 17, 30, 82])
        ->and(array_column($props['renewals'], 'expires_on'))->toBe(['2026-12-01', '2026-12-25', '2027-01-07', '2027-02-28'])
        ->and($props['renewalsCount'])->toBe(4)
        ->and($props['renewals'][0])->toMatchArray([
            'learner' => ['id' => $ended->user_id, 'name' => $ended->user->name, 'photo_url' => null],
            'course' => ['id' => $this->course->id, 'title' => 'Training'],
            'url' => route('learners.show', $ended->user->hashid),
        ]);
});

test('an admin without an available company gets an empty dashboard', function (bool $archived) {
    ($this->dueOn)('2026-12-10');
    if ($archived) {
        $this->company->delete();
    } else {
        $this->admin->update(['company_id' => null]);
    }

    $props = ($this->props)($this->admin->fresh());

    expect($props['missingCompany'])->toBeTrue()
        ->and($props['company'])->toBeNull()
        ->and(collect($props['stats'])->flatten()->unique()->values()->all())->toBe([0])
        ->and($props['stats']['enrollments'])->toHaveKeys(['assigned_courses', 'average_progress'])
        ->and($props['deadlineCounts'])->toBe(['overdue' => 0, 'due_soon' => 0])
        ->and($props['renewalsCount'])->toBe(0)
        ->and($props['links'])->toBe(['learners' => null, 'requests' => null, 'create_request' => null]);
    foreach (['deadlines', 'renewals', 'recentRequests', 'recentLearners'] as $list) {
        expect($props[$list])->toBe([]);
    }
})->with(['no company' => false, 'archived company' => true]);

test('links are null without the matching permission', function () {
    ($this->dueOn)('2026-12-10');
    ($this->newRequest)();
    foreach (['Super-admin', 'Admin'] as $role) {
        Role::findByName($role)->syncPermissions([]);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $props = ($this->props)($this->superAdmin->fresh());
    expect(array_filter($props['links']))->toBe(['individual_requests' => route('individual-requests.index')])
        ->and($props['pendingRequests'][0]['url'])->toBeNull()
        ->and($props['deadlines'][0]['url'])->toBeNull()
        ->and($props['companies'][0]['action_url'])->toBeNull()
        ->and(array_filter($props['permissions']))->toBe([]);

    $props = ($this->props)($this->admin->fresh());
    expect(array_filter($props['links']))->toBe([])
        ->and($props['recentRequests'][0]['url'])->toBeNull()
        ->and($props['recentLearners'][0]['url'])->toBeNull()
        ->and($props['deadlines'][0]['url'])->toBeNull()
        ->and(array_filter($props['permissions']))->toBe([]);
});

test('the number of queries does not grow with the data', function () {
    $fill = function (int $companies) {
        foreach (range(1, $companies) as $index) {
            $company = Company::create(['name' => "Company $index", 'email' => str()->random(8) . '@example.test']);
            foreach ([$company, $this->company] as $owner) {
                $owned = ['company_id' => $owner->id];
                $course = ($this->newCourse)();
                $version = ($this->newCourse)();
                $version->forceFill(['source_course_id' => $course->id, 'version' => 'v1'])->save();
                $learner = ['user_id' => ($this->newLearner)($owner)->id, 'course_id' => $course->id];
                ($this->grant)(($this->newEnrollment)($owned + $learner + ['delivery_course_id' => $version->id]), '2026-12-01', '2026-12-10', $owned);
                ($this->newEnrollment)($owned + [
                    'user_id' => ($this->newLearner)($owner)->id, 'status' => 'completed', 'completed_at' => now(), 'expired_at' => now()->addDays(9),
                ]);
                ($this->newRequest)($owned);
            }
            IndividualRequest::create(['reference' => str()->random(12), 'user_id' => $learner['user_id'], 'status' => 'pending']);
        }
    };
    $measure = function (User $user) {
        ($this->props)($user->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->props)($user->fresh());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $fill(2);
    $before = [$measure($this->superAdmin), $measure($this->admin)];
    $fill(6);
    $after = [$measure($this->superAdmin), $measure($this->admin)];

    expect($after)->toBe($before)->and(max($after))->toBeLessThan(50);
});
