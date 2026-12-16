<?php

namespace App\Http\Controllers;

use App\Services\CompanyTraining;
use App\Models\Certificate;
use Illuminate\Validation\ValidationException;

use App\Models\User;
use App\Models\Category;
use App\Models\Enrollment;
use App\Models\CompanyRequest;
use App\Models\SlideProgress;
use App\Models\ChapterProgress;
use App\Models\Company;
use App\Models\Accreditation;
use App\Services\MicrosoftOAuthMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;
use Vinkla\Hashids\Facades\Hashids;

class CompanyRequestController extends Controller
{
    public function decisions(Request $request)
    {
        $user = $request->user();
        $decisions = CompanyRequest::query()
            ->where('requested_by_id', $user->id)
            ->where('company_id', $user->company_id)
            ->whereNull('deleted_at')
            ->whereIn('status', ['approved', 'rejected'])
            ->whereNotNull('validated_at')
            ->orderBy('validated_at')
            ->orderBy('id')
            ->cursorPaginate(20, ['id', 'reference', 'status', 'validated_at']);

        return response()->json([
            'items' => $decisions->items(),
            'cursor' => $decisions->isEmpty() ? null : $decisions->getCursorForItem($decisions->last())->encode(),
        ]);
    }

    public function index()
    {
        $user = auth()->user();

        $query = CompanyRequest::with([
            'company',
            'course',
            'requestedBy',
            'validatedBy',
            'users',
            'accreditations',
        ])->latest();

        if (!$user->can('approve company request')) {
            $query->where('company_id', $user->company_id);
        }

        $companiesQuery = Company::query()
            ->select('id', 'name')
            ->orderBy('name');

        if (!$user->can('approve company request')) {
            $companiesQuery->where('id', $user->company_id);
        }

        return Inertia::render('CompanyRequests/Index', [
            'companyRequests' => $query->get()->map(function ($companyRequest) {
                return [
                    'id' => $companyRequest->id,
                    'hashid' => Hashids::encode($companyRequest->id),
                    'reference' => $companyRequest->reference,
                    'status' => $companyRequest->status,
                    'notes' => $companyRequest->notes,
                    'start_date' => $this->formatDateValue($companyRequest->start_date),
                    'end_date' => $this->formatDateValue($companyRequest->end_date),
                    'duree_validite_formation' => $this->normalizeNullableInteger(
                        $companyRequest->duree_validite_formation
                    ),
                    'certificate_visible_to_learner' => (bool) $companyRequest->certificate_visible_to_learner,

                    'company' => $companyRequest->company ? [
                        'id' => $companyRequest->company->id,
                        'name' => $companyRequest->company->name,
                    ] : null,

                    'course' => $companyRequest->course ? [
                        'id' => $companyRequest->course->id,
                        'title' => $companyRequest->course->title,
                        'image' => $companyRequest->course->image,
                        'image_url' => $companyRequest->course->image_url ?? null,
                    ] : null,

                    'requested_by' => $companyRequest->requestedBy ? [
                        'id' => $companyRequest->requestedBy->id,
                        'name' => $companyRequest->requestedBy->name,
                        'email' => $companyRequest->requestedBy->email,
                    ] : null,

                    'accreditations' => $companyRequest->accreditations
                        ->map(fn ($accreditation) => $this->formatAccreditation($accreditation))
                        ->values(),

                    'learners_count' => $companyRequest->users->count(),
                    'created_at' => $companyRequest->created_at,
                    'validated_at' => $companyRequest->validated_at,
                ];
            }),

            'companies' => $companiesQuery->get()->map(function ($company) {
                return [
                    'id' => $company->id,
                    'name' => $company->name,
                ];
            }),

            'canApprove' => $user->can('approve company request'),
        ]);
    }

    public function create()
    {
        $user = auth()->user();

        if (!$user->company_id) {
            return redirect()
                ->route('company-requests.index')
                ->with('error', __('Your account is not linked to a company.'));
        }

        $categories = $this->getCategoriesWithCourses();

        $learners = User::query()
            ->where('company_id', $user->company_id)
            ->whereHas('roles', function ($query) {
                $query->whereRaw('LOWER(name) = ?', ['learner']);
            })
            ->orderBy('first_name')
            ->orderBy('middle_name')
            ->orderBy('last_name')
            ->get()
            ->map(function ($learner) {
                return [
                    'id' => $learner->id,
                    'name' => $learner->name,
                    'email' => $learner->email,
                    'photo_url' => $learner->profile_photo_url ?? null,
                ];
            });

        return Inertia::render('CompanyRequests/Create', [
            'categories' => $categories,
            'learners' => $learners,
            'accreditations' => $this->getActiveAccreditations(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'accreditation_ids' => ['required', 'array', 'min:1', 'max:2'],
            'accreditation_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('accreditations', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'duree_validite_formation' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'learners' => ['required', 'array', 'min:1'],
            'learners.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'recertification' => ['sometimes', 'boolean'],
        ], [
            'accreditation_ids.required' => __('Please select at least one accreditation.'),
            'accreditation_ids.min' => __('Please select at least one accreditation.'),
            'accreditation_ids.max' => __('You can select a maximum of two accreditations.'),
            'start_date.required' => __('The start date is required.'),
            'end_date.required' => __('The end date is required.'),
            'end_date.after_or_equal' => __('The end date must be on or after the start date.'),
            'duree_validite_formation.integer' => __('The validity duration must be a whole number of months.'),
            'duree_validite_formation.min' => __('The validity duration must be at least 1 month.'),
            'duree_validite_formation.max' => __('The validity duration cannot exceed 1200 months.'),
        ]);

        $user = auth()->user();

        if (!$user->company_id) {
            return back()->with('error', __('Your account is not linked to a company.'));
        }

        $learnerIds = collect($validated['learners'])
            ->map(fn ($learnerId) => (int) $learnerId)
            ->unique()
            ->values()
            ->all();

        $validLearnersCount = User::query()
            ->whereIn('id', $learnerIds)
            ->where('company_id', $user->company_id)
            ->count();

        if ($validLearnersCount !== count($learnerIds)) {
            return back()->withErrors([
                'learners' => __('Some learners are not linked to your company.'),
            ]);
        }

        $companyRequest = DB::transaction(function () use ($validated, $user, $learnerIds) {
            $companyRequest = CompanyRequest::create([
                'company_id' => $user->company_id,
                'course_id' => (int) $validated['course_id'],
                'reference' => 'REQ-' . now()->format('YmdHis') . '-' . strtoupper(str()->random(5)),
                'status' => 'pending',
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'duree_validite_formation' => $this->normalizeNullableInteger(
                    $validated['duree_validite_formation'] ?? null
                ),
                'certificate_visible_to_learner' => true,
                'requested_by_id' => $user->id,
                'notes' => $validated['notes'] ?? null,
                'recertification' => (bool) ($validated['recertification'] ?? false),
            ]);

            $companyRequest->accreditations()->sync(
                collect($validated['accreditation_ids'])
                    ->map(fn ($accreditationId) => (int) $accreditationId)
                    ->unique()
                    ->values()
                    ->all()
            );

            $pivotData = collect($learnerIds)->mapWithKeys(function ($learnerId) {
                return [
                    $learnerId => [
                        'status' => 'pending',
                    ],
                ];
            })->toArray();

            $companyRequest->users()->sync($pivotData);

            return $companyRequest;
        });

        $this->sendCompanyRequestCreatedEmail($companyRequest);

        return redirect()
            ->route('company-requests.index')
            ->with('success', __('Request sent successfully.'));
    }

    public function show($hashid)
    {
        $id = Hashids::decode($hashid)[0] ?? null;

        if (!$id) {
            abort(404);
        }

        $user = auth()->user();

        $companyRequest = CompanyRequest::with([
            'company',
            'course.category',
            'requestedBy',
            'validatedBy',
            'users',
            'accreditations',
        ])->findOrFail($id);

        if (!$user->can('approve company request') && $companyRequest->company_id !== $user->company_id) {
            abort(403);
        }

        $canApprove = $user->hasRole('Super-admin') && $user->can('approve company request');
        $companyRequest->timezone ??= $companyRequest->status === 'pending'
            ? ($companyRequest->company?->timezone ?? config('app.timezone'))
            : config('app.timezone');
        $enrollments = Enrollment::query()->with(['course', 'certificates', 'trainingRequests', 'individualRequestCourse'])
            ->where('course_id', $companyRequest->course_id)
            ->whereIn('user_id', $companyRequest->users->modelKeys())->latest('id')->get();
        $replacementLearners = $canApprove && $companyRequest->status === 'approved'
            ? User::role('Learner')->where('company_id', $companyRequest->company_id)
                ->whereNotIn('id', $companyRequest->users->where('pivot.status', 'approved')->modelKeys())
                ->orderBy('first_name')->orderBy('middle_name')->orderBy('last_name')
                ->get(['id', 'first_name', 'middle_name', 'last_name'])
                ->map(fn (User $learner) => ['id' => $learner->id, 'name' => $learner->name])
            : [];

        return Inertia::render('CompanyRequests/Show', [
            'companyRequest' => [
                'id' => $companyRequest->id,
                'hashid' => Hashids::encode($companyRequest->id),
                'reference' => $companyRequest->reference,
                'status' => $companyRequest->status,
                'notes' => $companyRequest->notes,
                'start_date' => $this->formatDateValue($companyRequest->start_date),
                'end_date' => $this->formatDateValue($companyRequest->end_date),
                'timezone' => $companyRequest->timezone,
                'window_ended' => $companyRequest->cutoffAt()?->lte(now()) ?? false,
                'recertification' => $companyRequest->recertification,
                'replacement_learners' => $replacementLearners,
                'training_events' => DB::table('training_events')
                    ->where('subject_type', $companyRequest->getMorphClass())
                    ->where('subject_id', $companyRequest->id)->latest('id')
                    ->get(['id', 'action', 'reason', 'details', 'created_at'])
                    ->map(function ($event) {
                        $event->details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);

                        return $event;
                    }),
                'duree_validite_formation' => $this->normalizeNullableInteger(
                    $companyRequest->duree_validite_formation
                ),
                'certificate_visible_to_learner' => (bool) $companyRequest->certificate_visible_to_learner,
                'created_at' => $companyRequest->created_at,
                'validated_at' => $companyRequest->validated_at,

                'company' => $companyRequest->company ? [
                    'id' => $companyRequest->company->id,
                    'name' => $companyRequest->company->name,
                    'email' => $companyRequest->company->email,
                ] : null,

                'course' => $companyRequest->course ? [
                    'id' => $companyRequest->course->id,
                    'title' => $companyRequest->course->title,
                    'description' => $companyRequest->course->description,
                    'image' => $companyRequest->course->image,
                    'image_url' => $companyRequest->course->image_url ?? null,
                    'category_id' => $companyRequest->course->category_id,
                    'category' => $companyRequest->course->category?->name,
                ] : null,

                'requested_by' => $companyRequest->requestedBy ? [
                    'id' => $companyRequest->requestedBy->id,
                    'name' => $companyRequest->requestedBy->name,
                    'email' => $companyRequest->requestedBy->email,
                ] : null,

                'validated_by' => $companyRequest->validatedBy ? [
                    'id' => $companyRequest->validatedBy->id,
                    'name' => $companyRequest->validatedBy->name,
                    'email' => $companyRequest->validatedBy->email,
                ] : null,

                'accreditations' => $companyRequest->accreditations
                    ->map(fn ($accreditation) => $this->formatAccreditation($accreditation))
                    ->values(),

                'learners' => $companyRequest->users->map(function ($learner) use ($companyRequest, $enrollments, $canApprove) {
                    $enrollment = $enrollments->find($learner->pivot->enrollment_id);
                    $unfinished = $canApprove && $companyRequest->recertification && $companyRequest->status === 'pending'
                        ? $enrollments->where('user_id', $learner->id)->first(fn ($record) => $record->is_approved && !$record->closed_at && !$record->certificationCompletedAt())
                        : null;

                    return [
                        'id' => $learner->id,
                        'name' => $learner->name,
                        'email' => $learner->email,
                        'photo_url' => $learner->profile_photo_url ?? null,
                        'status' => $learner->pivot->status,
                        'completion_status' => $enrollment ? $companyRequest->completionStatus($enrollment) : null,
                        'certificates' => $enrollment?->certificates->map->only(['hashid', 'name', 'status', 'course_version', 'revocation_reason']),
                        'unfinished_enrollment' => $unfinished ? [
                            'hashid' => $unfinished->hashid,
                            'periods' => $unfinished->activeTrainingRequests()->map(fn ($grant) => [
                                'reference' => $grant->reference,
                                'start' => $grant->start_date?->toDateString(),
                                'end' => $grant->end_date?->toDateString(),
                            ])->values(),
                            'individual_period' => $unfinished->individualRequestCourse ? [
                                'start' => $unfinished->individualRequestCourse->start_date?->toDateString(),
                                'end' => $unfinished->individualRequestCourse->end_date?->toDateString(),
                            ] : null,
                        ] : null,
                    ];
                })->values(),
            ],

            'canApprove' => $canApprove,
        ]);
    }

    public function edit($hashid)
    {
        $id = Hashids::decode($hashid)[0] ?? null;

        if (!$id) {
            abort(404);
        }

        $user = auth()->user();

        $companyRequest = CompanyRequest::with([
            'company',
            'course.category',
            'requestedBy',
            'validatedBy',
            'users',
            'accreditations',
        ])->findOrFail($id);

        $isSuperAdmin = $user->can('approve company request');

        if (!$isSuperAdmin && (int) $companyRequest->company_id !== (int) $user->company_id) {
            abort(403);
        }

        if (!$isSuperAdmin && $companyRequest->status !== 'pending') {
            return redirect()
                ->route('company-requests.show', [
                    'hashid' => Hashids::encode($companyRequest->id),
                ])
                ->with('error', __('You can no longer edit this request after approval.'));
        }

        $categories = $this->getCategoriesWithCourses();

        $attachedLearnerIds = $companyRequest->users
            ->pluck('id')
            ->map(fn ($learnerId) => (int) $learnerId)
            ->values()
            ->all();

        $learners = User::query()
            ->where('company_id', $companyRequest->company_id)
            ->whereHas('roles', function ($query) {
                $query->whereRaw('LOWER(name) = ?', ['learner']);
            })
            ->orderBy('first_name')
            ->orderBy('middle_name')
            ->orderBy('last_name')
            ->get()
            ->map(function ($learner) use ($companyRequest, $attachedLearnerIds) {
                $attachedToRequest = in_array(
                    (int) $learner->id,
                    $attachedLearnerIds,
                    true
                );

                return [
                    'id' => $learner->id,
                    'name' => $learner->name,
                    'email' => $learner->email,
                    'photo_url' => $learner->profile_photo_url ?? null,
                    'attached_to_request' => $attachedToRequest,
                    'started_course' => $attachedToRequest
                        ? $this->learnerStartedCourse(
                            (int) $learner->id,
                            (int) $companyRequest->course_id,
                            (int) $companyRequest->id
                        )
                        : false,
                ];
            })
            ->values();

        return Inertia::render('CompanyRequests/Edit', [
            'companyRequest' => [
                'id' => $companyRequest->id,
                'hashid' => Hashids::encode($companyRequest->id),
                'reference' => $companyRequest->reference,
                'status' => $companyRequest->status,
                'notes' => $companyRequest->notes,
                'course_id' => $companyRequest->course_id,
                'company_id' => $companyRequest->company_id,
                'start_date' => $this->formatDateValue($companyRequest->start_date),
                'end_date' => $this->formatDateValue($companyRequest->end_date),
                'duree_validite_formation' => $this->normalizeNullableInteger(
                    $companyRequest->duree_validite_formation
                ),
                'certificate_visible_to_learner' => (bool) $companyRequest->certificate_visible_to_learner,
                'accreditation_ids' => $companyRequest->accreditations
                    ->pluck('id')
                    ->map(fn ($accreditationId) => (int) $accreditationId)
                    ->values(),
                'accreditations' => $companyRequest->accreditations
                    ->map(fn ($accreditation) => $this->formatAccreditation($accreditation))
                    ->values(),

                'company' => $companyRequest->company ? [
                    'id' => $companyRequest->company->id,
                    'name' => $companyRequest->company->name,
                ] : null,

                'course' => $companyRequest->course ? [
                    'id' => $companyRequest->course->id,
                    'title' => $companyRequest->course->title,
                    'category_id' => $companyRequest->course->category_id,
                    'category' => $companyRequest->course->category?->name,
                ] : null,

                'learners' => $companyRequest->users
                    ->map(function ($learner) use ($companyRequest) {
                        return [
                            'id' => $learner->id,
                            'name' => $learner->name,
                            'email' => $learner->email,
                            'photo_url' => $learner->profile_photo_url ?? null,
                            'status' => $learner->pivot->status,
                            'attached_to_request' => true,
                            'started_course' => $this->learnerStartedCourse(
                                (int) $learner->id,
                                (int) $companyRequest->course_id,
                                (int) $companyRequest->id
                            ),
                        ];
                    })
                    ->values(),
            ],

            'categories' => $categories,
            'learners' => $learners,
            'accreditations' => $this->getAccreditationsForRequest($companyRequest),
            'canApprove' => $isSuperAdmin,
            'canChangeCourse' => $companyRequest->status !== 'approved',
            'canChangeLearners' => $companyRequest->status !== 'approved'
                && ($isSuperAdmin || $companyRequest->status === 'pending'),
            'canChangeDetails' => $companyRequest->status !== 'approved',
        ]);
    }

    public function update(Request $request, $hashid)
    {
        $id = Hashids::decode($hashid)[0] ?? null;

        if (!$id) {
            abort(404);
        }

        $user = auth()->user();

        $companyRequest = CompanyRequest::with([
            'users',
            'course',
            'accreditations',
        ])->findOrFail($id);

        $isSuperAdmin = $user->can('approve company request');
        $isApproved = $companyRequest->status === 'approved';

        if (!$isSuperAdmin && (int) $companyRequest->company_id !== (int) $user->company_id) {
            abort(403);
        }

        if (!$isSuperAdmin && $companyRequest->status !== 'pending') {
            return back()->withErrors([
                'message' => __('You can no longer edit this request after approval.'),
            ]);
        }

        $rules = [
            'notes' => ['nullable', 'string', 'max:2000'],
        ];

        if ($isApproved) {
            $rules['course_id'] = ['nullable', 'integer', 'exists:courses,id'];
            $rules['learners'] = ['nullable', 'array'];
            $rules['learners.*'] = ['required', 'integer', 'distinct', 'exists:users,id'];
            $rules['accreditation_ids'] = ['nullable', 'array', 'min:1', 'max:2'];
            $rules['accreditation_ids.*'] = ['required', 'integer', 'distinct', 'exists:accreditations,id'];
            $rules['start_date'] = ['nullable', 'date'];
            $rules['end_date'] = ['nullable', 'date', 'after_or_equal:start_date'];
            $rules['duree_validite_formation'] = ['nullable', 'integer', 'min:1', 'max:1200'];
            $rules['certificate_visible_to_learner'] = ['nullable', 'boolean'];
        } else {
            $rules['course_id'] = ['required', 'integer', 'exists:courses,id'];
            $rules['learners'] = ['required', 'array', 'min:1'];
            $rules['learners.*'] = ['required', 'integer', 'distinct', 'exists:users,id'];
            $rules['accreditation_ids'] = ['required', 'array', 'min:1', 'max:2'];
            $rules['accreditation_ids.*'] = [
                'required',
                'integer',
                'distinct',
                Rule::exists('accreditations', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)),
            ];
            $rules['start_date'] = ['required', 'date'];
            $rules['end_date'] = ['required', 'date', 'after_or_equal:start_date'];
            $rules['duree_validite_formation'] = ['nullable', 'integer', 'min:1', 'max:1200'];
        }

        $validated = $request->validate($rules, [
            'accreditation_ids.required' => __('Please select at least one accreditation.'),
            'start_date.required' => __('The start date is required.'),
            'end_date.required' => __('The end date is required.'),
            'end_date.after_or_equal' => __('The end date must be on or after the start date.'),
            'duree_validite_formation.integer' => __('The validity duration must be a whole number of months.'),
            'duree_validite_formation.min' => __('The validity duration must be at least 1 month.'),
            'duree_validite_formation.max' => __('The validity duration cannot exceed 1200 months.'),
        ]);

        $oldLearnerIds = $companyRequest->users
            ->pluck('id')
            ->map(fn ($learnerId) => (int) $learnerId)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $oldAccreditationIds = $companyRequest->accreditations
            ->pluck('id')
            ->map(fn ($accreditationId) => (int) $accreditationId)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($isApproved) {
            $submittedCourseId = (int) $request->input(
                'course_id',
                $companyRequest->course_id
            );

            $submittedLearnerIds = collect(
                $request->input('learners', $oldLearnerIds)
            )
                ->map(fn ($learnerId) => (int) $learnerId)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $submittedAccreditationIds = collect(
                $request->input('accreditation_ids', $oldAccreditationIds)
            )
                ->map(fn ($accreditationId) => (int) $accreditationId)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $oldStartDate = $this->formatDateValue($companyRequest->start_date);
            $oldEndDate = $this->formatDateValue($companyRequest->end_date);
            $submittedStartDate = $this->formatDateValue(
                $request->input('start_date', $oldStartDate)
            );
            $submittedEndDate = $this->formatDateValue(
                $request->input('end_date', $oldEndDate)
            );

            $oldValidityDuration = $this->normalizeNullableInteger(
                $companyRequest->duree_validite_formation
            );

            $oldCertificateVisibility = (bool) $companyRequest->certificate_visible_to_learner;
            $submittedCertificateVisibility = $request->has('certificate_visible_to_learner')
                ? $request->boolean('certificate_visible_to_learner')
                : $oldCertificateVisibility;

            $submittedValidityDuration = $this->normalizeNullableInteger(
                $request->input(
                    'duree_validite_formation',
                    $oldValidityDuration
                )
            );

            if ($submittedCourseId !== (int) $companyRequest->course_id) {
                return back()
                    ->withErrors([
                        'course_id' => __('The course cannot be changed after approval.'),
                    ])
                    ->withInput();
            }

            if ($submittedLearnerIds !== $oldLearnerIds) {
                return back()
                    ->withErrors([
                        'learners' => __('Learners cannot be added or removed after approval.'),
                    ])
                    ->withInput();
            }

            if ($submittedAccreditationIds !== $oldAccreditationIds) {
                return back()
                    ->withErrors([
                        'accreditation_ids' => __('Accreditations cannot be changed after approval.'),
                    ])
                    ->withInput();
            }

            if ($submittedStartDate !== $oldStartDate || $submittedEndDate !== $oldEndDate) {
                return back()
                    ->withErrors([
                        'start_date' => __('The training period cannot be changed after approval.'),
                    ])
                    ->withInput();
            }

            if ($submittedValidityDuration !== $oldValidityDuration) {
                return back()
                    ->withErrors([
                        'duree_validite_formation' => __('The validity duration cannot be changed after approval.'),
                    ])
                    ->withInput();
            }

            if ($submittedCertificateVisibility !== $oldCertificateVisibility) {
                return back()
                    ->withErrors([
                        'certificate_visible_to_learner' => __('Certificate visibility cannot be changed after approval.'),
                    ])
                    ->withInput();
            }

            $companyRequest->update([
                'notes' => $validated['notes'] ?? $companyRequest->notes,
            ]);

            $companyRequest->refresh();
            $this->sendCompanyRequestUpdatedEmail($companyRequest);

            return redirect()
                ->route('company-requests.show', [
                    'hashid' => Hashids::encode($companyRequest->id),
                ])
                ->with('success', __('Request notes updated successfully.'));
        }

        $newLearnerIds = collect($validated['learners'])
            ->map(fn ($learnerId) => (int) $learnerId)
            ->unique()
            ->values()
            ->all();

        $newAccreditationIds = collect($validated['accreditation_ids'])
            ->map(fn ($accreditationId) => (int) $accreditationId)
            ->unique()
            ->values()
            ->all();

        $validLearnersCount = User::query()
            ->whereIn('id', $newLearnerIds)
            ->where('company_id', $companyRequest->company_id)
            ->count();

        if ($validLearnersCount !== count($newLearnerIds)) {
            return back()->withErrors([
                'learners' => __('Some learners are not linked to this company.'),
            ]);
        }

        $originalCourseId = (int) $companyRequest->course_id;
        $removedLearnerIds = array_values(
            array_diff($oldLearnerIds, $newLearnerIds)
        );

        try {
            DB::transaction(function () use (
                $companyRequest,
                $validated,
                $newLearnerIds,
                $newAccreditationIds,
                $removedLearnerIds,
                $originalCourseId
            ) {
                $currentStatus = CompanyRequest::query()->lockForUpdate()->findOrFail($companyRequest->id)->status;
                if ($currentStatus !== $companyRequest->status) {
                    throw new \RuntimeException(__('The training request changed. Reload it before making edits.'));
                }
                foreach ($removedLearnerIds as $removedLearnerId) {
                    if ($this->learnerStartedCourse(
                        (int) $removedLearnerId,
                        $originalCourseId,
                        (int) $companyRequest->id
                    )) {
                        throw new \RuntimeException(
                            'Impossible de retirer un learner qui a déjà commencé ce cours dans cette demande.'
                        );
                    }
                }

                $companyRequest->update([
                    'course_id' => (int) $validated['course_id'],
                    'start_date' => $validated['start_date'],
                    'end_date' => $validated['end_date'],
                    'duree_validite_formation' => $this->normalizeNullableInteger(
                        $validated['duree_validite_formation'] ?? null
                    ),
                    'certificate_visible_to_learner' => true,
                    'notes' => $validated['notes'] ?? $companyRequest->notes,
                ]);

                $companyRequest->accreditations()->sync($newAccreditationIds);

                $pivotStatus = $companyRequest->status === 'rejected'
                    ? 'pending'
                    : $companyRequest->status;

                $pivotData = collect($newLearnerIds)
                    ->mapWithKeys(function ($learnerId) use ($pivotStatus) {
                        return [
                            $learnerId => [
                                'status' => $pivotStatus,
                            ],
                        ];
                    })
                    ->toArray();

                $companyRequest->users()->sync($pivotData);
            });
        } catch (Throwable $exception) {
            return back()
                ->withErrors([
                    'message' => $exception->getMessage(),
                ])
                ->withInput();
        }

        $companyRequest->refresh();
        $this->sendCompanyRequestUpdatedEmail($companyRequest);

        return redirect()
            ->route('company-requests.show', [
                'hashid' => Hashids::encode($companyRequest->id),
            ])
            ->with('success', __('Request updated successfully.'));
    }

    public function approve(Request $request, $hashid, CompanyTraining $training)
    {
        abort_unless($request->user()->hasRole('Super-admin'), 403);
        $validated = $request->validate([
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required_with:end_date', 'nullable', 'string', 'max:2000'],
        ]);
        $id = Hashids::decode($hashid)[0] ?? null;

        if (!$id) {
            abort(404);
        }

        $companyRequest = CompanyRequest::with([
            'users',
            'course.category',
            'company',
            'requestedBy',
            'validatedBy',
            'accreditations',
        ])->findOrFail($id);

        if ($companyRequest->status === 'approved') {
            return redirect()->route('company-requests.show', $hashid);
        }

        if ($companyRequest->status !== 'pending') {
            return back()->withErrors([
                'message' => __('This request has already been processed.'),
            ]);
        }

        if ($companyRequest->accreditations->isEmpty()) {
            return back()->withErrors([
                'message' => __('The request must include at least one accreditation before approval.'),
            ]);
        }

        if (!$companyRequest->start_date || !$companyRequest->end_date) {
            return back()->withErrors([
                'message' => __('The training period must be set before approval.'),
            ]);
        }

        $approved = DB::transaction(function () use ($id, $validated, $training) {
            $companyRequest = CompanyRequest::with(['company', 'users'])->lockForUpdate()->findOrFail($id);
            if ($companyRequest->status === 'approved') {
                return false;
            }
            abort_unless($companyRequest->status === 'pending', 409);

            $course = $companyRequest->course()->lockForUpdate()->firstOrFail();
            if (!$course->is_published || $course->withdrawn_at) {
                throw ValidationException::withMessages(['course_id' => __('This course is unavailable for approval.')]);
            }

            $companyRequest->timezone = $companyRequest->company->timezone ?? config('app.timezone');
            if (!empty($validated['end_date'])) {
                $training->changeDeadline($companyRequest, $validated['end_date'], $validated['reason']);
            }
            if ($companyRequest->cutoffAt()->lte(now())) {
                throw ValidationException::withMessages(['end_date' => __('Enter a new end date and the reason for changing it.')]);
            }

            foreach ($companyRequest->users->sortBy('id') as $learner) {
                $training->assign($companyRequest, $learner);
            }

            $companyRequest->fill([
                'status' => 'approved',
                'certificate_visible_to_learner' => true,
                'validated_by_id' => auth()->id(),
                'validated_at' => now(),
            ])->save();

            $training->synchronizeAttempts($companyRequest, false);

            return true;
        }, 3);

        if (!$approved) {
            return redirect()->route('company-requests.show', $hashid);
        }
        $companyRequest->refresh();
        $companyRequest->load([
            'company',
            'course.category',
            'requestedBy',
            'validatedBy',
            'users',
            'accreditations',
        ]);

        $this->sendCompanyRequestApprovedEmail($companyRequest);
        $this->sendLearnerCourseAssignedEmails($companyRequest);

        return redirect()
            ->route('company-requests.show', [
                'hashid' => Hashids::encode($companyRequest->id),
            ])
            ->with(
                'success',
                'Demande approuvée, entreprise et learners notifiés par email.'
            );
    }

    public function extend(Request $request, string $hashid, CompanyTraining $training)
    {
        $validated = $request->validate([
            'end_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($hashid, $validated, $training) {
            $trainingRequest = $this->lockApprovedRequest($hashid);
            $training->synchronizeAttempts($trainingRequest, true);
            $training->changeDeadline($trainingRequest, $validated['end_date'], $validated['reason']);
            $training->synchronizeAttempts($trainingRequest, false);
        }, 3);

        return back()->with('success', __('Training deadline extended.'));
    }

    public function removeLearner(Request $request, string $hashid, int $learner, CompanyTraining $training)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        DB::transaction(function () use ($hashid, $learner, $validated, $training) {
            $trainingRequest = $this->lockApprovedRequest($hashid);
            $member = $trainingRequest->users()->whereKey($learner)->firstOrFail();
            abort_unless($member->pivot->status === 'approved', 409);

            $training->synchronizeAttempts($trainingRequest, true);
            $trainingRequest->users()->updateExistingPivot($learner, ['status' => 'removed']);
            $training->synchronizeAttempts($trainingRequest, false);
            CompanyTraining::record($trainingRequest, 'learner_removed', $validated['reason'], [
                'learner_id' => $learner, 'enrollment_id' => $member->pivot->enrollment_id,
            ]);
        }, 3);

        return back()->with('success', __('Learner removed from this training request.'));
    }

    public function approveReplacement(Request $request, string $hashid, CompanyTraining $training)
    {
        $validated = $request->validate(['learner_id' => ['required', 'integer']]);

        DB::transaction(function () use ($hashid, $validated, $training) {
            $trainingRequest = $this->lockApprovedRequest($hashid);
            $course = $trainingRequest->course()->lockForUpdate()->firstOrFail();
            if ($trainingRequest->cutoffAt()->lte(now()) || !$course->is_published || $course->withdrawn_at) {
                throw ValidationException::withMessages(['learner_id' => __('The training window and course must be available before approving a replacement.')]);
            }

            $learner = User::role('Learner')->where('company_id', $trainingRequest->company_id)->findOrFail($validated['learner_id']);
            if ($trainingRequest->users()->whereKey($learner->id)->wherePivot('status', 'approved')->exists()) {
                return;
            }

            $enrollment = $training->assign($trainingRequest, $learner);
            $training->synchronizeAttempts($trainingRequest, false);
            CompanyTraining::record($trainingRequest, 'replacement_approved', null, [
                'learner_id' => $learner->id, 'enrollment_id' => $enrollment->id,
            ]);
        }, 3);

        return back()->with('success', __('Replacement learner approved.'));
    }

    public function closeEnrollment(Request $request, string $hashid, string $enrollment)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        DB::transaction(function () use ($hashid, $enrollment, $validated) {
            $trainingRequest = CompanyRequest::query()->lockForUpdate()->findOrFail(Hashids::decode($hashid)[0] ?? null);
            abort_unless($trainingRequest->status === 'pending' && $trainingRequest->recertification, 409);
            $record = Enrollment::query()->whereKey(Enrollment::decodeHashid($enrollment))
                ->where('course_id', $trainingRequest->course_id)
                ->whereIn('user_id', $trainingRequest->users()->select('users.id'))
                ->lockForUpdate()->firstOrFail();
            abort_if($record->closed_at || $record->certificationCompletedAt(), 409);

            $record->forceFill(['closed_at' => now()])->save();
            foreach ($record->exams()->inProgress()->get() as $exam) {
                $exam->setRelation('enrollment', $record);
                CompanyTraining::expireAttempt($exam);
            }
            CompanyTraining::record($record, 'enrollment_closed', $validated['reason']);
        }, 3);

        return back()->with('success', __('Unfinished enrollment closed.'));
    }

    public function revokeCertificate(Request $request, string $hashid, string $certificate)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        DB::transaction(function () use ($hashid, $certificate, $validated) {
            $trainingRequest = $this->lockApprovedRequest($hashid);
            $enrollments = $trainingRequest->users()->pluck('company_request_user.enrollment_id')->filter();
            $record = Certificate::query()->whereIn('enrollment_id', $enrollments)
                ->lockForUpdate()->findOrFail(Hashids::decode($certificate)[0] ?? null);

            if (!$record->revoked_at) {
                $record->forceFill(['revoked_at' => now(), 'revocation_reason' => $validated['reason']])->save();
                CompanyTraining::record($record, 'certificate_revoked', $validated['reason']);
            }
        }, 3);

        return back()->with('success', __('Certificate revoked.'));
    }

    private function lockApprovedRequest(string $hashid): CompanyRequest
    {
        $trainingRequest = CompanyRequest::query()->lockForUpdate()->findOrFail(Hashids::decode($hashid)[0] ?? null);
        abort_unless($trainingRequest->status === 'approved', 409);

        return $trainingRequest;
    }

    public function reject(Request $request, $hashid)
    {
        abort_unless($request->user()->hasRole('Super-admin'), 403);
        $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $id = Hashids::decode($hashid)[0] ?? null;

        if (!$id) {
            abort(404);
        }

        $companyRequest = CompanyRequest::with([
            'users',
            'course.category',
            'company',
            'requestedBy',
            'validatedBy',
            'accreditations',
        ])->findOrFail($id);

        if ($companyRequest->status !== 'pending') {
            return back()->withErrors([
                'message' => __('This request has already been processed.'),
            ]);
        }

        DB::transaction(function () use ($companyRequest, $request) {
            $companyRequest = CompanyRequest::with('users')->lockForUpdate()->findOrFail($companyRequest->id);
            abort_unless($companyRequest->status === 'pending', 409);

            foreach ($companyRequest->users as $learner) {
                $companyRequest->users()->updateExistingPivot($learner->id, [
                    'status' => 'rejected',
                ]);
            }

            $companyRequest->update([
                'status' => 'rejected',
                'validated_by_id' => auth()->id(),
                'validated_at' => now(),
                'notes' => $request->notes ?: $companyRequest->notes,
            ]);
        });

        /*
        |--------------------------------------------------------------------------
        | Inform the company after successful rejection
        |--------------------------------------------------------------------------
        |
        | Learners are not emailed when the request is rejected because no course
        | enrollment is activated for them.
        |
        */
        $companyRequest->refresh();
        $companyRequest->load([
            'company',
            'course.category',
            'requestedBy',
            'validatedBy',
            'users',
            'accreditations',
        ]);

        $this->sendCompanyRequestRejectedEmail($companyRequest);

        return redirect()
            ->route('company-requests.show', [
                'hashid' => Hashids::encode($companyRequest->id),
            ])
            ->with(
                'success',
                'Demande refusée et entreprise notifiée par email.'
            );
    }

    /**
     * Notify the parent company when a new company request is created.
     *
     * Destination: COMPANY_REQUEST_PARENT_EMAIL from .env.
     */
    private function sendCompanyRequestCreatedEmail(CompanyRequest $companyRequest): void
    {
        $recipientEmail = config('services.company_requests.parent_email');

        if (!$recipientEmail) {
            Log::warning(
                'Company request creation email skipped because COMPANY_REQUEST_PARENT_EMAIL is not configured.',
                [
                    'company_request_id' => $companyRequest->id,
                    'reference' => $companyRequest->reference,
                ]
            );

            return;
        }

        try {
            $companyRequest->load([
                'company',
                'course.category',
                'requestedBy',
                'users',
                'accreditations',
            ]);

            app(MicrosoftOAuthMailer::class)->sendCompanyRequestCreated(
                $companyRequest,
                $recipientEmail
            );
        } catch (Throwable $exception) {
            Log::error(
                'Unable to send company request creation email.',
                [
                    'company_request_id' => $companyRequest->id,
                    'reference' => $companyRequest->reference,
                    'recipient' => $recipientEmail,
                    'error' => $exception->getMessage(),
                ]
            );
        }
    }

    /**
     * Notify the parent company when an existing company request is updated.
     *
     * Destination: COMPANY_REQUEST_PARENT_EMAIL from .env.
     */
    private function sendCompanyRequestUpdatedEmail(CompanyRequest $companyRequest): void
    {
        $recipientEmail = config('services.company_requests.parent_email');

        if (!$recipientEmail) {
            Log::warning(
                'Company request update email skipped because COMPANY_REQUEST_PARENT_EMAIL is not configured.',
                [
                    'company_request_id' => $companyRequest->id,
                    'reference' => $companyRequest->reference,
                ]
            );

            return;
        }

        try {
            $companyRequest->load([
                'company',
                'course.category',
                'requestedBy',
                'users',
                'accreditations',
            ]);

            app(MicrosoftOAuthMailer::class)->sendCompanyRequestUpdated(
                $companyRequest,
                $recipientEmail
            );
        } catch (Throwable $exception) {
            Log::error(
                'Unable to send company request update email.',
                [
                    'company_request_id' => $companyRequest->id,
                    'reference' => $companyRequest->reference,
                    'recipient' => $recipientEmail,
                    'error' => $exception->getMessage(),
                ]
            );
        }
    }

    /**
     * Notify the company that its request has been approved.
     *
     * Destination: companies.email.
     */
    private function sendCompanyRequestApprovedEmail(CompanyRequest $companyRequest): void
    {
        $recipientEmail = $companyRequest->company?->email;

        if (!$recipientEmail) {
            Log::warning(
                'Approved company request email skipped because the company has no email address.',
                [
                    'company_request_id' => $companyRequest->id,
                    'company_id' => $companyRequest->company_id,
                    'reference' => $companyRequest->reference,
                ]
            );

            return;
        }

        try {
            app(MicrosoftOAuthMailer::class)->sendCompanyRequestApproved(
                $companyRequest,
                $recipientEmail
            );
        } catch (Throwable $exception) {
            Log::error(
                'Unable to send company request approved email.',
                [
                    'company_request_id' => $companyRequest->id,
                    'reference' => $companyRequest->reference,
                    'recipient' => $recipientEmail,
                    'error' => $exception->getMessage(),
                ]
            );
        }
    }

    /**
     * Notify the company that its request has been rejected.
     *
     * Destination: companies.email.
     */
    private function sendCompanyRequestRejectedEmail(CompanyRequest $companyRequest): void
    {
        $recipientEmail = $companyRequest->company?->email;

        if (!$recipientEmail) {
            Log::warning(
                'Rejected company request email skipped because the company has no email address.',
                [
                    'company_request_id' => $companyRequest->id,
                    'company_id' => $companyRequest->company_id,
                    'reference' => $companyRequest->reference,
                ]
            );

            return;
        }

        try {
            app(MicrosoftOAuthMailer::class)->sendCompanyRequestRejected(
                $companyRequest,
                $recipientEmail
            );
        } catch (Throwable $exception) {
            Log::error(
                'Unable to send company request rejected email.',
                [
                    'company_request_id' => $companyRequest->id,
                    'reference' => $companyRequest->reference,
                    'recipient' => $recipientEmail,
                    'error' => $exception->getMessage(),
                ]
            );
        }
    }

    /**
     * Notify every learner after a company request has been approved.
     *
     * One failed learner email does not stop the emails for the other learners.
     */
    private function sendLearnerCourseAssignedEmails(CompanyRequest $companyRequest): void
    {
        $mailer = app(MicrosoftOAuthMailer::class);

        foreach ($companyRequest->users as $learner) {
            if (!$learner->email) {
                Log::warning(
                    'Learner course assignment email skipped because learner has no email.',
                    [
                        'company_request_id' => $companyRequest->id,
                        'learner_id' => $learner->id,
                    ]
                );

                continue;
            }

            try {
                $mailer->sendLearnerCourseAssigned(
                    $learner,
                    $companyRequest
                );
            } catch (Throwable $exception) {
                Log::error(
                    'Unable to send learner course assignment email.',
                    [
                        'company_request_id' => $companyRequest->id,
                        'reference' => $companyRequest->reference,
                        'learner_id' => $learner->id,
                        'learner_email' => $learner->email,
                        'error' => $exception->getMessage(),
                    ]
                );
            }
        }
    }

    private function getActiveAccreditations()
    {
        return Accreditation::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn ($accreditation) => $this->formatAccreditation($accreditation))
            ->values();
    }

    private function getAccreditationsForRequest(CompanyRequest $companyRequest)
    {
        $selectedIds = $companyRequest->accreditations
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return Accreditation::query()
            ->where(function ($query) use ($selectedIds) {
                $query->where('is_active', true);

                if (!empty($selectedIds)) {
                    $query->orWhereIn('id', $selectedIds);
                }
            })
            ->orderBy('name')
            ->get()
            ->map(fn ($accreditation) => $this->formatAccreditation($accreditation))
            ->values();
    }

    private function formatAccreditation(Accreditation $accreditation): array
    {
        return [
            'id' => $accreditation->id,
            'code' => $accreditation->code,
            'name' => $accreditation->name,
            'organization_name' => $accreditation->organization_name,
            'authority_name' => $accreditation->authority_name,
            'approval_reference' => $accreditation->approval_reference,
            'logo_path' => $accreditation->logo_path,
            'is_active' => (bool) $accreditation->is_active,
        ];
    }

    private function normalizeNullableInteger($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function formatDateValue($value): ?string
    {
        if (!$value) {
            return null;
        }

        return Carbon::parse($value)->format('Y-m-d');
    }

    private function getCategoriesWithCourses()
    {
        return Category::query()
            ->where('is_active', true)
            ->with([
                'courses' => function ($query) {
                    $query
                        ->where('is_published', true)
                        ->withCount(['chapters', 'slides'])
                        ->latest();
                },
            ])
            ->orderBy('name')
            ->get()
            ->map(function ($category) {
                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'courses_count' => $category->courses->count(),
                    'courses' => $category->courses->map(function ($course) {
                        return [
                            'id' => $course->id,
                            'hashid' => Hashids::encode($course->id),
                            'title' => $course->title,
                            'description' => $course->description,
                            'image' => $course->image,
                            'image_url' => $course->image_url ?? null,
                            'type' => $course->type,
                            'training_type' => $course->training_type,
                            'skill_level' => $course->skill_level,
                            'language' => $course->language,
                            'price' => $course->price,
                            'currency' => $course->currency,
                            'chapters_count' => $course->chapters_count,
                            'slides_count' => $course->slides_count,
                            'support_voice_over' => $course->support_voice_over,
                        ];
                    }),
                ];
            })
            ->filter(function ($category) {
                return $category['courses_count'] > 0;
            })
            ->values();
    }

    private function learnerStartedCourse(
        int $learnerId,
        int $courseId,
        int $companyRequestId
    ): bool {
        /*
        |--------------------------------------------------------------------------
        | Enrollment-specific start state
        |--------------------------------------------------------------------------
        |
        | The same learner can receive the same course several times. The request
        | identifier is therefore mandatory to prevent another enrollment from
        | locking the learner in the current company request.
        |
        */
        $enrollments = Enrollment::query()
            ->where('user_id', $learnerId)
            ->where('course_id', $courseId)
            ->where('company_request_id', $companyRequestId)
            ->get([
                'id',
                'status',
                'progress_percent',
                'started_at',
            ]);

        if ($enrollments->isEmpty()) {
            return false;        }

        $startedFromEnrollment = $enrollments->contains(function ($enrollment) {
            return $enrollment->status !== 'not_started'
                || (float) ($enrollment->progress_percent ?? 0) > 0
                || $enrollment->started_at !== null;
        });

        if ($startedFromEnrollment) {
            return true;
        }

        $enrollmentIds = $enrollments->pluck('id')->values();

        $hasSlideProgress = SlideProgress::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where(function ($query) {
                $query
                    ->where('is_viewed', true)
                    ->orWhere('is_completed', true);
            })
            ->exists();

        if ($hasSlideProgress) {
            return true;
        }

        return ChapterProgress::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where(function ($query) {
                $query
                    ->where('status', '!=', 'not_started')
                    ->orWhere('is_completed', true)
                    ->orWhere('progress_percent', '>', 0);
            })
            ->exists();
    }
}
