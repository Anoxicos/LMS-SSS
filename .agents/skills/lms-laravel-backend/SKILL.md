---
name: lms-laravel-backend
description: Design, implement, debug, and review backend changes in LMS-SSS on Laravel 10 and PHP 8.1. Use for authorization, enrollment and request workflows, course progress, Eloquent and MySQL changes, Inertia response contracts, and Pest 2 feature tests.
---

# LMS Laravel backend

Use `composer.json` and `composer.lock` to check compatibility. Keep changes compatible with Laravel 10 and the PHP 8.1 minimum. Use Laravel 10 conventions such as `scopePublished()` and the `$casts` property when adding model scopes or casts. Follow the existing Jetstream, Fortify, Sanctum, Spatie Permission, and Inertia integrations.

## Trace the existing behavior

- Start with `routes/web.php` or `routes/api.php`. Follow the route through middleware, controller validation, model relationships, and response. Check callers before changing named routes, hashid parameters, redirects, flash messages, or Inertia props.
- For access changes, inspect `app/Http/Kernel.php`, the middleware implementation, and `database/seeders/RoleSeeder.php`. Check both the route permission and access to the specific company, enrollment, or course. A decoded hashid identifies a record. Resolve it within the actor's authorized scope. Test the denied path using the status or redirect the route actually promises.
- For enrollment, company or individual request decisions, and progress updates, trace related writes and side effects. Identify the allowed state transitions and what should happen on repeat submission. When duplicates or concurrent transitions matter, enforce the invariant with a suitable database constraint, conditional update, or lock inside a transaction. Dispatch jobs or send notifications after commit when they depend on committed state.

## Data and operational changes

- Check existing migrations and model relationships before altering tables. Keep schema changes compatible with existing records and plan backfills or staged constraints when needed. Evaluate locks and table size before large MySQL changes.
- For list and export endpoints, inspect how relationships are loaded and which filters, sorting, and pagination callers rely on. Investigate N+1 queries and use the actual query shape to justify indexes. Check memory use before loading large export datasets.
- Check `config/queue.php` and the intended environment before relying on asynchronous execution. `.env.example` uses the `sync` driver, so dispatch may execute inline. Reuse the application's existing jobs and integrations where they fit.

## Verify through the normal entry point

- Use the nearby tests in `tests/Feature`, including `SuperAdminBackendTest.php` for admin flows and `LearnerRegistrationTest.php` for learner registration. `tests/Pest.php` applies `RefreshDatabase` to feature tests. Cover the changed behavior and relevant denied, repeated, or invalid requests when they can regress.
- Run focused tests with `php artisan test --filter=TestName`. For Windows runtime setup, see `SETUP.md`. Use `php artisan route:list` to check changed routes when routing or middleware is part of the change.
- `phpunit.xml` forces in-memory SQLite. For changes that depend on MySQL behavior such as locking, collations, or engine-specific DDL, verify against a disposable MySQL database when available and state what was verified.

Adapted for LMS-SSS from the workflow in [Laravel Specialist](https://jeffallan.github.io/claude-skills/skills/backend/laravel-specialist/).
