<?php

use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

beforeEach(function () {
    $this->seed([PermissionsSeeder::class, RoleSeeder::class]);
});

test('learner import creates company learners from CSV and Excel', function (string $role, string $format) {
    $company = Company::create(['name' => 'Training Company', 'email' => 'company@example.test']);
    $other = Company::create(['name' => 'Other Company', 'email' => 'other@example.test']);
    $actor = User::factory()->create(['company_id' => $company->id])->assignRole($role);
    $this->actingAs($actor);
    $this->get(route('learners.import.template'))->assertDownload('learners-template.csv');

    $birthday = '1990-04-23';
    $book = new Spreadsheet();
    $book->getActiveSheet()->fromArray([
        ['first_name', 'middle_name', 'last_name', 'passport_number', 'date_of_birth', 'place_of_birth', 'country', 'email', 'role'],
        ['Amal', '', 'Idrissi', '001234', $format === 'csv' ? $birthday : Date::PHPToExcel(new DateTimeImmutable($birthday)), 'Rabat', 'Morocco', 'LEARNER@EXAMPLE.TEST', 'Super-admin'],
    ]);
    $book->createSheet()->setCellValue('A1', 'Ignore this sheet');
    $path = tempnam(sys_get_temp_dir(), 'learner-import');

    try {
        IOFactory::createWriter($book, ucfirst($format))->save($path);
        $this->from(route('learners.index'))->post(route('learners.import'), [
            'file' => new UploadedFile($path, "learners.$format", null, null, true),
            'company_id' => $other->id,
            'role' => 'Super-admin',
        ])->assertRedirect(route('learners.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('importedLearnerCount', 1);
    } finally {
        unlink($path);
    }

    $learner = User::whereEmail('learner@example.test')->sole();
    expect($learner->first_name)->toBe('Amal')
        ->and($learner->passport_number)->toBe('001234')
        ->and($learner->date_of_birth->toDateString())->toBe($birthday)
        ->and($learner->place_of_birth)->toBe('Rabat')
        ->and($learner->country)->toBe('Morocco')
        ->and($learner->company_id)->toBe($role === 'Admin' ? $company->id : $other->id)
        ->and($learner->getRoleNames()->all())->toBe(['Learner']);

    $this->get(route('learners.index'))->assertInertia(fn (Assert $page) => $page
        ->component('learner/indexLearner')
        ->where('users.0.email', 'learner@example.test')
        ->where('importedLearnerCount', 1));
})->with([
    ['Super-admin', 'xlsx'],
    ['Super-admin', 'xls'],
    ['Admin', 'csv'],
]);

test('learner import reports row errors without creating accounts', function () {
    $company = Company::create(['name' => 'Training Company', 'email' => 'company@example.test']);
    $this->actingAs(User::factory()->create(['company_id' => $company->id])->assignRole('Admin'));
    User::factory()->create(['passport_number' => 'CIN99']);

    $file = UploadedFile::fake()->createWithContent('learners.csv', implode("\n", [
        'first_name,last_name,email,passport_number,date_of_birth,place_of_birth',
        'New,Learner,first@example.test,CIN01,1990-04-23,Rabat',
        'Second,Learner,second@example.test,CIN01,1990-04-23,Rabat',
        'Third,Learner,third@example.test,CIN99,1990-04-23,Rabat',
        'Fourth,Learner,fourth@example.test,CIN02,1990-02-31,Rabat',
    ]));

    $this->post(route('learners.import'), ['file' => $file])
        ->assertSessionHasErrors(['rows.3', 'rows.4', 'rows.5']);

    $this->assertDatabaseMissing('users', ['email' => 'first@example.test']);
});

test('learner import denies unauthorized users and admins without a company', function () {
    $trainer = User::factory()->create()->assignRole('Trainer')->givePermissionTo('create learner');
    $admin = User::factory()->create()->assignRole('Admin');

    foreach ([$trainer, $admin] as $user) {
        $this->actingAs($user)->post(route('learners.import'))->assertForbidden();
        $this->get(route('learners.import.template'))->assertForbidden();
    }
});
