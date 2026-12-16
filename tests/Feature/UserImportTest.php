<?php

use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([PermissionsSeeder::class, RoleSeeder::class]);
});

test('the user import template downloads with the required headers', function () {
    $this->actingAs(User::factory()->create()->assignRole('Super-admin'));

    $response = $this->get(route('users.import.template'))->assertDownload('users-template.csv');

    $response->assertContent("first_name,last_name,email\r\n");
});

test('user import creates active company accounts from a spreadsheet', function (string $format) {
    $this->actingAs(User::factory()->create()->assignRole('Super-admin'));
    $company = Company::create(['name' => 'Training company', 'email' => 'company@example.test']);
    $book = new Spreadsheet();
    $book->getActiveSheet()->fromArray([
        ['email', 'first_name', 'last_name'],
        ['TRAINEE@EXAMPLE.TEST', 'Élodie', 'Dupont'],
    ]);
    $book->createSheet()->setCellValue('A1', 'Ignore this sheet');
    $path = tempnam(sys_get_temp_dir(), 'user-import');

    try {
        IOFactory::createWriter($book, ucfirst($format))->save($path);

        $this->from(route('users.index'))->post(route('users.import'), [
            'file' => new UploadedFile($path, "users.$format", null, null, true),
            'role' => 'Trainer',
            'company_id' => $company->id,
        ])->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('importedUserCount', 1);
    } finally {
        unlink($path);
    }

    $user = User::whereEmail('trainee@example.test')->sole();
    expect($user->first_name)->toBe('Élodie')
        ->and($user->last_name)->toBe('Dupont')
        ->and($user->company_id)->toBe($company->id)
        ->and($user->status)->toBe('active')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->hasRole('Trainer'))->toBeTrue();
})->with(['csv', 'xls', 'xlsx']);

test('user import reports duplicate and invalid spreadsheet rows without creating users', function () {
    $this->actingAs(User::factory()->create()->assignRole('Super-admin'));
    $company = Company::create(['name' => 'Training company', 'email' => 'company@example.test']);
    User::factory()->create(['email' => 'existing@example.test']);

    $file = UploadedFile::fake()->createWithContent('users.csv', implode("\n", [
        'first_name,last_name,email',
        'First,User,new@example.test',
        'Second,User,NEW@example.test',
        'Third,User,existing@example.test',
        ',User,invalid@example.test',
    ]));

    $this->post(route('users.import'), [
        'file' => $file,
        'role' => 'Trainer',
        'company_id' => $company->id,
    ])->assertSessionHasErrors(['rows.3', 'rows.4', 'rows.5']);

    $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
});

test('company admins can import users for their company with the seeded permissions', function () {
    $company = Company::create(['name' => 'Parent company', 'email' => 'company@example.test']);
    $other = Company::create(['name' => 'Other company', 'email' => 'other@example.test']);
    $admin = User::factory()->create(['company_id' => $company->id])->assignRole('Admin');
    User::factory()->create(['company_id' => $other->id])->assignRole('Trainer');
    $data = [
        'file' => UploadedFile::fake()->createWithContent('users.csv', "first_name,last_name,email\nNew,User,new@example.test"),
        'role' => 'Admin',
        'company_id' => $other->id,
    ];

    $this->actingAs($admin);
    $this->get(route('users.index'))->assertInertia(fn (Assert $page) => $page
        ->component('users/indexUser')
        ->where('auth.user.permissions', fn ($permissions) => $permissions->contains('import user')
            && !$permissions->contains('create user'))
        ->has('companies', 1)
        ->where('companies.0.id', $company->id)
        ->has('users', 0));
    $this->get(route('users.import.template'))->assertOk()->assertDownload('users-template.csv');

    $this->post(route('users.import'), $data)->assertSessionHasErrors('role');
    $this->from(route('users.index'))->post(route('users.import'), array_replace($data, ['role' => 'Trainer']))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect(User::whereEmail('new@example.test')->sole()->company_id)->toBe($company->id);

    $this->get(route('users.index'))->assertInertia(fn (Assert $page) => $page
        ->has('users', 1)
        ->where('users.0.email', 'new@example.test'));
});

test('user import denies other roles and company admins without a company', function () {
    $trainer = User::factory()->create()->assignRole('Trainer')->givePermissionTo('import user');
    $admin = User::factory()->create()->assignRole('Admin');

    foreach ([$trainer, $admin] as $user) {
        $this->actingAs($user)->post(route('users.import'))->assertForbidden();
        $this->get(route('users.import.template'))->assertForbidden();
    }
});

test('the import migration grants access to existing company admins', function () {
    $role = Role::findByName('Admin');
    $role->revokePermissionTo('import user');

    $migration = require database_path('migrations/2026_12_08_000001_enable_user_import_for_company_admins.php');
    $migration->up();

    expect($role->refresh()->hasPermissionTo('import user'))->toBeTrue();
});
