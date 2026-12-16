<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

test('a learner is signed in after registering with a passport number or CIN', function (string $number, bool $withDocument) {
    Storage::fake('local');

    $profile = [
        'first_name' => 'Amira',
        'last_name' => 'Hassan',
        'email' => 'amira@example.com',
        'country' => 'Morocco',
        'date_of_birth' => '1990-01-01',
        'place_of_birth' => 'Casablanca',
        'passport_number' => $number,
    ];
    $registration = $profile + [
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'terms' => true,
    ];
    if ($withDocument) {
        $registration['passport_file'] = UploadedFile::fake()->create('passport.pdf', 10, 'application/pdf');
    }

    $response = $this->post(route('learner.register.store'), $registration);

    $response->assertRedirect(route('courses'));
    $user = User::where('email', 'amira@example.com')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->passport_number)->toBe($number);

    if ($withDocument) {
        Storage::disk('local')->assertExists($user->passport_file);
    } else {
        expect($user->passport_file)->toBeNull();
    }

    $this->post(route('learner-account.update'), $profile)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('public.individual-requests.create'));
    expect($user->fresh()->passport_file)->toBe($user->passport_file);
    $this->get(route('public.individual-requests.create'))->assertOk();
    $this->post(route('public.individual-requests.store'))
        ->assertSessionHasErrors(['course_ids'])
        ->assertSessionDoesntHaveErrors(['profile']);
})->with([
    'passport number with upload' => ['TEST1234', true],
    'CIN without upload' => ['AB123456', false],
]);

test('learner registration requires a passport number or CIN', function () {
    $this->post(route('learner.register.store'), [
        'first_name' => 'Amira',
        'last_name' => 'Hassan',
        'email' => 'amira@example.com',
        'country' => 'Morocco',
        'date_of_birth' => '1990-01-01',
        'place_of_birth' => 'Casablanca',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'terms' => true,
    ])->assertSessionHasErrors(['passport_number'])
        ->assertSessionDoesntHaveErrors(['passport_file']);
});
