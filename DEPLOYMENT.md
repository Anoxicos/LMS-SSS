# LMS CI/CD on a VPS

The workflow in `.github/workflows/ci-cd.yml` runs on pushes to `main`, pull requests targeting `main`, and manual runs from GitHub Actions. It installs the locked PHP and JavaScript dependencies, builds the Vue frontend, and runs the Laravel/Pest tests using a disposable MySQL database. Production deployment is disabled until explicitly enabled.

## 1. Prepare the VPS

The deployment script assumes an existing Linux installation of LMS in a Git checkout on `main`, not a project uploaded as a ZIP or an application running in a container.

- Install Git, PHP 8.3 with the application's required extensions, Composer 2, Node.js 22, npm, `flock`, `gzip`, and a MySQL-compatible `mysqldump` or `mariadb-dump` client.
- Use an existing non-root deployment account with write access to the Git checkout, `vendor`, `node_modules`, `public/build`, `storage` and `bootstrap/cache`. Configure shared ownership or group permissions with the web server for Laravel's writable directories. Do not make them world-writable.
- Keep Nginx or Apache configured to serve the application's `public/` directory, not the repository root.
- Keep the existing `.env` on the VPS unchanged, except for any intentional production configuration updates. Set `APP_ENV=production` and `APP_DEBUG=false`. Retain the existing `APP_KEY` and production database credentials.
- Ensure `git fetch origin main` succeeds without an interactive prompt. For a private repository, configure a read-only GitHub deploy key on the VPS separately from the workflow's SSH access key.
- The VPS must be able to download Composer and npm dependencies. Ensure the PHP web process uses a PHP version compatible with the locked dependencies, and that it reloads changed PHP code. If PHP's OPcache timestamp validation is disabled, configure a controlled PHP-FPM reload before enabling automatic deployment.
- If queues run asynchronously, keep workers under a process supervisor. `queue:restart` requests a graceful worker restart; it does not start a supervisor or provision a new queue worker.

Check the installation as your deployment account:

```bash
cd /var/www/lms    # Replace with the real LMS application directory.
git status --short
git branch --show-current
git fetch origin main
php -v
composer --version
node --version
npm --version
php artisan migrate:status
```

The tracked Git working tree must be clean. Do not discard production-only changes just to satisfy this check; review them and incorporate the intended changes into the repository first. If LMS was uploaded manually rather than cloned, prepare and verify a matching Git checkout while preserving the existing database, `.env`, and uploaded files.

Before the first automated deployment, take an independent backup of the database, `.env`, and all uploaded files. Follow the existing learner passport private-storage upgrade in [SETUP.md](SETUP.md) if applicable. The deployment script refuses to proceed if old passport files are still in public storage. It runs the existing `training:privatize-assets` command after migrations, which verifies copies before removing old public copies. Treat this as a storage migration when upgrading an older LMS version.

## 2. Give GitHub Actions SSH access

Create a dedicated ED25519 SSH key pair on a trusted administration machine for this deployment, separate from your personal key:

```bash
ssh-keygen -t ed25519 -f lms-github-actions -C "lms-github-actions"
```

Use an empty passphrase for this dedicated noninteractive key. Add only its **public** key (`lms-github-actions.pub`) to the deployment account's `~/.ssh/authorized_keys` on the VPS. Restrict that key as appropriate, for example with the `restrict` authorized-keys option. Test login as the deployment account. Keep the private key outside the repository.

Obtain the VPS SSH host key using a trusted server console or compare the fingerprint with the provider's console before trusting it. On the VPS console, an ED25519 host key fingerprint can be displayed with:

```bash
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
```

From a trusted machine, collect the corresponding known-hosts entry (replace the hostname and SSH port):

```bash
ssh-keyscan -t ed25519 -p 22 YOUR_VPS_HOST > lms-known-hosts
ssh-keygen -lf lms-known-hosts
```

Only use the collected entry after the fingerprint matches. Do not disable SSH host-key verification. Ensure the VPS firewall allows the intended SSH connection; the GitHub-hosted runner's outbound addresses can change. Do not expose MySQL to the internet for CI.

## 3. Configure the GitHub repository

Open `Anoxicos/LMS-SSS` on GitHub, then **Settings > Secrets and variables > Actions**. Create the following repository secrets and variables.

### Secrets

| Name | Value |
| --- | --- |
| `VPS_SSH_KEY` | The complete dedicated private SSH key, including the BEGIN/END lines. |
| `VPS_KNOWN_HOSTS` | The host-key entry verified in step 2. |

### Variables

| Name | Example / purpose |
| --- | --- |
| `VPS_HOST` | VPS hostname or IPv4 address, without a URL scheme. |
| `VPS_USER` | Non-root deployment account. |
| `VPS_PORT` | `22` (optional; defaults to 22). |
| `VPS_APP_PATH` | `/var/www/lms` (replace with the existing absolute Git checkout path; no spaces). |
| `VPS_HEALTHCHECK_URL` | A public HTTPS LMS URL, such as `https://safeskyacademy.com/login`, that returns a successful response (recommended). |
| `VPS_DEPLOY_ENABLED` | `false` initially; set to `true` only after completing the checks and backups. |

No production database credentials are needed in GitHub Actions. The deployment reads the Laravel application's effective MySQL configuration on the VPS to create a local backup. The CI credentials in the workflow are only for the disposable MySQL service.

Protect `main` with the **Build and test LMS** required status check once it has appeared on GitHub, and restrict who can merge changes or modify repository secrets and workflow files.

## 4. Activate and deploy

Commit the CI/CD files and push them to `main` or open a pull request. First confirm the **Build and test LMS** job succeeds in the repository's Actions tab. Review any test failures before continuing.

After verifying the VPS setup, set `VPS_DEPLOY_ENABLED` to `true`. Open **Actions > LMS CI/CD > Run workflow**, select `main`, and start the first deployment. Monitor both jobs and verify the live application, including login, uploaded assets and the learner experience.

For subsequent releases, commit and push changes to `main`:

```bash
git push origin main
```

A failed CI job prevents deployment. A pull request runs CI but never deploys. Manual runs from branches other than `main` also cannot deploy. Set `VPS_DEPLOY_ENABLED` back to `false` to skip future deployment jobs; this does not interrupt a deployment that is already running.

## 5. What happens during release

1. The VPS confirms the exact tested commit belongs to `origin/main`, the checkout can be fast-forwarded without overwriting tracked changes, and no other deployment is active.
2. Laravel enters maintenance mode. The script creates a compressed MySQL backup in `~/.local/state/lms/backups/` (outside the web root, with restricted file permissions). It stops before changing code if backup fails.
3. It fast-forwards to the exact tested commit, installs production Composer dependencies, installs locked npm dependencies, and rebuilds Vite using the VPS environment. It does not reset or clean the repository, regenerate the application key, seed the database, or use `migrate:fresh`.
4. It runs pending Laravel migrations and the verified training-asset storage upgrade, restores the public storage symlink if absent, refreshes Laravel caches, signals queue workers to restart, and exits maintenance mode.
5. GitHub checks the configured public HTTPS URL, if provided.

## 6. Failure and recovery

This is an in-place deployment, not a zero-downtime or atomic release switch. The site is in maintenance mode while installation, compilation and migrations run. The VPS needs adequate memory and disk space for dependency installation, frontend compilation and database backups.

- If CI fails, production remains unchanged.
- If the backup or a check fails before code changes begin, the previous application can remain or return online.
- If a command fails after deployment changes begin, the script intentionally leaves Laravel in maintenance mode. Inspect the Actions logs and the VPS before restoring service. Do not run `migrate:rollback` blindly: production data and file-storage changes may not be reversible.
- If the HTTPS check fails after Laravel is brought online, the workflow reports a failure. Investigate the application and web server; it does not automatically roll back.

For a code-only failure, identify the previous commit from the deployment log, inspect compatibility with the current database and storage, restore a known working code version/dependencies/build, and verify it before running `php artisan up`. For a database or storage failure, preserve the failed release's state and use the verified pre-deployment backups under a deliberate recovery plan. Do not automatically overwrite production with a database dump after users may have added new data.

Database backups are retained locally until explicitly removed. Configure a separate secure off-site backup and retention policy, monitor free disk space, and periodically test restoration. Local dumps do not contain learner uploads or the `.env` file; those require independent backups.
