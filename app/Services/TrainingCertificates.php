<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Enrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TrainingCertificates
{
    public function issue(Enrollment $enrollment, Carbon $completedAt): Collection
    {
        $enrollment->loadMissing(['course', 'companyRequest.accreditations', 'trainingRequests.accreditations']);
        $accreditations = $enrollment->trainingRequests
            ->flatMap(fn ($request) => $request->accreditations)
            ->merge($enrollment->companyRequest?->accreditations ?? [])
            ->unique('id');

        foreach ($accreditations as $accreditation) {
            $code = strtoupper(preg_replace('/[^a-z0-9]/i', '', $accreditation->code ?: $accreditation->name));

            Certificate::withTrashed()->firstOrCreate([
                'enrollment_id' => $enrollment->id,
                'accreditation_id' => $accreditation->id,
            ], [
                'name' => $accreditation->name . ' Certificate of Completion - ' . $enrollment->course->title,
                'issuer_name' => $accreditation->organization_name,
                'approval_reference' => $accreditation->approval_reference,
                'certificate_number' => sprintf('CERT-%s-%s-%06d', $code ?: 'APPROVAL', $completedAt->format('Y'), $enrollment->id),
                'issued_at' => $completedAt,
                'course_version' => $enrollment->course->version,
            ]);
        }

        return $enrollment->certificates()->with('accreditation')->orderBy('accreditation_id')->get();
    }
}
