<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Course;
use App\Models\User;
use App\Services\DashboardMetrics;
use Inertia\Inertia;
use Vinkla\Hashids\Facades\Hashids;

class VelzonRoutesController extends Controller
{
    public function dashboard()
    {
        $user = auth()->user();

        if ($user && $user->hasAnyRole(['Super-admin'])) {
            return $this->renderSuperAdminDashboard($user);
        }

        if ($user && $user->hasAnyRole(['Admin'])) {
            return $this->renderCompanyAdminDashboard($user);
        }

        if ($user && $user->hasAnyRole(['Learner'])) {
            return redirect()->route('learner-space.dashboard');
        }

        return Inertia::render('Public/Home');
    }

    private function renderSuperAdminDashboard(User $user)
    {
        return Inertia::render('dashboards/ecommerce/index', app(DashboardMetrics::class)->superAdmin($user) + [
            'links' => [
                'companies' => DashboardMetrics::link($user, 'read company', 'companies.index'),
                'users' => DashboardMetrics::link($user, 'read user', 'users.index'),
                'learners' => DashboardMetrics::link($user, 'read learner', 'learners.index'),
                'requests' => DashboardMetrics::link($user, 'read company request', 'company-requests.index'),
                'individual_requests' => DashboardMetrics::link($user, null, 'individual-requests.index'),
                'courses' => DashboardMetrics::link($user, 'read course', 'courses.index'),
            ],
            'permissions' => [
                'read_companies' => $user->can('read company'),
                'create_company' => $user->can('create company'),
                'update_company' => $user->can('update company'),
                'read_users' => $user->can('read user'),
                'read_requests' => $user->can('read company request'),
                'approve_requests' => $user->can('approve company request'),
                'read_courses' => $user->can('read course'),
            ],
        ]);
    }

    private function renderCompanyAdminDashboard(User $user)
    {
        $metrics = app(DashboardMetrics::class);
        $company = $user->company;
        $link = fn (string $permission, string $route) => $company
            ? DashboardMetrics::link($user, $permission, $route)
            : null;

        return Inertia::render('dashboards/adminDashbord', [
            'missingCompany' => !$company,
            ...($company ? $metrics->companyAdmin($user, $company) : $metrics->emptyCompanyAdmin()),
            'links' => [
                'learners' => $link('read learner', 'learners.index'),
                'requests' => $link('read company request', 'company-requests.index'),
                'create_request' => $link('create company request', 'company-requests.create'),
            ],
            'permissions' => [
                'read_learners' => $user->can('read learner'),
                'create_learner' => $user->can('create learner'),
                'read_requests' => $user->can('read company request'),
                'create_request' => $user->can('create company request'),
            ],
        ]);
    }

    public function courses()
    {
        $baseCoursesQuery = Course::query()
            ->where('is_published', true)
            ->whereHas('category', function ($query) {
                $query->where('is_active', true);
            });

        $courses = (clone $baseCoursesQuery)
            ->with('category')
            ->latest()
            ->get()
            ->map(fn ($course) => $this->mapCourseCard($course))
            ->values();

        $categories = Category::query()
            ->where('is_active', true)
            ->whereHas('courses', function ($query) {
                $query->where('is_published', true);
            })
            ->withCount([
                'courses as courses_count' => function ($query) {
                    $query->where('is_published', true);
                },
            ])
            ->orderBy('name')
            ->get()
            ->map(function ($category) {
                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'courses_count' => $category->courses_count,
                ];
            })
            ->values();

        $filterOptions = [
            'training_types' => (clone $baseCoursesQuery)
                ->whereNotNull('training_type')
                ->where('training_type', '!=', '')
                ->distinct()
                ->pluck('training_type')
                ->values(),

            'methods' => (clone $baseCoursesQuery)
                ->whereNotNull('method')
                ->where('method', '!=', '')
                ->distinct()
                ->pluck('method')
                ->values(),

            'content_types' => (clone $baseCoursesQuery)
                ->selectRaw("COALESCE(content_type, 'normal') as content_type")
                ->distinct()
                ->pluck('content_type')
                ->values(),

            'skill_levels' => (clone $baseCoursesQuery)
                ->whereNotNull('skill_level')
                ->where('skill_level', '!=', '')
                ->distinct()
                ->pluck('skill_level')
                ->values(),

            'course_focuses' => (clone $baseCoursesQuery)
                ->whereNotNull('course_focus')
                ->where('course_focus', '!=', '')
                ->distinct()
                ->pluck('course_focus')
                ->values(),

            'types' => (clone $baseCoursesQuery)
                ->whereNotNull('type')
                ->where('type', '!=', '')
                ->distinct()
                ->pluck('type')
                ->values(),

            'languages' => (clone $baseCoursesQuery)
                ->whereNotNull('language')
                ->where('language', '!=', '')
                ->distinct()
                ->pluck('language')
                ->values(),
        ];

        return Inertia::render('Public/Courses', [
            'courses' => $courses,
            'categories' => $categories,
            'filterOptions' => $filterOptions,
        ]);
    }

    public function courseDetails(string $courseHashid)
    {
        $decodedCourseIds = Hashids::decode($courseHashid);

        if (empty($decodedCourseIds)) {
            abort(404);
        }

        $courseId = $decodedCourseIds[0];

        $course = Course::query()
            ->where('id', $courseId)
            ->where('is_published', true)
            ->whereHas('category', function ($query) {
                $query->where('is_active', true);
            })
            ->with([
                'category',
                'tags',
                'chapters' => function ($query) {
                    $query
                        ->whereHas('slides', function ($slideQuery) {
                            $slideQuery->where('is_active', true);
                        })
                        ->orderBy('sort_order')
                        ->with([
                            'slides' => function ($slideQuery) {
                                $slideQuery
                                    ->where('is_active', true)
                                    ->orderBy('sort_order');
                            },
                        ]);
                },
            ])
            ->firstOrFail();

        $chapters = $course->chapters
            ->map(function ($chapter) {
                return [
                    'id' => $chapter->id,
                    'title' => $chapter->title,
                    'description' => $chapter->description,
                    'sort_order' => $chapter->sort_order,
                    'slides_count' => $chapter->slides->count(),
                    'slides' => $chapter->slides
                        ->map(function ($slide) {
                            return [
                                'id' => $slide->id,
                                'title' => $slide->title,
                                'lesson_type' => $slide->lesson_type,
                                'is_preview' => (bool) $slide->is_preview,
                                'is_mandatory' => (bool) $slide->is_mandatory,
                                'sort_order' => $slide->sort_order,
                            ];
                        })
                        ->values(),
                ];
            })
            ->values();

        $relatedCourses = Course::query()
            ->where('is_published', true)
            ->where('category_id', $course->category_id)
            ->where('id', '!=', $course->id)
            ->whereHas('category', function ($query) {
                $query->where('is_active', true);
            })
            ->with('category')
            ->latest()
            ->limit(3)
            ->get()
            ->map(fn ($relatedCourse) => $this->mapCourseCard($relatedCourse))
            ->values();

        return Inertia::render('Public/CourseDetails', [
            'course' => [
                'id' => $course->id,
                'hashid' => $course->hashid,
                'ref' => $course->ref,
                'title' => $course->title,
                'description' => $course->description,
                'content_type' => $course->content_type ?? 'normal',
                'type' => $course->type,
                'training_type' => $course->training_type,
                'method' => $course->method,
                'duration_hours' => $course->duration_hours,
                'passing_score' => $course->passing_score,
                'skill_level' => $course->skill_level,
                'course_focus' => $course->course_focus,
                'language' => $course->language,
                'price' => $course->price,
                'currency' => $course->currency,
                'image_url' => $course->image_url,
                'syllabus' => $course->syllabus,
                'syllabus_url' => $course->syllabus
                    ? asset('storage/' . $course->syllabus)
                    : null,
                'syllabus_name' => $course->syllabus
                    ? basename($course->syllabus)
                    : null,
                'support_voice_over' => (bool) $course->support_voice_over,
                'voice_over_auto_play' => (bool) $course->voice_over_auto_play,
                'scorm_version' => $course->scorm_version,
                'scorm_identifier' => $course->scorm_identifier,
                'scorm_title' => $course->scorm_title,
                'category' => $course->category ? [
                    'id' => $course->category->id,
                    'name' => $course->category->name,
                ] : null,
                'tags' => $course->tags
                    ->map(function ($tag) {
                        return [
                            'id' => $tag->id,
                            'name' => $tag->name,
                        ];
                    })
                    ->values(),
                'chapters' => $chapters,
                'chapters_count' => $chapters->count(),
                'lessons_count' => $chapters->sum('slides_count'),
                'request_url' => auth()->check()
                    ? route('public.individual-requests.create')
                    : route('learner.register'),
            ],
            'relatedCourses' => $relatedCourses,
        ]);
    }

    private function mapCourseCard(Course $course): array
    {
        return [
            'id' => $course->id,
            'hashid' => $course->hashid,
            'ref' => $course->ref,
            'title' => $course->title,
            'description' => $course->description,
            'content_type' => $course->content_type ?? 'normal',
            'type' => $course->type,
            'training_type' => $course->training_type,
            'method' => $course->method,
            'duration_hours' => $course->duration_hours,
            'passing_score' => $course->passing_score,
            'skill_level' => $course->skill_level,
            'course_focus' => $course->course_focus,
            'language' => $course->language,
            'price' => $course->price,
            'currency' => $course->currency,
            'image_url' => $course->image_url,
            'syllabus_url' => $course->syllabus
                ? asset('storage/' . $course->syllabus)
                : null,
            'support_voice_over' => (bool) $course->support_voice_over,
            'voice_over_auto_play' => (bool) $course->voice_over_auto_play,
            'scorm_version' => $course->scorm_version,
            'category' => $course->category ? [
                'id' => $course->category->id,
                'name' => $course->category->name,
            ] : null,
        ];
    }

    public function pages_maintenance()
    {
        return Inertia::render('pages/maintenance');
    }

    public function auth_404()
    {
        return Inertia::render('auth-pages/errors/404');
    }

    public function auth_500()
    {
        return Inertia::render('auth-pages/errors/500');
    }

    public function auth_404_basic()
    {
        return Inertia::render('auth-pages/errors/404-basic');
    }

    public function auth_404_cover()
    {
        return Inertia::render('auth-pages/errors/404-cover');
    }
}
