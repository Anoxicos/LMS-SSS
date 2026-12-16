<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CompanyRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CompanyTraining;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DemoWorkspaceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo accounts are limited to local and testing environments.');
        }

        $this->call([DemoCourseSeeder::class]);

        $companies = [
            'ram' => ['Royal Air Maroc', 'Casablanca', 'Salma El Mansouri', [
                'Youssef Amrani', 'Imane Benali', 'Hamza Idrissi', 'Rania El Fassi', 'Bilal Azzouzi',
                'Lina Haddad', 'Zakaria Bennis', 'Meryem Kadiri', 'Anas Belkacem', 'Sofia Chafik',
            ]],
            'air-arabia' => ['Air Arabia Maroc', 'Casablanca', 'Nadia Berrada', [
                'Omar Alaoui', 'Sara Bennani', 'Amine Tazi', 'Asmae Mernissi', 'Nabil Azizi', 'Kenza Sabri',
            ]],
            'atlas' => ['Atlas Aviation Services', 'Marrakech', 'Karim Naciri', [
                'Hajar Rami', 'Mehdi Lahlou', 'Aya Slaoui', 'Adil Chraibi', 'Nour El Amrani', 'Yasmina Belhaj',
            ]],
            'tensift' => ['Tensift Ground Services', 'Marrakech', 'Samir Bakkali', [
                'Mouna Ziani', 'Reda Najmi', 'Ilham Loukili', 'Taha Ait Ali', 'Chaima Raji',
            ]],
            'tanger-aero' => ['Tanger Aero Support', 'Tangier', 'Leila Bensalem', [
                'Sami Rahali', 'Sanae El Khatib', 'Ilyas Jaber', 'Yasmine Cherkaoui', 'Malak Tahiri',
            ]],
        ];

        $training = app(CompanyTraining::class);
        DB::transaction(function () use ($companies, $training) {
            foreach ($companies as $slug => [$name, $city, $manager, $names]) {
                $company = Company::withTrashed()->firstOrCreate(['email' => "$slug@example.test"], [
                    'name' => "$name (Demo)",
                    'address' => "$city, Morocco",
                    'status' => 'active',
                    'timezone' => 'Africa/Casablanca',
                ]);
                if ($company->trashed()) {
                    continue;
                }

                $admin = $this->account("$slug.admin", $manager, 'Admin', $company);
                if ($slug === 'ram') {
                    $this->account('ram.training.admin', 'Nabil El Idrissi', 'Admin', $company);
                }

                $learners = collect($names)->map(
                    fn ($name, $index) => $this->account("$slug.learner".($index + 1), $name, 'Learner', $company)
                );

                foreach (['DEMO-SMS-01' => 'approved', 'DEMO-HF-01' => 'pending', 'DEMO-DGR-01' => 'rejected'] as $ref => $status) {
                    $course = Course::where('ref', $ref)->firstOrFail();
                    $request = CompanyRequest::firstOrCreate(['reference' => strtoupper("DEMO-$slug-$ref")], [
                        'company_id' => $company->id,
                        'course_id' => $course->id,
                        'requested_by_id' => $admin->id,
                        'status' => $status,
                        'start_date' => today()->subWeek(),
                        'end_date' => today()->addMonths(3),
                        'created_at' => now()->subDays(8),
                        'validated_at' => $status === 'pending' ? null : now()->subDays(7),
                        'notes' => 'Sample training request for demonstration.',
                        'timezone' => 'Africa/Casablanca',
                    ]);

                    if ($request->status !== $status || $request->company_id !== $company->id) {
                        continue;
                    }

                    $alreadyListed = $request->users()->pluck('users.id')->flip();
                    $participants = match ($status) {
                        'approved' => $learners,
                        'pending' => $learners->take(4),
                        default => $learners->slice(1, 2),
                    };

                    foreach ($participants as $index => $learner) {
                        if ($learner->trashed() || $alreadyListed->has($learner->id)) {
                            continue;
                        }

                        if ($status === 'approved') {
                            $enrollment = $training->assign($request, $learner);
                            if ($enrollment->wasRecentlyCreated && $index % 3 === 1) {
                                $this->startDemoCourse($enrollment);
                            }
                        } else {
                            $request->users()->attach($learner->id, ['status' => $status]);
                        }
                    }
                }
            }
        });
    }

    private function startDemoCourse(Enrollment $enrollment): void
    {
        $chapters = $enrollment->course->chapters()->with('slides')->orderBy('sort_order')->get();
        $chapter = $chapters->first();
        $slide = $chapter?->slides->where('is_active', true)->sortBy('sort_order')->first();
        if (!$slide) {
            return;
        }

        $chapterSlides = $chapter->slides->where('is_active', true)->count();
        $courseSlides = $chapters->sum(fn ($item) => $item->slides->where('is_active', true)->count());
        $startedAt = now()->subDay();
        $enrollment->slideProgress()->create([
            'slide_id' => $slide->id, 'is_viewed' => true, 'is_completed' => true, 'completed_at' => $startedAt,
        ]);
        $enrollment->chapterProgress()->create([
            'chapter_id' => $chapter->id, 'last_slide_id' => $slide->id, 'started_at' => $startedAt,
            'status' => $chapterSlides === 1 ? 'completed' : 'in_progress',
            'progress_percent' => 100 / $chapterSlides, 'is_completed' => $chapterSlides === 1,
        ]);
        $enrollment->update([
            'started_at' => $startedAt, 'current_chapter_id' => $chapter->id,
            'status' => 'in_progress', 'progress_percent' => 100 / $courseSlides,
        ]);
    }

    private function account(string $login, string $name, string $role, Company $company): User
    {
        [$firstName, $lastName] = explode(' ', $name, 2);
        $user = User::withTrashed()->firstOrCreate(['email' => "$login@example.test"], [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'company_id' => $company->id,
            'password' => Hash::make('DemoTraining!2026'),
            'email_verified_at' => now(),
            'status' => 'active',
            'country' => 'Morocco',
        ]);

        if ($user->wasRecentlyCreated) {
            $user->assignRole($role);
        }

        return $user;
    }
}
