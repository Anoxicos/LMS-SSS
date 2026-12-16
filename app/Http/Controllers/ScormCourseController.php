<?php

namespace App\Http\Controllers;

use App\Services\CourseVersion;
use App\Services\PlanQuestions;

use App\Models\Category;
use App\Models\Course;
use App\Models\Plan;
use App\Models\PlanDetail;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Vinkla\Hashids\Facades\Hashids;
use ZipArchive;

class ScormCourseController extends Controller
{
    private const COURSE_METHODS = [
        'Online e-learning (LMS)',
        'Virtual classroom',
        'On-site classroom training',
        'Blended learning',
        'Self-study',
    ];
    public function index()
    {
        $courses = Course::with(['category', 'tags'])
            ->where('content_type', 'scorm')
            ->latest()
            ->get()
            ->map(fn (Course $course) => [
                'id' => $course->id,
                'hashid' => $course->hashid,
                'ref' => $course->ref,
                'title' => $course->title,
                'description' => $course->description,
                'image' => $course->image,
                'image_url' => $course->image_url,
                'category' => $course->category,
                'tags' => $course->tags,
                'content_type' => $course->content_type,
                'type' => $course->type,
                'training_type' => $course->training_type,
                'method' => $course->method,
                'duration_hours' => (float) ($course->duration_hours ?? 0),
                'passing_score' => (float) ($course->passing_score ?? 0),
                'syllabus' => $course->syllabus,
                'syllabus_url' => $course->syllabus
                    ? asset('storage/' . $course->syllabus)
                    : null,
                'syllabus_name' => $course->syllabus
                    ? basename($course->syllabus)
                    : null,
                'skill_level' => $course->skill_level,
                'course_focus' => $course->course_focus,
                'language' => $course->language,
                'price' => $course->price,
                'currency' => $course->currency,
                'is_published' => (bool) $course->is_published,
            'assessment_type' => $course->assessment_type,
            'withdrawn_at' => $course->withdrawn_at,
                'scorm_zip_path' => $course->scorm_zip_path,
                'scorm_extract_path' => $course->scorm_extract_path,
                'scorm_entry_file' => $course->scorm_entry_file,
                'scorm_version' => $course->scorm_version,
                'scorm_identifier' => $course->scorm_identifier,
                'scorm_title' => $course->scorm_title,
                'scorm_launch_url' => $course->scorm_launch_url,
                'created_at' => $course->created_at,
            ]);

        return inertia('Courses/Scorm/IndexScorm', [
            'courses' => $courses,
        ]);
    }

    public function create()
    {
        return inertia('Courses/Scorm/Create', [
            'categories' => Category::where('is_active', true)
                ->select('id', 'name')
                ->orderBy('name')
                ->get(),

            'tags' => Tag::select('id', 'name')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateScormCourse($request, true);

        $imagePath = null;
        $syllabusPath = null;
        $scormData = null;

        try {
            DB::beginTransaction();

            if ($request->hasFile('image')) {
                $imagePath = $request->file('image')->store('courses/images', 'public');
            }

            if ($request->hasFile('syllabus')) {
                $syllabusPath = $request
                    ->file('syllabus')
                    ->store('courses/syllabuses', 'public');
            }

            $scormData = $this->handleCourseScormUpload($request->file('scorm_file'));

            $course = Course::create([
                'category_id' => $validated['category_id'],
                'ref' => trim($validated['ref']),
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'image' => $imagePath,
                'content_type' => 'scorm',
                'type' => $validated['type'],
                'training_type' => $validated['training_type'],
                'method' => $validated['method'],
                'duration_hours' => $validated['duration_hours'],
                'passing_score' => $validated['passing_score'],
                'syllabus' => $syllabusPath,
                'skill_level' => $validated['skill_level'] ?? null,
                'course_focus' => $validated['course_focus'] ?? null,
                'language' => $validated['language'] ?? 'English',
                'price' => $validated['price'] ?? 0,
                'currency' => $validated['currency'] ?? 'MAD',
                'is_published' => $request->boolean('is_published'),
                'assessment_type' => $validated['assessment_type'] ?? 'final_exam',
                'support_voice_over' => false,
                'voice_over_auto_play' => false,
                'voice_over_provider' => 'voicerss',
                'voice_over_lang' => 'en-us',
                'voice_over_voice' => 'default',
                'scorm_zip_path' => $scormData['scorm_zip_path'],
                'scorm_extract_path' => $scormData['scorm_extract_path'],
                'scorm_entry_file' => $scormData['scorm_entry_file'],
                'scorm_version' => $scormData['scorm_version'],
                'scorm_identifier' => $scormData['scorm_identifier'],
                'scorm_title' => $scormData['scorm_title'],
            ]);

            $course->tags()->sync($validated['tags'] ?? []);

            DB::commit();

            return redirect()
                ->route('courses.scorm.edit', [
                    'hashid' => $course->hashid,
                    'step' => 2,
                ])
                ->with('success', __('SCORM course has been created successfully. You can now configure its plan.'));
        } catch (\Throwable $e) {
            DB::rollBack();

            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            if ($syllabusPath) {
                Storage::disk('public')->delete($syllabusPath);
            }

            $this->deleteScormFiles($scormData);

            if ($e instanceof ValidationException) {
                throw $e;
            }
            report($e);

            return redirect()
                ->back()
                ->withErrors([
                    'error' => __('An error occurred while creating the SCORM course.'),
                ])
                ->withInput();
        }
    }

    public function edit(Request $request, string $hashid)
    {
        $course = $this->findScormCourse($hashid, [
            'category',
            'tags',
            'plan.details',
        ]);

        $step = max(1, min(3, (int) $request->query('step', 1)));

        return inertia('Courses/Scorm/Edit', [
            'step' => $step,
            'bankQuestions' => fn () => PlanQuestions::options($course),

            'categories' => Category::where('is_active', true)
                ->select('id', 'name')
                ->orderBy('name')
                ->get(),

            'tags' => Tag::select('id', 'name')
                ->orderBy('name')
                ->get(),

            'course' => $this->serializeScormCourse($course),
        ]);
    }

    public function update(Request $request, string $hashid)
    {
        $course = $this->findScormCourse($hashid);
        $validated = $this->validateScormCourse($request, false, $course);

        $newImagePath = null;
        $oldImagePath = null;
        $newSyllabusPath = null;
        $oldSyllabusPath = null;
        $newScormData = null;
        $oldScormZipPath = null;
        $oldScormExtractPath = null;

        try {
            DB::beginTransaction();

            $course = Course::query()->lockForUpdate()->findOrFail($course->id);
            $imagePath = $course->image;

            if ($request->boolean('remove_image') && $course->image) {
                $oldImagePath = $course->image;
                $imagePath = null;
            }

            if ($request->hasFile('image')) {
                $oldImagePath = $course->image;
                $newImagePath = $request->file('image')->store('courses/images', 'public');
                $imagePath = $newImagePath;
            }

            $syllabusPath = $course->syllabus;

            if ($request->boolean('remove_syllabus') && $course->syllabus) {
                $oldSyllabusPath = $course->syllabus;
                $syllabusPath = null;
            }

            if ($request->hasFile('syllabus')) {
                $oldSyllabusPath = $course->syllabus;
                $newSyllabusPath = $request
                    ->file('syllabus')
                    ->store('courses/syllabuses', 'public');
                $syllabusPath = $newSyllabusPath;
            }

            $scormPayload = [];

            if ($request->hasFile('scorm_file')) {
                $oldScormZipPath = $course->scorm_zip_path;
                $oldScormExtractPath = $course->scorm_extract_path;

                $newScormData = $this->handleCourseScormUpload($request->file('scorm_file'));

                $scormPayload = [
                    'scorm_zip_path' => $newScormData['scorm_zip_path'],
                    'scorm_extract_path' => $newScormData['scorm_extract_path'],
                    'scorm_entry_file' => $newScormData['scorm_entry_file'],
                    'scorm_version' => $newScormData['scorm_version'],
                    'scorm_identifier' => $newScormData['scorm_identifier'],
                    'scorm_title' => $newScormData['scorm_title'],
                ];
            }

            $course->update(array_merge([
                'category_id' => $validated['category_id'],
                'ref' => trim($validated['ref']),
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'image' => $imagePath,
                'content_type' => 'scorm',
                'type' => $validated['type'],
                'training_type' => $validated['training_type'],
                'method' => $validated['method'],
                'duration_hours' => $validated['duration_hours'],
                'passing_score' => $validated['passing_score'],
                'syllabus' => $syllabusPath,
                'skill_level' => $validated['skill_level'] ?? null,
                'course_focus' => $validated['course_focus'] ?? null,
                'language' => $validated['language'] ?? 'English',
                'price' => $validated['price'] ?? 0,
                'currency' => $validated['currency'] ?? 'MAD',
                'is_published' => !$course->withdrawn_at && $request->boolean('is_published'),
                'assessment_type' => $validated['assessment_type'] ?? $course->assessment_type,
                'support_voice_over' => false,
                'voice_over_auto_play' => false,
                'voice_over_provider' => 'voicerss',
                'voice_over_lang' => 'en-us',
                'voice_over_voice' => 'default',
            ], $scormPayload));

            $course->tags()->sync($validated['tags'] ?? []);

            DB::commit();

        } catch (\Throwable $e) {
            DB::rollBack();

            if ($newImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }

            if ($newSyllabusPath) {
                Storage::disk('public')->delete($newSyllabusPath);
            }

            $this->deleteScormFiles($newScormData);

            if ($e instanceof ValidationException) {
                throw $e;
            }
            report($e);

            return redirect()
                ->back()
                ->withErrors([
                    'error' => __('An error occurred while updating the SCORM course.'),
                ])
                ->withInput();
        }

        try {
            if ($oldImagePath && $oldImagePath !== $imagePath && !CourseVersion::usesCourseAsset('image', $oldImagePath)) {
                Storage::disk('public')->delete($oldImagePath);
            }
            if ($oldSyllabusPath && $oldSyllabusPath !== $syllabusPath && !CourseVersion::usesCourseAsset('syllabus', $oldSyllabusPath)) {
                Storage::disk('public')->delete($oldSyllabusPath);
            }
            $this->deleteScormFiles([
                'scorm_zip_path' => $oldScormZipPath,
                'scorm_extract_path' => $oldScormExtractPath,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()
            ->route('courses.scorm.edit', [
                'hashid' => $course->hashid,
                'step' => $validated['next_step'] ?? 1,
            ])
            ->with('success', __('SCORM course information has been updated successfully.'));
    }

    public function updatePlan(Request $request, string $hashid)
    {
        $course = $this->findScormCourse($hashid);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'next_step' => ['nullable', 'integer', Rule::in([2, 3])],
        ]);

        $plan = $this->getOrCreatePlan($course);

        $plan->update([
            'name' => $validated['name'] ?? ($course->title . ' Plan'),
            'is_active' => $validated['is_active'] ?? $plan->is_active,
        ]);

        return redirect()
            ->route('courses.scorm.edit', [
                'hashid' => $course->hashid,
                'step' => $validated['next_step'] ?? 2,
            ])
            ->with('success', __('SCORM course plan has been updated successfully.'));
    }

    public function storePlanDetail(Request $request, string $hashid)
    {
        $course = $this->findScormCourse($hashid);

        $validated = $request->validate([
            'parent_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'own_questions' => ['nullable', 'integer', 'min:0'],
            'question_ids' => ['sometimes', 'array'],
            'question_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        DB::transaction(function () use ($course, $validated) {
            Course::query()->lockForUpdate()->findOrFail($course->id);
            PlanQuestions::saveSection($course, $this->getOrCreatePlan($course), $validated);
        });

        return redirect()
            ->route('courses.scorm.edit', [
                'hashid' => $course->hashid,
                'step' => 2,
            ])
            ->with('success', __('Plan detail has been created successfully.'));
    }

    public function updatePlanDetail(Request $request, string $hashid, PlanDetail $detail)
    {
        $course = $this->findScormCourse($hashid);
        $plan = $course->plan;

        abort_if(!$plan || (int) $detail->plan_id !== (int) $plan->id, 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'own_questions' => ['nullable', 'integer', 'min:0'],
            'question_ids' => ['sometimes', 'array'],
            'question_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        PlanQuestions::saveSection($course, $plan, $validated, $detail->id);

        return redirect()
            ->route('courses.scorm.edit', [
                'hashid' => $course->hashid,
                'step' => 2,
            ])
            ->with('success', __('Plan detail has been updated successfully.'));
    }

    public function destroyPlanDetail(string $hashid, PlanDetail $detail)
    {
        $course = $this->findScormCourse($hashid);
        $plan = $course->plan;

        abort_if(!$plan || (int) $detail->plan_id !== (int) $plan->id, 404);

        PlanQuestions::deleteSection($plan, $detail->id);

        return redirect()
            ->route('courses.scorm.edit', [
                'hashid' => $course->hashid,
                'step' => 2,
            ])
            ->with('success', __('Plan detail has been deleted successfully.'));
    }

    public function show(string $hashid)
    {
        $course = $this->findScormCourse($hashid, [
            'category',
            'tags',
            'plan.details',
        ]);

        return inertia('Courses/Scorm/Show', [
            'course' => $this->serializeScormCourse($course),
        ]);
    }

    public function destroy(string $hashid)
    {
        $course = $this->findScormCourse($hashid);
        if ($course->enrollments()->exists()) {
            return back()->withErrors(['error' => __('Unpublish or withdraw courses with enrollment history.')]);
        }

        $imagePath = $course->image;
        $syllabusPath = $course->syllabus;
        $scormZipPath = $course->scorm_zip_path;
        $scormExtractPath = $course->scorm_extract_path;

        try {
            DB::transaction(function () use ($course) {
                $course->tags()->detach();
                $course->delete();
            });

            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            if ($syllabusPath) {
                Storage::disk('public')->delete($syllabusPath);
            }

            if ($scormZipPath) {
                Storage::disk('local')->delete($scormZipPath);
                Storage::disk('public')->delete($scormZipPath);
            }

            if ($scormExtractPath) {
                Storage::disk('local')->deleteDirectory($scormExtractPath);
                Storage::disk('public')->deleteDirectory($scormExtractPath);
            }

            return redirect()
                ->route('courses.scorm.index')
                ->with('success', __('SCORM course has been deleted successfully.'));
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->back()
                ->withErrors([
                    'error' => __('An error occurred while deleting the SCORM course.'),
                ]);
        }
    }

    private function validateScormCourse(Request $request, bool $creating, ?Course $course = null): array
    {
        return $request->validate([
            'ref' => [
                'required',
                'string',
                'max:100',
                Rule::unique('courses', 'ref')->ignore($course?->id),
            ],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'category_id' => ['required', 'exists:categories,id'],
            'type' => ['required', 'string', 'max:100'],
            'training_type' => ['required', 'string', 'max:100'],
            'method' => [
                'required',
                'string',
                Rule::in(self::COURSE_METHODS),
            ],
            'duration_hours' => ['required', 'numeric', 'min:0.01', 'max:99999.99'],
            'passing_score' => ['required', 'numeric', 'min:0', 'max:100'],
            'syllabus' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'remove_syllabus' => ['nullable', 'boolean'],
            'skill_level' => ['nullable', 'string', 'max:100'],
            'course_focus' => ['nullable', 'string', 'max:255'],
            'language' => ['nullable', 'string', 'max:100'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:20'],
            'is_published' => ['required', 'boolean'],
            'assessment_type' => ['sometimes', 'in:final_exam,scorm,none'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_image' => ['nullable', 'boolean'],
            'scorm_file' => [
                $creating || !$course?->scorm_zip_path ? 'required' : 'nullable',
                'file',
                'mimes:zip',
                'max:512000',
            ],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['exists:tags,id'],
            'next_step' => ['nullable', 'integer', Rule::in([1, 2])],
        ]);
    }

    private function findScormCourse(string $hashid, array $relations = []): Course
    {
        $decoded = Hashids::decode($hashid);

        abort_if(empty($decoded), 404);

        $course = Course::with($relations)->findOrFail($decoded[0]);

        abort_if($course->content_type !== 'scorm', 404);

        return $course;
    }

    private function serializeScormCourse(Course $course): array
    {
        $details = $course->plan?->details ?? collect();

        return [
            'id' => $course->id,
            'hashid' => $course->hashid,
            'category_id' => $course->category_id,
            'ref' => $course->ref,
            'title' => $course->title,
            'description' => $course->description,
            'image' => $course->image,
            'image_url' => $course->image_url,
            'category' => $course->category,
            'tags' => $course->tags,
            'content_type' => $course->content_type,
            'type' => $course->type,
            'training_type' => $course->training_type,
            'method' => $course->method,
            'duration_hours' => (float) ($course->duration_hours ?? 0),
            'passing_score' => (float) ($course->passing_score ?? 0),
            'syllabus' => $course->syllabus,
            'syllabus_url' => $course->syllabus
                ? asset('storage/' . $course->syllabus)
                : null,
            'syllabus_name' => $course->syllabus
                ? basename($course->syllabus)
                : null,
            'skill_level' => $course->skill_level,
            'course_focus' => $course->course_focus,
            'language' => $course->language,
            'price' => $course->price,
            'currency' => $course->currency,
            'is_published' => (bool) $course->is_published,
            'assessment_type' => $course->assessment_type,
            'withdrawn_at' => $course->withdrawn_at,
            'scorm_zip_path' => $course->scorm_zip_path,
            'scorm_extract_path' => $course->scorm_extract_path,
            'scorm_entry_file' => $course->scorm_entry_file,
            'scorm_version' => $course->scorm_version,
            'scorm_identifier' => $course->scorm_identifier,
            'scorm_title' => $course->scorm_title,
            'scorm_launch_url' => $course->scorm_launch_url,
            'plan' => [
                'id' => $course->plan?->id,
                'name' => $course->plan?->name ?? '',
                'is_active' => $course->plan?->is_active ?? true,
                'details' => $this->buildPlanDetailsTree($details),
            ],
            'created_at' => $course->created_at,
        ];
    }

    private function buildPlanDetailsTree($details, $parentId = null)
    {
        return $details
            ->where('parent_id', $parentId)
            ->values()
            ->map(fn (PlanDetail $detail) => [
                'id' => $detail->id,
                'name' => $detail->name,
                'own_questions' => (int) ($detail->own_questions ?? 0),
                'uses_assigned_questions' => (bool) $detail->uses_assigned_questions,
                'total_questions' => (int) ($detail->total_questions ?? 0),
                'parent_id' => $detail->parent_id,
                'children' => $this->buildPlanDetailsTree($details, $detail->id),
            ])
            ->values();
    }

    private function getOrCreatePlan(Course $course): Plan
    {
        $plan = Plan::withTrashed()
            ->where('course_id', $course->id)
            ->first();

        if ($plan) {
            if ($plan->trashed()) {
                $plan->restore();
            }

            return $plan;
        }

        return Plan::create([
            'course_id' => $course->id,
            'name' => $course->title . ' Plan',
            'is_active' => true,
        ]);
    }

    private function handleCourseScormUpload($uploadedFile): array
    {
        $disk = Storage::disk('local');
        $zipPath = $uploadedFile->store('courses/scorm/zips', 'local');
        if ($zipPath === false) {
            throw new \RuntimeException('Unable to store the SCORM ZIP file.');
        }

        $extractFolder = 'courses/scorm/packages/' . Str::uuid();
        $absoluteExtractPath = $disk->path($extractFolder);
        try {
            $zip = new ZipArchive();
            if ($zip->open($disk->path($zipPath)) !== true) {
                throw ValidationException::withMessages(['scorm_file' => __('Unable to open the SCORM ZIP file.')]);
            }

            try {
                $this->assertSafeZipEntries($zip);
                File::ensureDirectoryExists($absoluteExtractPath);
                if (!$zip->extractTo($absoluteExtractPath)) {
                    throw ValidationException::withMessages(['scorm_file' => __('Unable to extract the SCORM package.')]);
                }
            } finally {
                $zip->close();
            }

            return [
                'scorm_zip_path' => $zipPath,
                'scorm_extract_path' => $extractFolder,
                ...$this->readScormManifest($absoluteExtractPath),
            ];
        } catch (\Throwable $e) {
            $disk->delete($zipPath);
            $disk->deleteDirectory($extractFolder);
            throw $e;
        }
    }

    private function readScormManifest(string $absoluteExtractPath): array
    {
        $manifestPath = $absoluteExtractPath . '/imsmanifest.xml';
        if (!File::isFile($manifestPath)) {
            throw ValidationException::withMessages(['scorm_file' => __('The ZIP must include imsmanifest.xml at the package root.')]);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $manifest = simplexml_load_file($manifestPath, 'SimpleXMLElement', LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($manifest === false || $manifest->getName() !== 'manifest') {
            throw ValidationException::withMessages(['scorm_file' => __('The SCORM manifest could not be read.')]);
        }

        $organizations = $manifest->xpath('./*[local-name()="organizations"]')[0] ?? null;
        $organizationList = $organizations?->xpath('./*[local-name()="organization"]') ?? [];
        $organization = $organizationList[0] ?? null;
        foreach ($organizationList as $candidate) {
            if ((string) $candidate['identifier'] === (string) $organizations['default']) {
                $organization = $candidate;
                break;
            }
        }
        $resources = $manifest->xpath('./*[local-name()="resources"]/*[local-name()="resource"]');
        $resourcesByIdentifier = [];
        foreach ($resources as $resource) {
            $resourcesByIdentifier[(string) $resource['identifier']] = $resource;
        }
        $launchResources = [];
        foreach ($organization?->xpath('.//*[local-name()="item"][@identifierref]') ?? [] as $item) {
            $resource = $resourcesByIdentifier[(string) $item['identifierref']] ?? null;
            if ($resource !== null) {
                $launchResources[] = $resource;
            }
        }
        foreach ($launchResources ?: $resources as $resource) {
            $href = ltrim(str_replace('\\', '/', (string) $resource['href']), '/');
            $path = rawurldecode(substr($href, 0, strcspn($href, '?#')));
            if (
                $path === '' ||
                preg_match('/[\x00-\x1f:\\\\]/', $path) ||
                str_starts_with($path, '/') ||
                in_array('..', explode('/', $path), true) ||
                !File::isFile($absoluteExtractPath . '/' . $path)
            ) {
                continue;
            }

            $titleNode = $organization?->xpath('./*[local-name()="title"]') ?? [];
            $versionNode = $manifest->xpath('//*[local-name()="schemaversion"]');

            return [
                'scorm_entry_file' => $href,
                'scorm_version' => isset($versionNode[0]) ? trim((string) $versionNode[0]) : 'SCORM 1.2',
                'scorm_identifier' => isset($resource['identifier']) ? (string) $resource['identifier'] : null,
                'scorm_title' => isset($titleNode[0]) ? trim((string) $titleNode[0]) : null,
            ];
        }

        throw ValidationException::withMessages(['scorm_file' => __('The launch file declared in the SCORM manifest is missing or invalid.')]);
    }
    private function assertSafeZipEntries(ZipArchive $zip): void
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = str_replace('\\', '/', (string) $zip->getNameIndex($index));

            if (
                $entry === '' ||
                str_starts_with($entry, '/') ||
                preg_match('/^[A-Za-z]:\//', $entry) ||
                in_array('..', explode('/', $entry), true)
            ) {
                throw ValidationException::withMessages(['scorm_file' => __('The SCORM ZIP contains an invalid file path.')]);
            }
        }
    }

    private function deleteScormFiles(?array $scormData): void
    {
        if (!$scormData) {
            return;
        }

        if (!empty($scormData['scorm_zip_path']) && !CourseVersion::usesCourseAsset('scorm_zip_path', $scormData['scorm_zip_path'])) {
            Storage::disk('local')->delete($scormData['scorm_zip_path']);
            Storage::disk('public')->delete($scormData['scorm_zip_path']);
        }

        if (!empty($scormData['scorm_extract_path']) && !CourseVersion::usesCourseAsset('scorm_extract_path', $scormData['scorm_extract_path'])) {
            Storage::disk('local')->deleteDirectory($scormData['scorm_extract_path']);
            Storage::disk('public')->deleteDirectory($scormData['scorm_extract_path']);
        }
    }
}
