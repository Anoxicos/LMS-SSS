<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CourseVersion;
use App\Services\KpiMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Vinkla\Hashids\Facades\Hashids;

// Today is Wednesday 2026-12-16, so the default 90 days run from 2026-09-18 to 2026-12-16
// and the previous 90 days from 2026-06-20 to 2026-09-17.
beforeEach(function () {
    $this->seed();
    $this->travelTo(now()->setDate(2026, 12, 16)->setTime(12, 0));
    $this->superAdmin = User::factory()->create()->assignRole('Super-admin');
    $this->company = Company::create(['name' => 'SafeSky test', 'email' => 'a@example.test', 'status' => 'active']);
    $this->other = Company::create(['name' => 'Other', 'email' => 'b@example.test', 'status' => 'active']);
    $this->admin = User::factory()->create(['company_id' => $this->company->id])->assignRole('Admin');
    $this->category = Category::create(['name' => 'Training', 'is_active' => true]);
    $this->newCourse = fn (string $title, float $hours = 2) => Course::create([
        'category_id' => $this->category->id, 'title' => $title, 'is_published' => true, 'duration_hours' => $hours,
    ]);
    $this->course = ($this->newCourse)('Alpha');
    $this->newLearner = fn (?Company $company = null) => User::factory()
        ->create(['company_id' => ($company ?? $this->company)->id])->assignRole('Learner');
    // validated_at stays empty, so requests do not count as decided unless a test says so.
    $this->newRequest = fn (array $attributes = []) => CompanyRequest::create($attributes + [
        'company_id' => $this->company->id,
        'course_id' => $this->course->id,
        'reference' => 'TEST-' . str()->random(10),
        'status' => 'approved',
        'start_date' => '2025-01-01',
        'end_date' => '2026-12-20',
    ]);
    // Every company enrollment comes from a request; this one has no end date, so no deadline.
    $this->openEnded = ($this->newRequest)(['end_date' => null]);
    $this->train = function (array $attributes = []) {
        $company = Company::find($attributes['company_id'] ?? $this->company->id);

        return Enrollment::create($attributes + [
            'user_id' => $attributes['user_id'] ?? ($this->newLearner)($company)->id,
            'course_id' => $this->course->id,
            'company_id' => $company->id,
            'company_request_id' => $this->openEnded->id,
            'access_type' => 'company',
            'status' => isset($attributes['completed_at']) ? 'completed' : 'in_progress',
            'is_approved' => true,
        ]);
    };
    $this->grant = function (Enrollment $enrollment, string $start, string $end, array $attributes = []) {
        $request = ($this->newRequest)($attributes + [
            'company_id' => $enrollment->company_id, 'start_date' => $start, 'end_date' => $end,
        ]);
        $request->users()->attach($enrollment->user_id, [
            'status' => 'approved', 'enrollment_id' => $enrollment->id, 'access_approved_at' => '2025-01-01 00:00:00',
        ]);

        return $request;
    };
    $this->due = function (string $end, ?string $completedAt = null, array $attributes = []) {
        $enrollment = ($this->train)($attributes + ['completed_at' => $completedAt]);
        ($this->grant)($enrollment, '2025-01-01', $end);

        return $enrollment;
    };
    $this->exam = fn (Enrollment $enrollment, string $status, ?string $submittedAt, array $attributes = []) => $enrollment->exams()
        ->create($attributes + [
            'title' => 'Exam', 'is_final_exam' => true, 'status' => $status, 'passed' => $status === 'passed', 'submitted_at' => $submittedAt,
        ]);
    $this->props = function (User $user, array $query = [], string $route = 'kpis.index') {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));

        return $this->actingAs($user)
            ->get(route($route, $query), array_filter(['X-Inertia' => 'true', 'X-Inertia-Version' => $version]))
            ->assertOk()->json('props');
    };
    $this->workbook = function (User $user, array $query = []) {
        $response = $this->actingAs($user)->get(route('kpis.export', $query))->assertOk();

        return IOFactory::load($response->baseResponse->getFile()->getPathname());
    };
});

test('the on-time rate counts deadlines that fell in the period, completed or not', function () {
    ($this->due)('2026-10-10', '2026-10-10 23:59:59'); // last second of the last day: on time
    ($this->due)('2026-10-10', '2026-10-11 00:00:00'); // one second later: late
    ($this->due)('2026-09-18', '2026-09-01 10:00:00'); // first day of the period, finished before it: on time
    ($this->due)('2026-12-15');                        // yesterday, unfinished
    ($this->due)('2026-12-16', '2026-12-10 10:00:00'); // today is not over yet
    ($this->due)('2026-12-17');
    ($this->due)('2026-09-17', '2026-09-17 10:00:00'); // previous period, on time
    ($this->due)('2026-06-20');                        // first day of the previous period, unfinished
    ($this->due)('2026-07-15', '2026-12-01 10:00:00'); // previous period, late
    ($this->due)('2026-06-19');                        // before the previous period

    foreach ([$this->superAdmin, $this->admin] as $viewer) {
        $props = ($this->props)($viewer);

        // 2 of 4 now, 1 of 3 before. Open: 12-15, 12-17, 06-20 and 06-19, of which three are overdue.
        expect($props['kpis']['on_time_rate'])->toEqual([
            'value' => 50, 'numerator' => 2, 'denominator' => 4,
            'previous' => ['value' => 33.3, 'numerator' => 1, 'denominator' => 3],
        ])->and($props['kpis']['overdue_now'])->toBe(['value' => 3, 'open' => 4])
            // The completion of 09-17 belongs to the previous period, so September is empty.
            ->and($props['trend'])->toEqual([
                ['key' => '2026-09', 'partial' => true, 'completions' => 0, 'on_time_rate' => 100, 'on_time_denominator' => 1],
                ['key' => '2026-10', 'partial' => false, 'completions' => 2, 'on_time_rate' => 50, 'on_time_denominator' => 2],
                ['key' => '2026-11', 'partial' => false, 'completions' => 0, 'on_time_rate' => null, 'on_time_denominator' => 0],
                ['key' => '2026-12', 'partial' => true, 'completions' => 2, 'on_time_rate' => 0, 'on_time_denominator' => 1],
            ])
            ->and($props['trend'][2]['on_time_rate'])->toBeNull();
    }
});

test('the final deadline counts after an extension, also for finished training', function () {
    // Due 11-30 after the extension, so the completion on 11-20 is on time and October has no deadline.
    $extended = ($this->due)('2026-10-31', '2026-11-20 10:00:00');
    ($this->grant)($extended, '2026-10-15', '2026-11-30');
    // Extended past today: not due yet.
    ($this->grant)(($this->due)('2026-11-05', '2026-11-10 10:00:00'), '2026-11-01', '2027-02-01');
    // Extended out of the previous period and still missed.
    ($this->grant)(($this->due)('2026-08-31'), '2026-08-01', '2026-12-10');

    $props = ($this->props)($this->admin);

    expect($props['kpis']['on_time_rate'])->toEqual([
        'value' => 50, 'numerator' => 1, 'denominator' => 2,
        'previous' => ['value' => null, 'numerator' => 0, 'denominator' => 0],
    ])->and(array_column($props['trend'], 'on_time_denominator', 'key'))
        ->toBe(['2026-09' => 0, '2026-10' => 0, '2026-11' => 1, '2026-12' => 1]);
});

test('the request timezone decides the end of the last day', function () {
    $this->travelTo(now()->setTime(3, 0)); // 22:00 on 12-15 in New York
    $newYork = ['timezone' => 'America/New_York'];
    // 04:59:59 UTC on 11-11 is still 11-10 in New York; 05:00 UTC is midnight.
    ($this->grant)(($this->train)(['completed_at' => '2026-11-11 04:59:59']), '2025-01-01', '2026-11-10', $newYork);
    ($this->grant)(($this->train)(['completed_at' => '2026-11-11 05:00:00']), '2025-01-01', '2026-11-10', $newYork);
    // In Tokyo the day ended at 15:00 UTC.
    ($this->grant)(($this->train)(['completed_at' => '2026-11-10 15:00:00']), '2025-01-01', '2026-11-10', ['timezone' => 'Asia/Tokyo']);
    ($this->grant)(($this->train)(), '2025-01-01', '2026-12-15', $newYork); // not over yet there
    ($this->due)('2026-12-15');                                             // over in UTC

    $kpis = ($this->props)($this->admin)['kpis'];
    expect($kpis['on_time_rate'])->toMatchArray(['numerator' => 1, 'denominator' => 4])
        ->and($kpis['on_time_rate']['value'])->toEqual(25)
        ->and($kpis['overdue_now'])->toBe(['value' => 1, 'open' => 2]);
});

test('completions and hours use the certification date and the delivered course', function () {
    $beta = ($this->newCourse)('Beta', 7.5);
    ($this->train)(['completed_at' => '2026-09-18 00:00:00']);                             // 2 h, first moment
    ($this->train)(['completed_at' => '2026-12-16 11:00:00', 'course_id' => $beta->id]);   // 7.5 h
    ($this->train)(['completed_at' => '2026-09-17 23:59:59', 'course_id' => $beta->id]);   // previous, 7.5 h
    ($this->train)(['completed_at' => '2026-06-19 23:59:59']);                             // too old
    ($this->train)();
    // The first passed exam is the completion, even when completed_at was reset or written later.
    $reset = ($this->train)();                                                             // 2 h
    ($this->exam)($reset, 'passed', '2026-10-05 10:00:00');
    ($this->exam)($reset, 'passed', '2026-11-05 10:00:00');
    $later = ($this->train)(['completed_at' => '2026-12-01 10:00:00']);                    // previous, 2 h
    ($this->exam)($later, 'passed', '2026-08-01 10:00:00');
    ($this->exam)(($this->train)(), 'passed', '2026-10-01 10:00:00')->delete();
    // Without an exam requirement only completed_at counts.
    $gamma = ($this->newCourse)('Gamma', 1);
    $gamma->forceFill(['assessment_type' => 'none'])->save();
    $noExam = ($this->train)(['course_id' => $gamma->id, 'completed_at' => '2026-11-11 10:00:00']); // 1 h
    ($this->exam)($noExam, 'passed', '2026-07-01 10:00:00');
    // A delivered version keeps its own 2 h when the catalog course changes to 50 h.
    $version = app(CourseVersion::class)->capture($this->course);
    Enrollment::where('course_id', $this->course->id)->update(['delivery_course_id' => $version->id]);
    $this->course->update(['duration_hours' => 50]);

    $props = ($this->props)($this->admin);

    // Now: 2 + 7.5 + 2 (reset) + 1 (no exam). Before: 7.5 + 2 (exam passed in August).
    expect($props['kpis']['completions'])->toBe(['value' => 4, 'previous' => ['value' => 2]])
        ->and($props['kpis']['hours'])->toEqual(['value' => 12.5, 'previous' => ['value' => 9.5]])
        ->and(array_column($props['trend'], 'completions', 'key'))
        ->toBe(['2026-09' => 1, '2026-10' => 1, '2026-11' => 1, '2026-12' => 1]);

    // Versions belong to their catalog course.
    expect(array_column($props['options']['courses'], 'title'))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($props['courses'][0])->toMatchArray(['hashid' => $this->course->hashid, 'title' => 'Alpha', 'assigned' => 6, 'completions' => 2]);

    // The SQL date agrees with the model for every row above.
    $sql = (new ReflectionClass(KpiMetrics::class))->getConstant('COMPLETED_AT');
    foreach (Enrollment::query()->select('enrollments.*')->selectRaw("$sql as finished_at")->get() as $enrollment) {
        expect($enrollment->finished_at)
            ->toBe(($enrollment->certificationCompletedAt() ?? $enrollment->completed_at)?->toDateTimeString());
    }
});

test('the pass rate counts final exams with a result', function () {
    [$a, $b, $c] = [($this->train)(), ($this->train)(), ($this->train)()];
    ($this->exam)($a, 'failed', '2026-10-01 10:00:00');
    ($this->exam)($a, 'passed', '2026-10-02 10:00:00', ['attempt_number' => 2]);
    ($this->exam)($b, 'expired', '2026-10-01 10:00:00');
    ($this->exam)($b, 'passed', '2026-12-16 10:00:00', ['attempt_number' => 2]); // first attempt with a result
    ($this->exam)($c, 'failed', '2026-09-17 23:59:59');
    ($this->exam)($c, 'failed', '2026-09-18 00:00:00', ['attempt_number' => 2]);
    ($this->exam)($c, 'in_progress', null);
    ($this->exam)($c, 'submitted', '2026-10-01 10:00:00');
    ($this->exam)($c, 'passed', '2026-10-03 10:00:00', ['is_final_exam' => false]);
    ($this->exam)($c, 'passed', '2026-10-04 10:00:00')->delete();

    // Now: a failed, a passed, b passed, c failed. First attempts: a failed, b passed. Before: c failed.
    expect(($this->props)($this->admin)['kpis']['pass_rate'])->toEqual([
        'value' => 50, 'numerator' => 2, 'denominator' => 4,
        'first_attempt' => ['value' => 50, 'numerator' => 1, 'denominator' => 2],
        'previous' => ['value' => 0, 'numerator' => 0, 'denominator' => 1],
    ]);
});

test('approval time is the median of the decided requests', function () {
    $decided = fn (string $created, ?string $validated, array $attributes = [], array $forced = []) => ($this->newRequest)(
        $attributes + ['validated_at' => $validated]
    )->forceFill($forced + ['created_at' => $created])->save();
    $decided('2026-10-01 00:00:00', '2026-10-02 00:00:00');                           // 1 day
    $decided('2026-09-01 00:00:00', '2026-09-18 00:00:00', ['status' => 'rejected']); // 17 days
    $decided('2026-12-10 00:00:00', '2026-12-12 12:00:00');                           // 2.5 days
    $decided('2026-12-01 00:00:00', '2026-12-05 00:00:00');                           // 4 days
    $decided('2026-12-01 00:00:00', null, ['status' => 'pending']);
    $decided('2026-12-01 00:00:00', '2026-12-02 00:00:00', [], ['deleted_at' => '2026-12-03 00:00:00']);
    $decided('2026-09-09 23:59:59', '2026-09-17 23:59:59');                           // previous, 8 days
    $decided('2026-10-01 00:00:00', '2026-11-30 00:00:00', ['company_id' => $this->other->id]); // 60 days

    // The median of 1, 2.5, 4, 17 is 3.25, rounded to 3.3. With the 60 days of the other company it is 4.
    expect(($this->props)($this->admin)['kpis']['approval_days'])->toEqual([
        'value' => 3.3, 'denominator' => 4, 'previous' => ['value' => 8, 'denominator' => 1],
    ])->and(($this->props)($this->superAdmin)['kpis']['approval_days'])->toEqual([
        'value' => 4, 'denominator' => 5, 'previous' => ['value' => 8, 'denominator' => 1],
    ]);
});

test('overdue and renewals agree with the dashboard', function () {
    $expires = fn (string $date) => ($this->train)(['completed_at' => '2025-12-20 10:00:00', 'expired_at' => "$date 23:59:59"]);
    $expires('2026-12-15'); // expired
    $expires('2026-12-16'); // last day
    $expires('2027-03-16'); // 90 days
    $expires('2027-03-17');
    ($this->train)(['user_id' => $expires('2026-11-01')->user_id, 'company_request_id' => null]);    // being renewed
    ($this->train)(['completed_at' => '2026-01-31 10:00:00', 'duree_validite_formation' => 13]);     // 2027-02-28

    ($this->due)('2026-12-01');
    ($this->due)('2026-12-16');
    ($this->due)('2026-12-01')->forceFill(['closed_at' => now()])->save();
    ($this->due)('2026-12-01', null, ['is_approved' => false]);
    ($this->due)('2026-12-01')->user->delete();
    $withdrawn = ($this->newCourse)('Withdrawn');
    $withdrawn->forceFill(['withdrawn_at' => now()])->save();
    ($this->due)('2026-12-01', null, ['course_id' => $withdrawn->id]);
    $removed = ($this->train)();
    ($this->grant)($removed, '2025-01-01', '2026-12-01')->users()->updateExistingPivot($removed->user_id, ['status' => 'removed']);
    $legacy = ($this->newRequest)(['end_date' => '2026-12-02']);
    ($this->train)(['company_request_id' => $legacy->id]);
    ($this->train)(['company_request_id' => $legacy->id])->forceFill(['company_id' => null])->save();
    ($this->due)('2026-12-03', null, ['company_id' => $this->other->id]);
    // Moved to another company: on no company's list, but still overdue on the platform.
    ($this->due)('2026-12-04', null, ['user_id' => ($this->newLearner)($this->other)->id]);

    // Overdue for the admin: 12-01 and the legacy request; 12-16 is open. The platform adds three more.
    foreach ([[$this->admin, 2, 3], [$this->superAdmin, 5, 6]] as [$viewer, $overdue, $open]) {
        $kpis = ($this->props)($viewer)['kpis'];
        expect($kpis['overdue_now'])->toBe(['value' => $overdue, 'open' => $open])
            ->and(($this->props)($viewer, [], 'dashboard')['deadlineCounts']['overdue'])->toBe($overdue)
            ->and($kpis['renewals_now'])->toBe(['expired' => 1, 'expiring_90' => 3]);
    }
    expect(($this->props)($this->admin, [], 'dashboard')['renewalsCount'])->toBe(4);
});

test('a later ordinary request does not change the result of finished training', function () {
    // CompanyTraining::assign() attaches it to the finished enrollment.
    $late = ($this->due)('2026-10-27', '2026-10-31 10:00:00');
    ($this->grant)($late, '2026-12-01', '2026-12-14');
    $onTime = ($this->due)('2026-10-20', '2026-10-19 10:00:00');
    // Its dates had started before the completion, but it was approved two days after it.
    ($this->grant)($onTime, '2026-10-15', '2026-12-10')->users()
        ->updateExistingPivot($onTime->user_id, ['access_approved_at' => '2026-10-21 10:00:00']);
    // Already done when first requested: no deadline result.
    ($this->grant)(($this->train)(['completed_at' => '2026-09-30 10:00:00']), '2026-11-01', '2026-11-30');
    // Open training still follows every window.
    ($this->grant)(($this->due)('2026-10-27'), '2026-12-01', '2026-12-14');

    foreach ([$this->superAdmin, $this->admin] as $viewer) {
        $props = ($this->props)($viewer);
        // October: one late, one on time. December: only the unfinished training.
        expect(array_map(fn ($month) => [$month['on_time_rate'], $month['on_time_denominator']], $props['trend']))
            ->toEqual([[null, 0], [50, 2], [null, 0], [0, 1]])
            ->and($props['kpis']['on_time_rate'])->toMatchArray(['value' => 33.3, 'numerator' => 1, 'denominator' => 3])
            ->and($props['kpis']['overdue_now'])->toBe(['value' => 1, 'open' => 1]);
    }
});

test('approving a removed learner again keeps the result', function () {
    $enrollment = ($this->train)(['completed_at' => '2026-10-10 10:00:00']);
    $request = ($this->grant)($enrollment, '2026-10-01', '2026-10-31');
    $enrollment->update(['company_request_id' => $request->id]);
    $request->users()->updateExistingPivot($enrollment->user_id, ['access_approved_at' => '2026-10-15 10:00:00']);

    expect(($this->props)($this->admin)['kpis']['on_time_rate'])->toMatchArray(['numerator' => 1, 'denominator' => 1]);
});

test('training finished privately before the request is not a company result', function () {
    $private = function (?string $completedAt, string $start, array $request = []) {
        $enrollment = ($this->train)(['completed_at' => $completedAt, 'access_type' => 'individual', 'company_id' => null, 'company_request_id' => null]);
        ($this->grant)($enrollment, $start, '2026-12-10', $request + ['company_id' => $this->company->id]);

        return $enrollment;
    };
    $before = $private('2026-10-10 10:00:00', '2026-11-01');
    ($this->exam)($before, 'failed', '2026-10-09 10:00:00');
    ($this->exam)($before, 'passed', '2026-10-10 10:00:00');
    // Started privately, finished after the company took over: the completion and the second exam count.
    $during = $private('2026-11-20 10:00:00', '2026-11-01');
    ($this->exam)($during, 'failed', '2026-10-20 10:00:00');
    ($this->exam)($during, 'passed', '2026-11-20 10:00:00');
    // Access opens at midnight in New York, 04:00 UTC: one second too early, then exactly on time.
    $private('2026-11-01 03:59:59', '2026-11-01', ['timezone' => 'America/New_York']);
    $private('2026-11-01 04:00:00', '2026-11-01', ['timezone' => 'America/New_York']);

    foreach ([$this->superAdmin, $this->admin] as $viewer) {
        $props = ($this->props)($viewer);
        expect($props['kpis']['completions']['value'])->toBe(2)
            ->and($props['kpis']['hours']['value'])->toEqual(4)
            ->and($props['kpis']['pass_rate'])->toMatchArray(['numerator' => 1, 'denominator' => 1])
            ->and($props['kpis']['pass_rate']['first_attempt']['denominator'])->toBe(0)
            ->and($props['kpis']['on_time_rate'])->toMatchArray(['numerator' => 2, 'denominator' => 2])
            ->and($props['courses'][0])->toMatchArray(['assigned' => 4, 'completions' => 2, 'pass_denominator' => 1]);
    }
    expect(($this->props)($this->superAdmin)['companies'][0])->toMatchArray(['name' => 'SafeSky test', 'completions' => 2, 'pass_denominator' => 1]);
});

test('closed training and removed learners are not assigned but keep their figures', function () {
    $remove = fn (Enrollment $enrollment, CompanyRequest $request) => $request->users()
        ->updateExistingPivot($enrollment->user_id, ['status' => 'removed']);
    $beta = ($this->newCourse)('Beta', 3);
    $gamma = ($this->newCourse)('Gamma');
    ($this->due)('2026-12-01', '2026-11-30 10:00:00');
    $closed = ($this->due)('2026-11-01');
    $closed->forceFill(['closed_at' => now()])->save();
    ($this->exam)($closed, 'failed', '2026-10-30 10:00:00');
    // A learner replaced by a colleague on the same request.
    $replaced = ($this->train)();
    $request = ($this->grant)($replaced, '2026-11-01', '2026-12-14');
    $remove($replaced, $request);
    $colleague = ($this->train)();
    $request->users()->attach($colleague->user_id, [
        'status' => 'approved', 'enrollment_id' => $colleague->id, 'access_approved_at' => '2026-11-10 10:00:00',
    ]);
    // Removed from one of two requests: still assigned.
    $shared = ($this->due)('2026-12-20');
    $remove($shared, ($this->grant)($shared, '2026-12-01', '2026-12-25'));
    // The only learner on Beta, and the only one of the other company, finished and was removed.
    $gone = ($this->train)(['course_id' => $beta->id, 'company_id' => $this->other->id, 'completed_at' => '2026-10-05 10:00:00']);
    $remove($gone, ($this->grant)($gone, '2026-10-01', '2026-10-31'));
    // Nothing assigned and nothing in the period: no row.
    $empty = ($this->train)(['course_id' => $gamma->id]);
    $remove($empty, ($this->grant)($empty, '2026-10-01', '2026-10-31'));

    $props = ($this->props)($this->superAdmin);
    // Alpha: the finished one, the colleague and the shared one.
    expect(array_column($props['courses'], 'assigned', 'title'))->toBe(['Alpha' => 3, 'Beta' => 0])
        ->and(array_column($props['companies'], 'assigned', 'name'))->toBe(['Other' => 0, 'SafeSky test' => 3])
        ->and($props['courses'][1])->toMatchArray(['completions' => 1, 'on_time_denominator' => 0])
        ->and($props['kpis']['completions']['value'])->toBe(2)
        ->and($props['kpis']['hours']['value'])->toEqual(5)
        ->and($props['kpis']['on_time_rate'])->toMatchArray(['numerator' => 1, 'denominator' => 2])
        ->and($props['kpis']['pass_rate']['denominator'])->toBe(1);
    foreach (['courses', 'companies'] as $rows) {
        expect(array_sum(array_column($props[$rows], 'completions')))->toBe(2)
            ->and(array_sum(array_column($props[$rows], 'on_time_denominator')))->toBe(2)
            ->and(array_sum(array_column($props[$rows], 'pass_denominator')))->toBe(1)
            ->and(array_sum(array_column($props[$rows], 'overdue')))->toBe($props['kpis']['overdue_now']['value'])->toBe(1);
    }
});

test('rates without any data are null', function () {
    $props = ($this->props)($this->admin);
    $empty = ['value' => null, 'numerator' => 0, 'denominator' => 0];

    expect($props['kpis'])->toEqual([
        'on_time_rate' => $empty + ['previous' => $empty],
        'completions' => ['value' => 0, 'previous' => ['value' => 0]],
        'hours' => ['value' => 0, 'previous' => ['value' => 0]],
        'pass_rate' => $empty + ['first_attempt' => $empty, 'previous' => $empty],
        'approval_days' => ['value' => null, 'denominator' => 0, 'previous' => ['value' => null, 'denominator' => 0]],
        'overdue_now' => ['value' => 0, 'open' => 0],
        'renewals_now' => ['expired' => 0, 'expiring_90' => 0],
    ])->and($props['kpis']['on_time_rate']['value'])->toBeNull()
        ->and($props['kpis']['pass_rate']['first_attempt']['value'])->toBeNull()
        ->and($props['kpis']['pass_rate']['previous']['value'])->toBeNull()
        ->and($props['kpis']['approval_days']['value'])->toBeNull()
        ->and($props['companies'])->toBe([])
        ->and($props['courses'])->toBe([])
        ->and($props['options'])->toBe(['companies' => [], 'courses' => []])
        ->and($props['trend'])->toHaveCount(4);
});

test('the previous period has the same number of days', function (array $query, array $expected, int $months) {
    $props = ($this->props)($this->superAdmin, $query);
    $filters = $props['filters'];

    expect([$filters['from'], $filters['to'], $filters['previous_from'], $filters['previous_to']])->toBe($expected)
        ->and($filters['period'])->toBe($query['period'] ?? '90d')
        ->and($filters['company'])->toBeNull()
        ->and($filters['course'])->toBeNull()
        ->and($props['trend'])->toHaveCount($months)
        ->and($props['export_url'])->toBe(route('kpis.export', $query + ['period' => '90d']));
})->with([
    'default' => [[], ['2026-09-18', '2026-12-16', '2026-06-20', '2026-09-17'], 4],
    '30d' => [['period' => '30d'], ['2026-11-17', '2026-12-16', '2026-10-18', '2026-11-16'], 2],
    '12m' => [['period' => '12m'], ['2025-12-17', '2026-12-16', '2024-12-17', '2025-12-16'], 13],
    'ytd' => [['period' => 'ytd'], ['2026-01-01', '2026-12-16', '2025-01-16', '2025-12-31'], 12],
    'one day' => [['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-01'], ['2026-03-01', '2026-03-01', '2026-02-28', '2026-02-28'], 1],
    '731 days' => [['period' => 'custom', 'from' => '2024-12-16', 'to' => '2026-12-16'], ['2024-12-16', '2026-12-16', '2022-12-16', '2024-12-15'], 25],
]);

test('only months cut by the period are partial', function () {
    $props = ($this->props)($this->admin, ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-11-29']);

    expect(array_column($props['trend'], 'partial', 'key'))->toBe(['2026-10' => false, '2026-11' => true]);
});

test('invalid dates are rejected and unknown filters are not found', function () {
    $custom = fn (?string $from, ?string $to) => ['period' => 'custom', 'from' => $from, 'to' => $to];
    foreach ([
        [['period' => 'week'], 'period'],
        [['period' => ['90d']], 'period'],
        [$custom(null, null), ['from', 'to']],
        [$custom('2026-12-02', '2026-12-01'), 'to'],
        [$custom('2026-12-01', '2026-12-17'), 'to'],
        [$custom('2026-02-30', '2026-12-01'), 'from'],
        [$custom('2024-12-15', '2026-12-16'), 'from'], // 732 days
        [$custom('0001-01-01', '0001-01-02'), 'from'],
        [['company' => ['x']], 'company'],
    ] as [$query, $errors]) {
        foreach (['kpis.index', 'kpis.export'] as $route) {
            $this->actingAs($this->superAdmin)->from('/somewhere')->get(route($route, $query))
                ->assertRedirect('/somewhere')->assertSessionHasErrors($errors);
        }
    }
    // Leftover dates do not matter for a fixed period.
    $this->get(route('kpis.index', ['period' => '30d', 'from' => 'x', 'to' => 'y']))->assertOk();

    $archived = Company::create(['name' => 'Archived', 'email' => 'c@example.test']);
    $archived->delete();
    $version = app(CourseVersion::class)->capture($this->course);
    foreach ([
        ['company' => 'nope'], ['company' => $archived->hashid],
        ['course' => 'nope'], ['course' => $version->hashid], ['course' => Hashids::encode(999999)],
    ] as $query) {
        $this->get(route('kpis.index', $query))->assertNotFound();
        $this->get(route('kpis.export', $query))->assertNotFound();
    }
});

test('guests, learners and admins without a company are refused', function () {
    $noCompany = User::factory()->create(['company_id' => null])->assignRole('Admin');
    $archived = Company::create(['name' => 'Archived', 'email' => 'c@example.test']);
    $orphan = User::factory()->create(['company_id' => $archived->id])->assignRole('Admin');
    $archived->delete();
    $noRole = User::factory()->create(['company_id' => $this->company->id]);

    foreach (['kpis.index', 'kpis.export'] as $route) {
        $this->get(route($route))->assertRedirect(route('login'));
    }
    foreach ([($this->newLearner)(), $noCompany, $orphan, $noRole] as $user) {
        foreach (['kpis.index', 'kpis.export'] as $route) {
            $this->actingAs($user)->get(route($route, ['company' => $this->company->hashid]))->assertForbidden();
        }
    }
});

test('a company admin stays in their own company whatever the query says', function () {
    $beta = ($this->newCourse)('Beta');
    ($this->exam)(($this->due)('2026-12-01', '2026-11-30 10:00:00'), 'passed', '2026-11-30 10:00:00');
    ($this->due)('2026-12-02')->forceFill(['company_id' => null])->save(); // individual training the company took over
    foreach (range(1, 3) as $ignored) {
        $foreign = ($this->due)('2026-12-01', null, ['company_id' => $this->other->id, 'course_id' => $beta->id]);
        ($this->exam)($foreign, 'failed', '2026-11-30 10:00:00');
    }
    // This learner left for the other company.
    ($this->due)('2026-12-01', '2026-11-30 10:00:00', ['user_id' => ($this->newLearner)($this->other)->id]);

    $own = ($this->props)($this->admin);
    foreach ([$this->other->hashid, 'nope', ['x']] as $company) {
        $tampered = ($this->props)($this->admin, ['company' => $company]);
        expect($tampered)->toEqual($own)->and($tampered['filters']['company'])->toBeNull();
    }
    expect($own['scope'])->toBe(['is_super_admin' => false, 'company_name' => 'SafeSky test'])
        ->and($own['options'])->toBe(['companies' => [], 'courses' => [['hashid' => $this->course->hashid, 'title' => 'Alpha']]])
        ->and($own['companies'])->toBe([])
        ->and($own['courses'])->toEqual([[
            'hashid' => $this->course->hashid, 'title' => 'Alpha', 'assigned' => 2, 'completions' => 1,
            'on_time_rate' => 50, 'on_time_denominator' => 2, 'pass_rate' => 100, 'pass_denominator' => 1, 'overdue' => 1,
        ]]);

    // A course only the other company takes shows nothing.
    $foreign = ($this->props)($this->admin, ['course' => $beta->hashid]);
    expect($foreign['courses'])->toBe([])
        ->and($foreign['kpis']['overdue_now'])->toBe(['value' => 0, 'open' => 0])
        ->and($foreign['kpis']['pass_rate']['denominator'])->toBe(0);

    $book = ($this->workbook)($this->admin, ['company' => $this->other->hashid]);
    expect($book->getSheetNames())->toBe(['Summary', 'Courses'])
        ->and($book->getSheet(0)->getCell('B5')->getValue())->toBe('SafeSky test')
        ->and($book->getSheet(1)->toArray(null, false, false))->toHaveCount(2)
        ->and($book->getSheet(1)->getCell('A2')->getValue())->toBe('Alpha');
});

test('the super admin compares companies and can filter by company and course', function () {
    $beta = ($this->newCourse)('Beta');
    ($this->exam)(($this->due)('2026-12-01', '2026-11-30 10:00:00'), 'passed', '2026-11-30 10:00:00');
    ($this->due)('2026-12-01', null, ['course_id' => $beta->id]);
    $failed = ($this->due)('2026-12-01', null, ['company_id' => $this->other->id, 'course_id' => $beta->id]);
    ($this->exam)($failed, 'failed', '2026-11-30 10:00:00');
    ($this->train)(['company_id' => $this->other->id]);
    ($this->due)('2026-12-01', '2026-11-30 10:00:00', ['user_id' => ($this->newLearner)($this->other)->id]); // moved away
    Enrollment::create([ // not company training
        'user_id' => User::factory()->create()->id, 'course_id' => $this->course->id, 'access_type' => 'individual',
        'status' => 'completed', 'completed_at' => now(), 'is_approved' => true,
    ]);
    Company::create(['name' => 'Idle', 'email' => 'c@example.test']);

    $props = ($this->props)($this->superAdmin);
    expect($props['scope'])->toBe(['is_super_admin' => true, 'company_name' => null])
        ->and($props['kpis']['completions']['value'])->toBe(2)
        ->and($props['kpis']['on_time_rate'])->toMatchArray(['numerator' => 2, 'denominator' => 4])
        ->and(array_column($props['options']['companies'], 'name'))->toBe(['Idle', 'Other', 'SafeSky test'])
        ->and($props['companies'])->toEqual([
            [
                'hashid' => $this->other->hashid, 'name' => 'Other', 'assigned' => 2, 'completions' => 0,
                'on_time_rate' => 0, 'on_time_denominator' => 1, 'pass_rate' => 0, 'pass_denominator' => 1, 'overdue' => 1,
                'url' => route('companies.show', $this->other->hashid),
            ],
            [
                'hashid' => $this->company->hashid, 'name' => 'SafeSky test', 'assigned' => 2, 'completions' => 1,
                'on_time_rate' => 50, 'on_time_denominator' => 2, 'pass_rate' => 100, 'pass_denominator' => 1, 'overdue' => 1,
                'url' => route('companies.show', $this->company->hashid),
            ],
        ])
        ->and(array_column($props['courses'], 'assigned', 'title'))->toBe(['Alpha' => 3, 'Beta' => 2])
        ->and(array_column($props['courses'], 'overdue', 'title'))->toBe(['Alpha' => 0, 'Beta' => 2]);

    // The filtered page matches what the company itself sees.
    $filtered = ($this->props)($this->superAdmin, ['company' => $this->company->hashid]);
    $same = ['kpis' => true, 'trend' => true, 'courses' => true];
    expect($filtered['filters']['company'])->toBe($this->company->hashid)
        ->and($filtered['scope'])->toBe(['is_super_admin' => true, 'company_name' => 'SafeSky test'])
        ->and($filtered['companies'])->toBe([])
        ->and($filtered['options']['companies'])->toHaveCount(3)
        ->and($filtered['export_url'])->toContain('company=' . $this->company->hashid)
        ->and(array_intersect_key($filtered, $same))->toEqual(array_intersect_key(($this->props)($this->admin), $same));

    $course = ($this->props)($this->superAdmin, ['course' => $beta->hashid]);
    expect($course['filters']['course'])->toBe($beta->hashid)
        ->and(array_column($course['courses'], 'title'))->toBe(['Beta'])
        ->and(array_column($course['options']['courses'], 'title'))->toBe(['Alpha', 'Beta'])
        ->and($course['kpis']['completions']['value'])->toBe(0)
        ->and($course['kpis']['overdue_now'])->toBe(['value' => 2, 'open' => 2])
        ->and(array_column($course['companies'], 'assigned', 'name'))->toBe(['Other' => 1, 'SafeSky test' => 1]);
});

test('the export repeats the page and keeps names as text', function () {
    $formula = '=HYPERLINK("http://example.test","x")';
    $this->company->update(['name' => $formula]);
    $this->course->update(['title' => '+1-1']);
    ($this->exam)(($this->due)('2026-12-01', '2026-11-30 10:00:00'), 'passed', '2026-11-30 10:00:00');
    ($this->due)('2026-12-01');
    ($this->due)('2026-12-01', '2026-12-05 10:00:00');
    ($this->due)('2026-08-01', '2026-07-01 10:00:00');

    $this->actingAs($this->superAdmin)->get(route('kpis.export'))->assertDownload('kpis-2026-09-18-2026-12-16.xlsx');
    $book = ($this->workbook)($this->superAdmin);
    expect($book->getSheetNames())->toBe(['Summary', 'Companies', 'Courses']);

    $summary = collect($book->getSheetByName('Summary')->toArray(null, false, false))->filter(fn ($row) => $row[0])->keyBy(0);
    $figures = fn (string $label) => array_slice($summary[$label], 1, 4);
    expect($summary['Period'][1])->toBe('Last 90 days')
        ->and($summary['From'][1])->toBe('2026-09-18')
        ->and($summary['To'][1])->toBe('2026-12-16')
        ->and($summary['Compared with'][1])->toBe('2026-06-20 to 2026-09-17')
        ->and($summary['Company'][1])->toBe('All companies')
        ->and($summary['Course'][1])->toBe('All courses')
        ->and($summary['KPI'])->toBe(['KPI', 'Value', 'Numerator', 'Denominator', 'Previous value', 'Definition'])
        // 1 of 3 on time; the previous period had 1 of 1.
        ->and($figures('On-time rate (%)'))->toEqual([33.3, 1, 3, 100])
        ->and($figures('Completions'))->toEqual([2, null, null, 1])
        ->and($figures('Training hours'))->toEqual([4, null, null, 2])
        ->and($figures('Exam pass rate (%)'))->toEqual([100, 1, 1, null])
        ->and($figures('First-attempt pass rate (%)'))->toEqual([100, 1, 1, null])
        ->and($figures('Approval time (days)'))->toEqual([null, null, 0, null])
        ->and($figures('Approval time (days)')[0])->toBeNull()
        ->and($figures('Overdue today'))->toEqual([1, 1, 1, null])
        ->and($figures('Expired qualifications')[0])->toEqual(0)->not->toBeNull()
        ->and($summary->skip(8))->toHaveCount(9)
        ->and($summary->skip(8)->every(fn ($row) => filled($row[5])))->toBeTrue();

    foreach (['Companies' => $formula, 'Courses' => '+1-1'] as $sheet => $name) {
        $cell = $book->getSheetByName($sheet)->getCell('A2');
        expect($cell->getValue())->toBe($name)
            ->and($cell->getDataType())->toBe('s')
            ->and($cell->getStyle()->getQuotePrefix())->toBeTrue()
            ->and(array_slice($book->getSheetByName($sheet)->toArray(null, false, false)[1], 1))->toEqual([4, 2, 33.3, 3, 100, 1, 1]);
    }

    $unused = ($this->newCourse)('@Unused');
    $filtered = ($this->workbook)($this->superAdmin, ['company' => $this->company->hashid, 'course' => $unused->hashid]);
    expect($filtered->getSheetNames())->toBe(['Summary', 'Courses'])
        ->and($filtered->getSheet(0)->getCell('B5')->getDataType())->toBe('s')
        ->and($filtered->getSheet(0)->getCell('B5')->getValue())->toBe($formula)
        ->and($filtered->getSheet(0)->getCell('B6')->getValue())->toBe('@Unused')
        ->and($filtered->getSheet(1)->getHighestRow())->toBe(1);
});

test('the number of queries does not grow with the data', function () {
    $fill = function (int $companies) {
        foreach (range(1, $companies) as $index) {
            $company = Company::create(['name' => "Company $index", 'email' => str()->random(8) . '@example.test']);
            foreach ([$company, $this->company] as $owner) {
                $course = ($this->newCourse)("Course $index");
                $version = app(CourseVersion::class)->capture($course);
                $owned = ['company_id' => $owner->id, 'course_id' => $course->id, 'delivery_course_id' => $version->id];
                ($this->due)('2026-12-01', null, $owned);
                ($this->exam)(($this->due)('2026-12-01', '2026-11-01 10:00:00', $owned), 'passed', '2026-11-01 10:00:00');
                $legacy = ($this->newRequest)(['company_id' => $owner->id, 'end_date' => '2026-12-01', 'validated_at' => now()]);
                ($this->train)($owned + ['company_request_id' => $legacy->id]);
            }
        }
    };
    $measure = function (User $user, string $route) {
        $this->actingAs($user->fresh())->get(route($route))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user->fresh())->get(route($route))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $all = fn () => [
        $measure($this->superAdmin, 'kpis.index'), $measure($this->admin, 'kpis.index'),
        $measure($this->superAdmin, 'kpis.export'), $measure($this->admin, 'kpis.export'),
    ];

    $fill(2);
    $before = $all();
    $fill(6);

    expect($all())->toBe($before)->and(max($before))->toBeLessThan(40);
});
