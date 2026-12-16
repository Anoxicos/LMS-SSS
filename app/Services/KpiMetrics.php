<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class KpiMetrics
{
    /**
     * Enrollment::certificationCompletedAt() in SQL, falling back to completed_at.
     * The passed exam is picked in the same order, so a missing submission date comes first and falls back too.
     */
    private const COMPLETED_AT = "CASE
        WHEN (SELECT delivered.assessment_type FROM courses delivered
            WHERE delivered.id = COALESCE(enrollments.delivery_course_id, enrollments.course_id)) <> 'final_exam'
        THEN enrollments.completed_at
        ELSE COALESCE((SELECT exams.submitted_at FROM exams
            WHERE exams.enrollment_id = enrollments.id AND exams.deleted_at IS NULL AND " . DashboardMetrics::EXAM_COUNTS['passed'] . "
            ORDER BY exams.submitted_at LIMIT 1), enrollments.completed_at)
        END";

    private const HOURS = '(SELECT delivered.duration_hours FROM courses delivered
        WHERE delivered.id = COALESCE(enrollments.delivery_course_id, enrollments.course_id))';

    private const EXAM_RESULT = '(' . DashboardMetrics::EXAM_COUNTS['passed'] . ' OR ' . DashboardMetrics::EXAM_COUNTS['failed'] . ')';

    public function __construct(private DashboardMetrics $dashboard)
    {
    }

    /** The first and last day are included. $company is null for every company, which only a super admin may ask for. */
    public function report(User $viewer, Carbon $from, Carbon $to, ?Company $company, ?Course $course, bool $isSuperAdmin): array
    {
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays((int) $from->diffInDays($to));
        [$start, $end] = [$from->toDateString(), $to->toDateString()];
        [$previousStart, $previousEnd] = [$previousFrom->toDateString(), $previousTo->toDateString()];

        $byCompany = $isSuperAdmin && !$company;
        $deadlines = $this->deadlines($company, $course, $byCompany, $previousStart, $end);
        $completions = $this->completions($company, $course, $byCompany, $previousStart, $end);
        $exams = $this->exams($company, $course, $byCompany, $previousStart, $end);
        $openings = $this->openings($completions->concat($exams)->pluck('private_id')->filter()->unique());
        $completions = $this->requestedInTime($completions, $openings, $company);
        $exams = $this->requestedInTime($exams, $openings, $company);
        $approvals = $this->approvals($company, $course, $previousStart, $end);

        $current = fn (Collection $rows) => $rows->whereBetween('day', [$start, $end]);
        $previous = fn (Collection $rows) => $rows->whereBetween('day', [$previousStart, $previousEnd]);

        $perCourse = fn (Builder $training) => DB::query()->fromSub($training, 'training')
            ->selectRaw('course_id, owner_id, COUNT(*) as total')->groupBy('course_id', 'owner_id')->get();
        $known = $perCourse($this->training($company, null, $byCompany));
        // Closed training and removed learners keep their past figures but are no longer assigned.
        $assigned = $perCourse($this->training($company, null, $byCompany)->whereNull('enrollments.closed_at')
            ->where(fn ($query) => $this->dashboard->whereWindow($query, fn ($window) => $window)));
        $courses = Course::query()->whereKey($known->pluck('course_id')->unique()->all())
            ->orderBy('title')->orderBy('id')->get(['id', 'title']);
        $companies = $isSuperAdmin ? Company::query()->orderBy('name')->orderBy('id')->get(['id', 'name']) : collect();
        $inCourse = fn (Collection $rows) => $course ? $rows->where('course_id', $course->id) : $rows;

        $figures = fn (string $key) => $this->figures(
            $key, $inCourse($known), $inCourse($assigned), $current($deadlines), $current($completions), $current($exams), $deadlines->where('overdue', true)
        );
        $courseFigures = $figures('course_id');
        $companyFigures = $byCompany ? $figures('owner_id') : collect();

        return [
            'filters' => ['previous_from' => $previousStart, 'previous_to' => $previousEnd],
            'options' => [
                'companies' => $companies->map(fn (Company $row) => ['hashid' => $row->hashid, 'name' => $row->name])->values(),
                'courses' => $courses->map(fn (Course $row) => ['hashid' => $row->hashid, 'title' => $row->title])->values(),
            ],
            'kpis' => [
                'on_time_rate' => $this->onTimeRate($current($deadlines)) + ['previous' => $this->onTimeRate($previous($deadlines))],
                'completions' => [
                    'value' => (int) $current($completions)->sum('total'),
                    'previous' => ['value' => (int) $previous($completions)->sum('total')],
                ],
                'hours' => [
                    'value' => $this->hours($current($completions)),
                    'previous' => ['value' => $this->hours($previous($completions))],
                ],
                'pass_rate' => $this->passRate($current($exams)) + [
                    'first_attempt' => $this->rate($current($exams)->sum('first_passed'), $current($exams)->sum('first_total')),
                    'previous' => $this->passRate($previous($exams)),
                ],
                'approval_days' => $this->approvalDays($current($approvals)) + ['previous' => $this->approvalDays($previous($approvals))],
                'overdue_now' => [
                    'value' => $deadlines->where('overdue', true)->count(),
                    'open' => $deadlines->where('open', true)->count(),
                ],
                'renewals_now' => $this->renewals($company, $course),
            ],
            'trend' => $this->trend($from, $to, $current($deadlines), $current($completions)),
            'companies' => $companies->filter(fn (Company $row) => $companyFigures->has($row->id))
                ->map(fn (Company $row) => ['hashid' => $row->hashid, 'name' => $row->name] + $companyFigures[$row->id] + [
                    'url' => DashboardMetrics::link($viewer, 'read company', 'companies.show', $row->hashid),
                ])->values(),
            'courses' => $courses->filter(fn (Course $row) => $courseFigures->has($row->id))
                ->map(fn (Course $row) => ['hashid' => $row->hashid, 'title' => $row->title] + $courseFigures[$row->id])
                ->values(),
        ];
    }

    /** Company training in scope. Without a company it is all training that a company owns or requested. */
    private function inScope(Builder $query, ?Company $company, ?Course $course): Builder
    {
        $course && $query->where('enrollments.course_id', $course->id);

        if ($company) {
            $this->dashboard->whereBelongsToCompany($query, $company->id);

            return $query;
        }

        return $query->whereHas('user')->where(function ($owned) {
            $this->dashboard->whereTrainedBy($owned, null);
            $owned->orWhereHas('companyRequest', fn ($request) => $request->where('status', 'approved'));
        });
    }

    /** The company whose list the training appears on, by the same rule as whereBelongsToCompany(). */
    private function withOwner(Builder $query, bool $byCompany): Builder
    {
        return $byCompany
            ? $query->selectSub(
                User::query()->select('users.company_id')->whereColumn('users.id', 'enrollments.user_id')
                    ->where(fn ($owner) => $this->dashboard->whereTrainedBy($owner, DB::raw('users.company_id'))),
                'owner_id'
            )
            : $query->selectRaw('NULL as owner_id');
    }

    private function training(?Company $company, ?Course $course, bool $byCompany): Builder
    {
        return $this->withOwner(
            $this->inScope(Enrollment::query()->select(['enrollments.id as training_id', 'enrollments.course_id'])
                ->selectRaw('CASE WHEN enrollments.company_id IS NULL THEN enrollments.id END as private_id'), $company, $course),
            $byCompany
        );
    }

    /** Open training with a deadline, and finished training that was due since $since. */
    private function deadlines(?Company $company, ?Course $course, bool $byCompany, string $since, string $until): Collection
    {
        $now = now();
        $query = fn () => $this->withOwner(
            $this->inScope($this->dashboard->deadlineQuery(null), $company, $course),
            $byCompany
        );

        $open = $query()
            ->whereNot(fn ($training) => $this->dashboard->whereCompleted($training))
            ->where(fn ($training) => $this->dashboard->whereWindow($training, fn ($window) => $window->whereNotNull('company_requests.end_date')))
            ->get()->toBase();
        // A deadline is always the end of one of the windows, so older training can be left out here.
        $finished = $query()
            ->selectRaw(self::COMPLETED_AT . ' as finished_at')->withCasts(['finished_at' => 'datetime'])
            ->where(fn ($training) => $this->dashboard->whereCompleted($training))
            ->where(fn ($training) => $this->dashboard->whereWindow(
                $training,
                fn ($window) => $window->whereBetween('company_requests.end_date', [$since, $until])
            ))
            ->get()->toBase();

        $rows = fn (Collection $training, bool $isOpen) => $training->map(function (Enrollment $enrollment) use ($now, $isOpen) {
            $deadline = $isOpen || $this->keepOpenedWindows($enrollment) ? $this->dashboard->deadline($enrollment, $now) : null;

            return $deadline ? [
                'course_id' => (int) $enrollment->course_id,
                'owner_id' => $enrollment->owner_id,
                'day' => $deadline['due_date'],
                'open' => $isOpen,
                'lapsed' => $deadline['days_left'] < 0,
                'overdue' => $isOpen && $deadline['days_left'] < 0,
                'on_time' => !$isOpen && $enrollment->finished_at?->lt($deadline['cutoff']),
            ] : null;
        })->filter();

        return $rows($open, true)->concat($rows($finished, false))->values();
    }

    /**
     * A later ordinary request is attached to the enrollment the learner already finished. Its window must not
     * replace the deadline the learner worked to. False when no window had opened: the training was already done.
     */
    private function keepOpenedWindows(Enrollment $enrollment): bool
    {
        if (!$enrollment->finished_at) {
            return true;
        }
        $windows = $enrollment->activeTrainingRequests()
            ->filter(fn (CompanyRequest $request) => !$this->openedAt($enrollment, $request)?->gt($enrollment->finished_at));
        if ($enrollment->trainingRequests->isNotEmpty() && $windows->isNotEmpty()) {
            $enrollment->setRelation('trainingRequests', $windows);
        }

        return $windows->isNotEmpty();
    }

    /** As in Enrollment::companyTrainingAccess(), except for the request that created the enrollment. */
    private function openedAt(Enrollment $enrollment, CompanyRequest $request): ?Carbon
    {
        $start = $request->opensAt();
        // Nothing can be finished before this request was approved, but approving a removed learner again moves the date.
        if ((int) $enrollment->company_request_id === (int) $request->id) {
            return $start;
        }
        $approval = $request->pivot?->access_approved_at ?? $request->validated_at;

        return $approval ? max($start ?? Carbon::parse($approval), Carbon::parse($approval)) : $start;
    }

    /** When each company gained access to training that has no company of its own. */
    private function openings(Collection $ids): Collection
    {
        return Enrollment::query()->whereKey($ids->all())->with(['trainingRequests', 'companyRequest'])->get()->toBase()
            ->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->id => $enrollment->activeTrainingRequests()
                ->map(fn (CompanyRequest $request) => [
                    'company_id' => $request->company_id,
                    'at' => $this->openedAt($enrollment, $request)?->copy()->utc()->toDateTimeString() ?? '',
                ])]);
    }

    /** Leaves out what a learner did privately before the company requested the training. */
    private function requestedInTime(Collection $rows, Collection $openings, ?Company $company): Collection
    {
        return $rows->filter(function ($row) use ($openings, $company) {
            if (!$row->private_id) {
                return true;
            }
            $companies = $openings[$row->private_id]->where('at', '<=', $row->private_at)->pluck('company_id');
            $row->owner_id = $companies->contains($row->owner_id) ? $row->owner_id : null;

            return $company ? $companies->contains($company->id) : $companies->isNotEmpty();
        })->values();
    }

    private function completions(?Company $company, ?Course $course, bool $byCompany, string $since, string $until): Collection
    {
        $training = $this->training($company, $course, $byCompany)
            ->where(fn ($query) => $this->dashboard->whereCompleted($query))
            ->selectRaw(self::COMPLETED_AT . ' as finished_at, ' . self::HOURS . ' as hours');

        return DB::query()->fromSub($training, 'training')
            ->whereBetween('finished_at', $this->instants($since, $until))
            ->selectRaw('course_id, owner_id, DATE(finished_at) as day, COUNT(*) as total, SUM(hours) as hours,
                private_id, CASE WHEN private_id IS NOT NULL THEN finished_at END as private_at')
            ->groupBy('course_id', 'owner_id', 'day', 'private_id', 'private_at')->get();
    }

    private function exams(?Company $company, ?Course $course, bool $byCompany, string $since, string $until): Collection
    {
        $passed = DashboardMetrics::EXAM_COUNTS['passed'];
        // An expired attempt is given back to the learner, so the first attempt is the first one with a result.
        $first = 'NOT EXISTS (SELECT 1 FROM exams earlier WHERE earlier.enrollment_id = exams.enrollment_id AND earlier.id < exams.id
            AND earlier.is_final_exam = 1 AND earlier.deleted_at IS NULL AND ' . self::EXAM_RESULT . ')';
        $results = Exam::query()->final()
            ->joinSub($this->training($company, $course, $byCompany), 'training', 'training.training_id', '=', 'exams.enrollment_id')
            ->whereBetween('exams.submitted_at', $this->instants($since, $until))
            ->whereRaw(self::EXAM_RESULT)
            ->selectRaw("training.course_id, training.owner_id, DATE(exams.submitted_at) as day,
                training.private_id, CASE WHEN training.private_id IS NOT NULL THEN exams.submitted_at END as private_at,
                $passed as is_passed, $first as is_first");

        return DB::query()->fromSub($results, 'results')
            ->selectRaw('course_id, owner_id, day, COUNT(*) as total, SUM(is_passed) as passed,
                SUM(is_first) as first_total, SUM(is_first AND is_passed) as first_passed, private_id, private_at')
            ->groupBy('course_id', 'owner_id', 'day', 'private_id', 'private_at')->get();
    }

    private function approvals(?Company $company, ?Course $course, string $since, string $until): Collection
    {
        return $this->dashboard->requests()
            ->whereIn('status', ['approved', 'rejected'])
            ->whereBetween('validated_at', $this->instants($since, $until))
            ->when($company, fn ($query) => $query->where('company_id', $company->id))
            ->when($course, fn ($query) => $query->where('course_id', $course->id))
            ->toBase()->get(['created_at', 'validated_at'])
            ->map(fn ($request) => [
                'day' => substr($request->validated_at, 0, 10),
                'days' => Carbon::parse($request->created_at)->diffInSeconds($request->validated_at, false) / 86400,
            ]);
    }

    private function renewals(?Company $company, ?Course $course): array
    {
        $counts = $this->inScope($this->dashboard->renewalQuery(null), $company, $course)->toBase()
            ->selectRaw('COUNT(*) as total, COUNT(CASE WHEN ' . DashboardMetrics::VALIDITY_END . ' < ? THEN 1 END) as expired', [today()])
            ->first();

        return ['expired' => (int) $counts->expired, 'expiring_90' => $counts->total - $counts->expired];
    }

    private function trend(Carbon $from, Carbon $to, Collection $deadlines, Collection $completions): Collection
    {
        $month = fn ($row) => substr(data_get($row, 'day'), 0, 7);
        [$deadlines, $completions] = [$deadlines->groupBy($month), $completions->groupBy($month)];
        $months = collect();

        for ($first = $from->copy()->startOfMonth(); $first->lte($to); $first->addMonth()) {
            $key = $first->format('Y-m');
            $onTime = $this->onTimeRate($deadlines->get($key, collect()));
            $months->push([
                'key' => $key,
                'partial' => $from->gt($first) || $to->toDateString() < $first->copy()->endOfMonth()->toDateString(),
                'completions' => (int) $completions->get($key, collect())->sum('total'),
                'on_time_rate' => $onTime['value'],
                'on_time_denominator' => $onTime['denominator'],
            ]);
        }

        return $months;
    }

    /** Row figures keyed by course_id or owner_id, for every key with training assigned now or with figures in the period. */
    private function figures(string $key, Collection $known, Collection $assigned, Collection $deadlines, Collection $completions, Collection $exams, Collection $overdue): Collection
    {
        [$assigned, $deadlines, $completions, $exams, $overdue] = array_map(
            fn (Collection $rows) => $rows->groupBy($key), [$assigned, $deadlines, $completions, $exams, $overdue]
        );

        return $known->pluck($key)->filter()->unique()->flip()->map(function ($index, $id) use ($assigned, $deadlines, $completions, $exams, $overdue) {
            $onTime = $this->onTimeRate($deadlines->get($id, collect()));
            $passRate = $this->passRate($exams->get($id, collect()));

            return [
                'assigned' => (int) $assigned->get($id, collect())->sum('total'),
                'completions' => (int) $completions->get($id, collect())->sum('total'),
                'on_time_rate' => $onTime['value'],
                'on_time_denominator' => $onTime['denominator'],
                'pass_rate' => $passRate['value'],
                'pass_denominator' => $passRate['denominator'],
                'overdue' => $overdue->get($id, collect())->count(),
            ];
        })->filter(fn (array $row) => $row['assigned'] || $row['completions'] || $row['on_time_denominator'] || $row['pass_denominator']);
    }

    private function onTimeRate(Collection $deadlines): array
    {
        $due = $deadlines->where('lapsed', true);

        return $this->rate($due->where('on_time', true)->count(), $due->count());
    }

    private function passRate(Collection $exams): array
    {
        return $this->rate($exams->sum('passed'), $exams->sum('total'));
    }

    private function rate(int|string $numerator, int|string $denominator): array
    {
        return [
            'value' => $denominator > 0 ? round($numerator / $denominator * 100, 1) : null,
            'numerator' => (int) $numerator,
            'denominator' => (int) $denominator,
        ];
    }

    private function hours(Collection $completions): float
    {
        return round((float) $completions->sum('hours'), 2);
    }

    private function approvalDays(Collection $approvals): array
    {
        return [
            'value' => $approvals->isEmpty() ? null : round($approvals->median('days'), 1),
            'denominator' => $approvals->count(),
        ];
    }

    private function instants(string $first, string $last): array
    {
        return ["$first 00:00:00", "$last 23:59:59"];
    }
}
