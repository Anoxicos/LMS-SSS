<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Slide;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\MimeTypes;
use Vinkla\Hashids\Facades\Hashids;

class TrainingAssetController extends Controller
{
    public function learnerPackage(Request $request, string $enrollment, string $path)
    {
        return $this->scormFile($this->enrollment($request, $enrollment)->course, $path);
    }

    public function previewPackage(Request $request, string $course, string $path)
    {
        abort_unless($request->user()->can('read course'), 403);

        return $this->scormFile(Course::findOrFail(Hashids::decode($course)[0] ?? null), $path);
    }

    public function learnerSlide(Request $request, string $enrollment, Slide $slide, string $kind)
    {
        $record = $this->enrollment($request, $enrollment);
        abort_unless($slide->is_active && (int) $slide->chapter?->course_id === $record->delivery_course_id, 404);

        return $this->slideFile($slide, $kind);
    }

    public function previewSlide(Request $request, Slide $slide, string $kind)
    {
        abort_unless($request->user()->can('read course') && $slide->chapter?->course, 403);

        return $this->slideFile($slide, $kind);
    }

    private function enrollment(Request $request, string $hashid): Enrollment
    {
        $enrollment = Enrollment::query()->where('user_id', $request->user()->id)
            ->findOrFail(Enrollment::decodeHashid($hashid));
        abort_unless($enrollment->hasTrainingAccess(), 403);

        return $enrollment;
    }

    private function scormFile(?Course $course, string $path)
    {
        abort_unless($course?->isScorm() && $course->scorm_extract_path, 404);
        abort_if(preg_match('~(?:^|/|\\\\)\.\.(?:/|\\\\|$)|[\\\\\x00-\x1f]~', $path), 404);

        return $this->file($course->scorm_extract_path . '/' . $path);
    }

    private function slideFile(Slide $slide, string $kind)
    {
        $path = match ($kind) {
            'attachment' => $slide->file_path,
            'audio' => $slide->voice_over_audio_path,
            default => null,
        };
        abort_unless($path && preg_match('~^(courses/slides|slides/files|slides/voice-overs)/[^/\\\\]+$~', $path), 404);

        return $this->file($path);
    }

    private function file(?string $path)
    {
        abort_unless($path, 404);
        $private = Storage::disk('local');
        $disk = $private->exists($path) ? $private : Storage::disk('public');
        abort_unless($disk->exists($path), 404);

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $type = MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'application/octet-stream';

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'Content-Type' => $type]);
    }
}
