<?php

use App\Models\User;
use App\Services\MicrosoftOAuthMailer;
use Mockery\MockInterface;

test('profile information can be updated', function () {
    $this->actingAs($user = User::factory()->create());
    $this->mock(MicrosoftOAuthMailer::class, function (MockInterface $mock) {
        $mock->shouldReceive('sendVerificationCode')->once();
    });

    $response = $this->put('/user/profile-information', [
        'name' => 'Test Name',
        'email' => 'test@example.com',
    ]);

    $response->assertSessionHasNoErrors();
    expect($user->fresh())
        ->name->toEqual('Test Name')
        ->email->toEqual('test@example.com')
        ->email_verified_at->toBeNull();
});
