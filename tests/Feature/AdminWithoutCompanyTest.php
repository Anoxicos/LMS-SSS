<?php

use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([PermissionsSeeder::class, RoleSeeder::class]);
    $this->payload = fn (User $user) => [
        'first_name' => 'Changed',
        'last_name' => 'Name',
        'passport_number' => 'P-100',
        'email' => $user->email,
        'password' => 'taken-over-password',
        'status' => 'active',
        'date_of_birth' => '1990-01-01',
        'place_of_birth' => 'Rabat',
    ];
});

test('an admin without a usable company cannot reach learners who have no company', function (string $state) {
    $company = Company::create(['name' => 'Archived', 'email' => 'archived@example.test', 'status' => 'active']);
    $admin = User::factory()->create(['company_id' => $state === 'archived' ? $company->id : null])->assignRole('Admin');
    $company->delete();
    $learner = User::factory()->create(['company_id' => $admin->company_id])->assignRole('Learner');
    $password = $learner->password;
    $this->actingAs($admin);

    $this->get(route('learners.index'))->assertForbidden();
    $this->get(route('learners.show', $learner->hashid))->assertForbidden();
    $this->get(route('learners.import.template'))->assertForbidden();
    $this->post(route('learners.store'), ['email' => 'new@example.test'] + ($this->payload)($learner))->assertForbidden();
    $this->post(route('learners.update', $learner->hashid), ($this->payload)($learner))->assertForbidden();
    $this->delete(route('learners.delete', $learner->hashid))->assertForbidden();

    expect($learner->fresh())->not->toBeNull()
        ->password->toBe($password)
        ->first_name->toBe($learner->first_name);
})->with(['none', 'archived']);

test('an admin without a company cannot change users who have no company', function () {
    $role = Role::create(['name' => 'Instructor', 'guard_name' => 'web']);
    $admin = User::factory()->create(['company_id' => null])->assignRole('Admin');
    $admin->givePermissionTo('update user', 'delete user');
    $user = User::factory()->create(['company_id' => null])->assignRole($role);
    $this->actingAs($admin);

    $this->post(route('users.update', $user->hashid), ['role' => 'Instructor'] + ($this->payload)($user))->assertForbidden();
    $this->delete(route('users.delete', $user->hashid));

    expect($user->fresh())->not->toBeNull()->first_name->toBe($user->first_name);
});

test('a company admin still manages only their own learners', function () {
    $company = Company::create(['name' => 'Own', 'email' => 'own@example.test', 'status' => 'active']);
    $admin = User::factory()->create(['company_id' => $company->id])->assignRole('Admin');
    $own = User::factory()->create(['company_id' => $company->id])->assignRole('Learner');
    $unassigned = User::factory()->create(['company_id' => null])->assignRole('Learner');
    $this->actingAs($admin);

    $this->get(route('learners.index'))->assertInertia(fn (Assert $page) => $page
        ->has('users', 1)
        ->where('users.0.id', $own->id));
    $this->get(route('learners.show', $own->hashid))->assertOk();
    $this->get(route('learners.show', $unassigned->hashid))->assertNotFound();
    $this->post(route('learners.update', $unassigned->hashid), ($this->payload)($unassigned))->assertForbidden();
    $this->post(route('learners.update', $own->hashid), ($this->payload)($own))->assertSessionHasNoErrors();

    expect(Hash::check('taken-over-password', $own->fresh()->password))->toBeTrue();
});
