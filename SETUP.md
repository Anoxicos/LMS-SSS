# Local setup
This Laravel 10 application uses Vue 3, Inertia, Vite, and MySQL. Composer manages PHP dependencies and npm manages frontend dependencies.
## Requirements
- PHP 8.1 or newer, with Composer
- Node.js and npm
- MySQL, with PHP's `pdo_mysql` extension
- PHP extensions required by Laravel and the installed packages, including `fileinfo`, `mbstring`, `openssl`, `pdo`, `tokenizer`, `xml`, `zip`, and `gd`
## Install
From the repository root:   
```sh
composer install
npm install
```

Start MySQL and create the application database. The example configuration uses `velzon_inertia`.

```sql
CREATE DATABASE IF NOT EXISTS velzon_inertia CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Create the local environment file:

```sh
cp .env.example .env
```

On Windows PowerShell, use `Copy-Item .env.example .env` instead. Edit `.env` and set `APP_NAME`, `APP_URL`, and `DB_CONNECTION=mysql`. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` to match your MySQL server and account. `.env.example` uses the standard MySQL port `3306`. Use the port MySQL actually listens on, such as `3307` for a local instance configured on that port.

Generate the application key, run migrations, and expose uploaded public files:

```sh
php artisan key:generate
php artisan config:clear
php artisan migrate
php artisan storage:link
```

The session driver in `.env.example` is `database`; the migrations create the session table. If you switch to a non-database session driver, update `SESSION_DRIVER` accordingly.

## Seed baseline data and create an admin

On a fresh local database, seed the roles, permissions, and accreditation records.

```sh
php artisan db:seed
```

Create an administrator with a private password using Tinker:

```sh
php artisan tinker
```

Then enter:

```php
$user = App\Models\User::create([
    'first_name' => 'Admin',
    'last_name' => 'User',
    'email' => 'admin@example.test',
    'email_verified_at' => now(),
    'password' => Illuminate\Support\Facades\Hash::make('replace-with-a-private-password'),
]);
$user->assignRole('Super-admin');
```
         
Use an email and password appropriate for your local environment. The app requires verified email for its authenticated routes.

## Run the app

In separate terminals, start Vite and Laravel:

```sh
npm run dev
```

```sh
php artisan serve
```

Open the URL printed by `artisan serve` (normally `http://127.0.0.1:8000`). For a production-style frontend build, run `npm run build` and serve Laravel through a web server with `public/` as its document root.

SCORM accepts ZIPs up to 500 MiB. Set `upload_max_filesize = 500M` and `post_max_size = 520M` in the PHP configuration used by the web server. The POST limit leaves room for a syllabus, a cover image, and multipart fields. Apply a matching request limit at any reverse proxy and restart PHP after changing its configuration.

### Upgrade company training

Run `php artisan migrate` to capture the current course and exam content for existing enrollments. Run `php artisan training:privatize-assets` during the same maintenance window to move existing SCORM packages, slide attachments, and voice-overs behind authenticated training routes. The command verifies each private copy before removing its public copy and can be rerun after an interruption.

### Windows preview with MySQL

Start your MySQL server and configure `.env` as described above. From the project root, use the bundled PHP runtime in PowerShell.

```powershell
$phpPath = '.\storage\local-runtime\php\php.exe'
& $phpPath -m | Select-String '^pdo_mysql$'
& $phpPath artisan config:clear
& $phpPath artisan migrate
& $phpPath artisan serve --no-reload
```

In a second terminal, run `npm run dev -- --host 127.0.0.1 --port 5173`, then open `http://127.0.0.1:8000`. Keep both terminal processes running.

To add demo companies and learners to a local MySQL database, run the baseline seed first, then run `php artisan db:seed --class=DemoWorkspaceSeeder`.

## Optional integrations

- Email verification uses Microsoft 365 OAuth mail configuration in `config/services.php`. Configure `MICROSOFT_TENANT_ID`, `MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_MAIL_USERNAME`, and `MICROSOFT_MAIL_FROM` in `.env` to send real mail. Without these credentials, use the log mailer for local development (`MAIL_MAILER=log`) and inspect `storage/logs/laravel.log`.
- Voice-over generation and Pusher broadcasting require their respective external service credentials. They are not needed for the basic local boot.
- Course media and SCORM uploads use Laravel's public storage disk. `php artisan storage:link` makes those uploads available through `public/storage`.

## Useful commands

```sh
php artisan route:list
php artisan migrate:status
npm run build
```

## Run tests with MySQL

Create a dedicated test database and grant a dedicated test account privileges on that database. The test suite uses `RefreshDatabase`, which can drop and rebuild tables in the test schema. The database name must end in `_testing` and differ from the application database.

```sql
CREATE DATABASE IF NOT EXISTS lms_sss_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Set `DB_TEST_PASSWORD` to your test account’s password. The defaults are `DB_TEST_DATABASE=lms_sss_testing` and `DB_TEST_USERNAME=lms_sss_test`. Set `DB_TEST_HOST` and `DB_TEST_PORT` if the test database is on a different host or port from the app. You can export these values in your shell or keep them in a private `.env.testing` file copied from `.env`.

```sh
php artisan test
```

On Windows, use `& .\storage\local-runtime\php\php.exe artisan test` if the PHP on your `PATH` does not load `pdo_mysql`.

## Project map

- `routes/web.php`: public, learner, and authenticated application routes
- `app/Http/Controllers/`: request handling and LMS workflows
- `app/Models/`: Eloquent entities
- `database/migrations/`: database schema history
- `database/seeders/`: roles, permissions, and accreditation seed data
- `resources/js/Pages/`: Inertia/Vue screens
- `resources/js/app.js`, `vite.config.js`: Vue/Vite entry and build configuration
- `storage/app/public/`: uploaded course assets and SCORM content
