<?php

use App\Models\Category;
use App\Models\Course;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed();
});

test('a superadmin can upload, configure, replace, and delete a SCORM course', function () {
    $this->actingAs(User::factory()->create()->assignRole('Super-admin'));
    $disk = Storage::fake('public');
    $category = Category::create(['name' => 'Safety', 'is_active' => true]);
    $courseData = [
        'category_id' => $category->id,
        'ref' => 'SCORM-100',
        'title' => 'Safety training',
        'type' => 'initial',
        'training_type' => 'initial',
        'method' => 'Online e-learning (LMS)',
        'duration_hours' => 1,
        'passing_score' => 75,
        'is_published' => false,
    ];

    $path = tempnam(sys_get_temp_dir(), 'scorm');
    $zip = new ZipArchive();

    try {
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('asset.html', 'Asset');
        $zip->addFromString('course/start page.html', 'Launch');
        $zip->addFromString('imsmanifest.xml', <<<'XML'
            <manifest xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2">
                <organizations default="COURSE">
                    <organization identifier="ASSETS"><title>Assets</title></organization>
                    <organization identifier="COURSE">
                        <title>Safety</title>
                        <item identifierref="SCO"/>
                    </organization>
                </organizations>
                <resources>
                    <resource identifier="ASSET" href="asset.html"/>
                    <resource identifier="SCO" href="course/start%20page.html?mode=training#intro"/>
                </resources>
            </manifest>
            XML);
        $zip->close();

        $upload = fn () => new UploadedFile($path, 'course.zip', 'application/zip', null, true);
        $response = $this->post(route('courses.scorm.store'), $courseData + ['scorm_file' => $upload()])
            ->assertSessionHasNoErrors();
        $course = Course::sole();
        $response->assertRedirect(route('courses.scorm.edit', ['hashid' => $course->hashid, 'step' => 2]));
        $disk->assertExists([$course->scorm_zip_path, $course->scorm_extract_path . '/course/start page.html']);
        expect($course->scorm_entry_file)->toBe('course/start%20page.html?mode=training#intro')
            ->and($course->scorm_title)->toBe('Safety');

        $this->post(route('courses.scorm.plan.update', $course->hashid), ['next_step' => 3])
            ->assertRedirect(route('courses.scorm.edit', ['hashid' => $course->hashid, 'step' => 3]));
        $this->assertDatabaseHas('plans', ['course_id' => $course->id, 'name' => 'Safety training Plan']);

        $archive = file_get_contents($path);
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('asset.html', 'Missing manifest');
        $zip->close();

        $this->post(route('courses.scorm.update', $course->hashid), $courseData + ['scorm_file' => $upload()])
            ->assertSessionHasErrors('scorm_file');
        expect($course->fresh()->scorm_zip_path)->toBe($course->scorm_zip_path);
        expect($disk->allFiles('courses/scorm/zips'))->toBe([$course->scorm_zip_path]);
        expect($disk->directories('courses/scorm/packages'))->toBe([$course->scorm_extract_path]);

        file_put_contents($path, $archive);
        $this->post(route('courses.scorm.update', $course->hashid), $courseData + ['scorm_file' => $upload()])
            ->assertSessionHasNoErrors();
        $disk->assertMissing([$course->scorm_zip_path, $course->scorm_extract_path]);
        $course->refresh();
        $disk->assertExists($course->scorm_zip_path);

        $this->delete(route('courses.scorm.delete', $course->hashid))
            ->assertRedirect(route('courses.scorm.index'));
        $this->assertModelMissing($course);
        $disk->assertMissing([$course->scorm_zip_path, $course->scorm_extract_path]);
    } finally {
        unlink($path);
    }
});

test('only superadmins can change permissions on manageable roles', function () {
    $trainer = Role::findByName('Trainer');
    $superadmin = Role::findByName('Super-admin');
    $permission = Permission::findByName('read course');

    $this->actingAs(User::factory()->create()->assignRole($trainer))
        ->put(route('roles.storeEditRole', $trainer), ['permissions' => [$permission->id]])
        ->assertForbidden();

    $this->actingAs(User::factory()->create()->assignRole($superadmin));
    $this->put(route('roles.storeEditRole', $superadmin), ['permissions' => []])->assertNotFound();
    $this->put(route('roles.storeEditRole', $trainer), ['permissions' => [0]])
        ->assertSessionHasErrors('permissions.0');
    $this->put(route('roles.storeEditRole', $trainer), ['permissions' => [(string) $permission->id]])
        ->assertSessionHasNoErrors();
    expect($trainer->fresh()->hasPermissionTo($permission))->toBeTrue();
});
