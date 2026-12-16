<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Company;
use App\Models\CompanyRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\IndividualRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Vinkla\Hashids\Facades\Hashids;

class DashboardMetrics
{
    private const DUE_WITHIN_DAYS = 30;

    private const RENEWAL_WITHIN_DAYS = 90;

    private const REQUEST_COUNTS = [
        'total' => '1 = 1',
        'pending' => "status = 'pending'",
        'approved' => "status = 'approved'",
        'rejected' => "status = 'rejected'",
    ];

    private const ENROLLMENT_COUNTS = [
        'total' => '1 = 1',
        'not_started' => "status = 'not_started'",
        'in_progress' => "status = 'in_progress'",
        'completed' => "status = 'completed'",
        'expired' => "status = 'expired'",
    ];

    public const EXAM_COUNTS = [
        'total' => '1 = 1',
        'passed' => "(passed = 1 OR status = 'passed')",
        'failed' => "status = 'failed'",
        'in_progress' => "status = 'in_progress'",
    ];

    /** SCORM completions never store expired_at, so derive it as LearnerSpaceController does. */
    public const VALIDITY_END = "COALESCE(enrollments.expired_at, CASE WHEN enrollments.duree_validite_formation > 0 THEN
        TIMESTAMP(DATE_ADD(DATE(enrollments.completed_at), INTERVAL enrollments.duree_validite_formation MONTH), '23:59:59') END)";

    public static function link(User $viewer, ?string $permission, string $route, mixed $parameters = []): ?string
    {
        return Route::has($route) && ($permission === null || $viewer->can($permission))
            ? route($route, $parameters)
            : null;
    }

    public function superAdmin(User $viewer): array
    {
        $userCounts = [
            'total' => '1 = 1',
            'admins' => $this->roleCondition('Admin'),
            'learners' => $this->roleCondition('Learner'),
            'active' => "status = 'active'",
            'inactive' => "status <> 'active'",
        ];
        $users = $this->countsByCompany(User::query(), $userCounts);
        $requests = $this->countsByCompany($this->requests(), self::REQUEST_COUNTS);
        $enrollments = $this->countsByCompany(
            Enrollment::query()->selectRaw('SUM(progress_percent) as progress_sum'),
            self::ENROLLMENT_COUNTS
        );
        $enrollmentTotals = $this->sumCounts($enrollments, self::ENROLLMENT_COUNTS);
        $companies = Company::query()->latest()->latest('id')->get();

        return [
            'stats' => [
                'companies' => [
                    'total' => $companies->count(),
                    'active' => $companies->where('status', 'active')->count(),
                    'inactive' => $companies->where('status', '!=', 'active')->count(),
                ],
                'users' => $this->sumCounts($users, $userCounts),
                'requests' => $this->sumCounts($requests, self::REQUEST_COUNTS),
                'individual_requests' => [
                    'pending' => IndividualRequest::query()->where('status', IndividualRequest::STATUS_PENDING)->count(),
                ],
                'enrollments' => $enrollmentTotals + [
                    'average_progress' => $this->ratio($enrollments->sum('progress_sum'), $enrollmentTotals['total']),
                ],
                'courses' => $this->counts(Course::query(), [
                    'total' => '1 = 1',
                    'published' => 'is_published = 1',
                    'draft' => 'is_published = 0',
                    'normal' => "content_type = 'normal' OR content_type IS NULL",
                    'scorm' => "content_type = 'scorm'",
                ]),
                'exams' => $this->counts(Exam::query(), self::EXAM_COUNTS),
                'certificates' => Certificate::query()->count(),
            ],
            'pendingRequests' => $this->pendingRequests($viewer),
            'pendingIndividualRequests' => $this->pendingIndividualRequests($viewer),
            ...$this->deadlines($viewer, 5),
            'monthlyActivity' => $this->monthlyActivity(),
            'companies' => $companies->map(function (Company $company) use ($viewer, $users, $requests, $enrollments) {
                $enrollment = $enrollments->get($company->id);
                $total = (int) ($enrollment->total ?? 0);
                $completed = (int) ($enrollment->completed ?? 0);

                return [
                    'id' => $company->id,
                    'hashid' => $company->hashid,
                    'name' => $company->name,
                    'email' => $company->email,
                    'status' => $company->status,
                    'logo_url' => $this->fileUrl($company->logo),
                    'admins_count' => (int) ($users->get($company->id)->admins ?? 0),
                    'learners_count' => (int) ($users->get($company->id)->learners ?? 0),
                    'pending_requests' => (int) ($requests->get($company->id)->pending ?? 0),
                    'requests_count' => (int) ($requests->get($company->id)->total ?? 0),
                    'enrollments_count' => $total,
                    'completed_enrollments' => $completed,
                    'average_progress' => $this->ratio($enrollment->progress_sum ?? 0, $total),
                    'completion_rate' => $this->ratio($completed * 100, $total),
                    'action_url' => self::link($viewer, 'read company', 'companies.show', $company->hashid),
                ];
            })->values(),
            'recentEnrollments' => $this->recentEnrollments(),
        ];
    }

    public function companyAdmin(User $viewer, Company $company): array
    {
        $inCompany = fn ($query) => $query->where('company_id', $company->id);
        $learners = User::query()->tap($inCompany)->whereRaw($this->roleCondition('Learner'));

        return [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'email' => $company->email,
                'phone' => $company->phone,
                'address' => $company->address,
                'status' => $company->status,
                'logo_url' => $this->fileUrl($company->logo),
            ],
            'stats' => [
                'learners' => $this->counts(clone $learners, [
                    'total' => '1 = 1',
                    'active' => "status = 'active'",
                    'inactive' => "status <> 'active'",
                ]),
                'requests' => $this->counts($this->requests()->tap($inCompany), self::REQUEST_COUNTS),
                'enrollments' => $this->companyEnrollmentStats($company->id),
                'exams' => $this->counts(Exam::query()->whereHas('enrollment', $inCompany), self::EXAM_COUNTS),
                'certificates' => Certificate::query()->whereHas('enrollment', $inCompany)->count(),
            ],
            ...$this->deadlines($viewer, 8, $company->id),
            ...$this->renewals($viewer, $company->id),
            'recentRequests' => $this->recentRequests($viewer, $company->id),
            'recentLearners' => $this->recentLearners($viewer, $learners, $company->id),
        ];
    }

    public function emptyCompanyAdmin(): array
    {
        $zero = fn (array $keys) => array_fill_keys($keys, 0);

        return [
            'company' => null,
            'stats' => [
                'learners' => $zero(['total', 'active', 'inactive']),
                'requests' => $zero(array_keys(self::REQUEST_COUNTS)),
                'enrollments' => $zero([...array_keys(self::ENROLLMENT_COUNTS), 'assigned_courses', 'average_progress']),
                'exams' => $zero(array_keys(self::EXAM_COUNTS)),
                'certificates' => 0,
            ],
            'deadlines' => [],
            'deadlineCounts' => $zero(['overdue', 'due_soon']),
            'renewals' => [],
            'renewalsCount' => 0,
            'recentRequests' => [],
            'recentLearners' => [],
        ];
    }

    private function deadlines(User $viewer, int $limit, ?int $companyId = null): array
    {
        $now = now();
        // One spare day covers request timezones that are ahead of the application timezone.
        $latestEnd = $now->copy()->addDays(self::DUE_WITHIN_DAYS + 1)->toDateString();
        // Any enrollment due within the horizon has at least one approved window ending by then,
        // so this is a superset of the result. deadline() settles extensions and timezones.
        $due = $this->deadlineQuery($companyId)
            ->whereNot(fn ($query) => $this->whereCompleted($query))
            ->where(fn ($query) => $this->whereWindow($query, fn ($window) => $window->where('company_requests.end_date', '<=', $latestEnd)))
            ->get()->toBase()
            ->map(fn (Enrollment $enrollment) => ($deadline = $this->deadline($enrollment, $now))
                ? ['enrollment' => $enrollment] + $deadline
                : null)
            ->filter(fn ($item) => $item && $item['days_left'] <= self::DUE_WITHIN_DAYS)
            ->sortBy([
                fn ($a, $b) => $a['days_left'] <=> $b['days_left'],
                fn ($a, $b) => $a['enrollment']->id <=> $b['enrollment']->id,
            ])
            ->values();
        $overdue = $due->where('days_left', '<', 0)->count();

        $shown = $due->take($limit);
        (new EloquentCollection($shown->pluck('enrollment')->all()))->loadMissing([
            'user:id,first_name,middle_name,last_name,profile_photo_path',
            ...($companyId ? [] : ['company:id,name', 'trainingRequests.company:id,name']),
        ]);

        return [
            'deadlines' => $shown->map(function (array $item) use ($viewer, $companyId) {
                $enrollment = $item['enrollment'];
                // An individual enrollment extended by a company request has no company of its own.
                $company = $companyId ? null
                    : ($enrollment->company ?? $enrollment->activeTrainingRequests()->last()?->company);

                return [
                    'id' => $enrollment->id,
                    'hashid' => $enrollment->hashid,
                    'status' => $enrollment->status,
                    'progress_percent' => (float) $enrollment->progress_percent,
                    'due_date' => $item['due_date'],
                    'days_left' => $item['days_left'],
                    'url' => $this->learnerUrl($viewer, $enrollment->user),
                    'learner' => $this->learner($enrollment->user),
                    'course' => $this->course($enrollment),
                    'company' => $company ? ['id' => $company->id, 'name' => $company->name] : null,
                ];
            })->values(),
            'deadlineCounts' => ['overdue' => $overdue, 'due_soon' => $due->count() - $overdue],
        ];
    }

    /** Training whose deadline counts, completed or not: approved, not closed or withdrawn, learner not removed. */
    public function deadlineQuery(?int $companyId): Builder
    {
        $window = fn ($query) => $query->select([
            'company_requests.id', 'company_requests.company_id', 'company_requests.status', 'company_requests.start_date',
            'company_requests.end_date', 'company_requests.timezone', 'company_requests.validated_at',
        ]);

        return Enrollment::query()
            ->select([
                'id', 'user_id', 'course_id', 'delivery_course_id', 'company_id', 'company_request_id',
                'status', 'progress_percent', 'closed_at',
            ])
            ->with([
                'trainingRequests' => $window,
                'companyRequest' => $window,
                'course:id,title,withdrawn_at',
                'sourceCourse:id,withdrawn_at',
            ])
            ->whereNull('closed_at')
            ->where('is_approved', true)
            ->when($companyId, fn ($query) => $this->whereBelongsToCompany($query, $companyId))
            ->whereHas('user')
            ->whereNotExists(fn ($query) => $query->from('courses')
                ->whereRaw('courses.id IN (enrollments.course_id, enrollments.delivery_course_id)')
                ->whereNotNull('courses.withdrawn_at'));
    }

    /** Has an approved training window matching the condition on company_requests. */
    public function whereWindow(Builder $query, \Closure $condition): void
    {
        $approved = fn ($window) => $condition($window->where('company_requests.status', 'approved'));

        $query->whereHas('trainingRequests', fn ($grant) => $approved($grant)->where('company_request_user.status', 'approved'))
            ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('trainingRequests')->whereHas('companyRequest', $approved));
    }

    /** The last day with access, after every extension. The cutoff is the midnight that follows it. */
    public function deadline(Enrollment $enrollment, Carbon $now): ?array
    {
        $cutoff = $this->trainingCutoff($enrollment, $now);
        if (!$cutoff) {
            return null;
        }
        $dueDate = $cutoff->copy()->subDay()->toDateString();

        return [
            'cutoff' => $cutoff,
            'due_date' => $dueDate,
            'days_left' => $this->daysBetween($now->copy()->setTimezone($cutoff->getTimezone())->toDateString(), $dueDate),
        ];
    }

    private function trainingCutoff(Enrollment $enrollment, Carbon $now): ?Carbon
    {
        $access = $enrollment->companyTrainingAccess($now);

        if ($access['open']) {
            return $access['cutoff'];
        }
        if ($access['upcoming']) {
            return $enrollment->companyTrainingAccess($access['upcoming'])['cutoff'];
        }

        return $enrollment->activeTrainingRequests()->map(fn ($request) => $request->cutoffAt())->filter()->sort()->last();
    }

    private function renewals(User $viewer, int $companyId): array
    {
        $query = $this->renewalQuery($companyId);
        $count = (clone $query)->count();
        $today = now()->toDateString();

        return [
            'renewals' => $query->select('enrollments.*')->selectRaw(self::VALIDITY_END . ' as expires_at')
                ->withCasts(['expires_at' => 'datetime'])
                ->with(['user:id,first_name,middle_name,last_name,profile_photo_path', 'course:id,title'])
                ->orderBy('expires_at')->orderBy('enrollments.id')->limit(5)->get()
                ->map(fn (Enrollment $enrollment) => [
                    'id' => $enrollment->id,
                    'learner' => $this->learner($enrollment->user),
                    'course' => $this->course($enrollment),
                    'expires_on' => $enrollment->expires_at->toDateString(),
                    'days_left' => $this->daysBetween($today, $enrollment->expires_at->toDateString()),
                    'url' => $this->learnerUrl($viewer, $enrollment->user),
                ])->values(),
            'renewalsCount' => $count,
        ];
    }

    /** Completed training that expired or expires soon and was not taken again. */
    public function renewalQuery(?int $companyId): Builder
    {
        return Enrollment::query()
            ->when($companyId, fn ($query) => $this->whereBelongsToCompany($query, $companyId))
            ->where(fn ($query) => $this->whereCompleted($query))
            ->whereRaw(self::VALIDITY_END . ' <= ?', [now()->addDays(self::RENEWAL_WITHIN_DAYS)->endOfDay()])
            ->whereNotExists(fn ($newer) => $newer->from('enrollments as newer')
                ->whereColumn('newer.user_id', 'enrollments.user_id')
                ->whereColumn('newer.course_id', 'enrollments.course_id')
                ->whereColumn('newer.id', '>', 'enrollments.id')
                ->where(fn ($state) => $state->where('newer.status', 'completed')
                    ->orWhere(fn ($active) => $active->whereNull('newer.closed_at')->where('newer.is_approved', true))));
    }

    /** Revisiting slides after a passed exam resets the status, so a passed exam counts on its own. */
    public function whereCompleted(Builder $query): void
    {
        $query->where('enrollments.status', 'completed')
            ->orWhereNotNull('enrollments.completed_at')
            ->orWhereHas('exams', fn ($exam) => $exam->whereRaw(self::EXAM_COUNTS['passed']));
    }

    /**
     * Only current learners of the company, through its own enrollments or ones it was granted.
     * A learner who moved to another company disappears from the previous company's lists.
     */
    public function whereBelongsToCompany(Builder $query, int $companyId): void
    {
        $query->whereHas('user', fn ($user) => $user->where('company_id', $companyId))
            ->where(fn ($owner) => $this->whereTrainedBy($owner, $companyId));
    }

    /** The company is an id, or a column of the surrounding query. Null means any company. */
    public function whereTrainedBy(Builder $query, int|Expression|null $company): void
    {
        $query->when(
            $company === null,
            fn ($owned) => $owned->whereNotNull('enrollments.company_id'),
            fn ($owned) => $owned->where('enrollments.company_id', $company)
        )->orWhereExists(fn ($grant) => $grant->from('company_request_user')
            ->join('company_requests', 'company_requests.id', '=', 'company_request_user.company_request_id')
            ->whereColumn('company_request_user.enrollment_id', 'enrollments.id')
            ->when($company !== null, fn ($owned) => $owned->where('company_requests.company_id', $company))
            ->where('company_requests.status', 'approved')
            ->where('company_request_user.status', 'approved'));
    }

    private function pendingRequests(User $viewer): Collection
    {
        return $this->requestList()
            ->with(['company:id,name,logo', 'course:id,title,content_type'])
            ->where('status', 'pending')
            ->oldest()->oldest('id')->limit(8)->get()
            ->map(fn (CompanyRequest $request) => $this->request($viewer, $request) + [
                'waiting_days' => $this->waitingDays($request->created_at),
                'company' => $request->company ? [
                    'id' => $request->company->id,
                    'name' => $request->company->name,
                    'logo_url' => $this->fileUrl($request->company->logo),
                ] : null,
                'course' => $request->course ? [
                    'id' => $request->course->id,
                    'title' => $request->course->title,
                    'content_type' => $request->course->content_type ?? 'normal',
                ] : null,
            ])->values();
    }

    private function recentRequests(User $viewer, int $companyId): Collection
    {
        return $this->requestList()
            ->with('course:id,title,image')
            ->where('company_id', $companyId)
            ->latest()->latest('id')->limit(6)->get()
            ->map(fn (CompanyRequest $request) => $this->request($viewer, $request) + [
                'status' => $request->status,
                'course' => $request->course ? [
                    'id' => $request->course->id,
                    'title' => $request->course->title,
                    'image_url' => $request->course->image_url,
                ] : null,
            ])->values();
    }

    private function request(User $viewer, CompanyRequest $request): array
    {
        $hashid = Hashids::encode($request->id);

        return [
            'id' => $request->id,
            'hashid' => $hashid,
            'reference' => $request->reference,
            'created_at' => $request->created_at,
            'start_date' => $request->start_date?->toDateString(),
            'end_date' => $request->end_date?->toDateString(),
            'learners_count' => (int) $request->users_count,
            'url' => self::link($viewer, 'read company request', 'company-requests.show', $hashid),
            'requested_by' => $request->requestedBy
                ? ['id' => $request->requestedBy->id, 'name' => $request->requestedBy->name]
                : null,
        ];
    }

    private function pendingIndividualRequests(User $viewer): Collection
    {
        return IndividualRequest::query()
            ->with('user:id,first_name,middle_name,last_name')
            ->withCount('items')
            ->where('status', IndividualRequest::STATUS_PENDING)
            ->orderByRaw('COALESCE(submitted_at, created_at)')->orderBy('id')->limit(5)->get()
            ->map(fn (IndividualRequest $request) => [
                'id' => $request->id,
                'hashid' => Hashids::encode($request->id),
                'reference' => $request->reference,
                'waiting_days' => $this->waitingDays($request->submitted_at ?? $request->created_at),
                'courses_count' => (int) $request->items_count,
                'url' => self::link($viewer, null, 'individual-requests.show', Hashids::encode($request->id)),
                'learner' => $request->user ? ['id' => $request->user->id, 'name' => $request->user->name] : null,
            ])->values();
    }

    private function recentEnrollments(): Collection
    {
        return Enrollment::query()
            ->with([
                'user:id,first_name,middle_name,last_name,profile_photo_path',
                'course:id,title',
                'company:id,name',
            ])
            ->whereHas('company')
            ->whereHas('user')
            ->latest()->latest('id')->limit(4)->get()
            ->map(fn (Enrollment $enrollment) => [
                'id' => $enrollment->id,
                'status' => $enrollment->status,
                'progress_percent' => (float) $enrollment->progress_percent,
                'created_at' => $enrollment->created_at,
                'learner' => $this->learner($enrollment->user),
                'course' => $this->course($enrollment),
                'company' => ['id' => $enrollment->company->id, 'name' => $enrollment->company->name],
            ])->values();
    }

    private function recentLearners(User $viewer, Builder $learners, int $companyId): Collection
    {
        $inCompany = fn ($query) => $query->where('enrollments.company_id', $companyId);

        return $learners
            ->withCount([
                'enrollments' => $inCompany,
                'enrollments as completed_courses' => fn ($query) => $inCompany($query)->where('enrollments.status', 'completed'),
            ])
            ->withAvg(['enrollments as average_progress' => $inCompany], 'progress_percent')
            ->latest()->latest('id')->limit(6)->get()
            ->map(fn (User $learner) => [
                'id' => $learner->id,
                'name' => $learner->name,
                'email' => $learner->email,
                'status' => $learner->status,
                'created_at' => $learner->created_at,
                'photo_url' => $this->photoUrl($learner),
                'enrollments_count' => (int) $learner->enrollments_count,
                'completed_courses' => (int) $learner->completed_courses,
                'average_progress' => round((float) $learner->average_progress, 2),
                'url' => $this->learnerUrl($viewer, $learner),
            ])->values();
    }

    private function monthlyActivity(): Collection
    {
        $first = now()->startOfMonth()->subMonths(5);
        $perMonth = fn (string $column) => Enrollment::query()->toBase()
            ->selectRaw("DATE_FORMAT($column, '%Y-%m') as month, COUNT(*) as total")
            ->where($column, '>=', $first)
            ->groupBy('month')
            ->pluck('total', 'month');
        $enrollments = $perMonth('created_at');
        $completions = $perMonth('completed_at');

        return collect(range(0, 5))->map(function (int $offset) use ($first, $enrollments, $completions) {
            $key = $first->copy()->addMonths($offset)->format('Y-m');

            return [
                'key' => $key,
                'enrollments' => (int) $enrollments->get($key, 0),
                'completions' => (int) $completions->get($key, 0),
            ];
        });
    }

    private function companyEnrollmentStats(int $companyId): array
    {
        $row = $this->selectCounts(Enrollment::query()->where('company_id', $companyId), self::ENROLLMENT_COUNTS)
            ->selectRaw('COUNT(DISTINCT course_id) as assigned_courses, AVG(progress_percent) as average_progress')
            ->toBase()->first();

        return ['average_progress' => round((float) $row->average_progress, 2)] + array_map('intval', (array) $row);
    }

    /** The model has no SoftDeletes trait although the table has deleted_at. */
    public function requests(): Builder
    {
        return CompanyRequest::query()->whereNull('company_requests.deleted_at');
    }

    private function requestList(): Builder
    {
        return $this->requests()
            ->with('requestedBy:id,first_name,middle_name,last_name')
            ->withCount(['users' => fn ($query) => $query->where('company_request_user.status', '<>', 'removed')]);
    }

    private function roleCondition(string $role): string
    {
        return sprintf(
            'users.id IN (SELECT held.model_id FROM model_has_roles held JOIN roles ON roles.id = held.role_id WHERE held.model_type = %s AND roles.name = %s)',
            DB::getPdo()->quote((new User())->getMorphClass()),
            DB::getPdo()->quote($role)
        );
    }

    private function selectCounts(Builder $query, array $conditions): Builder
    {
        foreach ($conditions as $key => $condition) {
            $query->selectRaw("COUNT(CASE WHEN $condition THEN 1 END) as `$key`");
        }

        return $query;
    }

    private function counts(Builder $query, array $conditions): array
    {
        return array_map('intval', (array) $this->selectCounts($query, $conditions)->toBase()->first());
    }

    private function countsByCompany(Builder $query, array $conditions): Collection
    {
        return $this->selectCounts($query->addSelect('company_id'), $conditions)
            ->groupBy('company_id')->toBase()->get()->keyBy('company_id');
    }

    private function sumCounts(Collection $rows, array $conditions): array
    {
        return collect($conditions)->map(fn ($condition, $key) => (int) $rows->sum($key))->all();
    }

    private function ratio(float|int|string $value, int $total): float
    {
        return $total > 0 ? round((float) $value / $total, 2) : 0.0;
    }

    private function daysBetween(string $from, string $to): int
    {
        return (int) Carbon::parse($from, 'UTC')->diffInDays(Carbon::parse($to, 'UTC'), false);
    }

    private function waitingDays(?Carbon $since): int
    {
        return $since ? max(0, $this->daysBetween($since->toDateString(), now()->toDateString())) : 0;
    }

    private function learner(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'photo_url' => $this->photoUrl($user)] : null;
    }

    /** Without an uploaded photo the accessor returns a ui-avatars.com URL that carries the initials. */
    private function photoUrl(User $user): ?string
    {
        return $user->profile_photo_path ? $user->profile_photo_url : null;
    }

    private function learnerUrl(User $viewer, ?User $learner): ?string
    {
        return $learner ? self::link($viewer, 'read learner', 'learners.show', $learner->hashid) : null;
    }

    /** The title comes from the delivered version, the id stays the catalog course. */
    private function course(Enrollment $enrollment): ?array
    {
        return $enrollment->course
            ? ['id' => (int) $enrollment->course_id, 'title' => $enrollment->course->title]
            : null;
    }

    private function fileUrl(?string $path): ?string
    {
        return $path ? asset('storage/' . $path) : null;
    }
}
