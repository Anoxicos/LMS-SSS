#!/usr/bin/env bash
set -euo pipefail

fail() {
    printf 'Deployment stopped: %s\n' "$*" >&2
    exit 1
}

[[ $# -eq 2 ]] || fail 'Expected application directory and commit SHA.'
app_path=$1
target=$2
[[ $app_path = /* && $app_path != / ]] || fail 'Use an absolute application directory.'
[[ $target =~ ^[a-f0-9]{40}$ ]] || fail 'Invalid commit SHA.'
[[ $(id -u) != 0 ]] || fail 'Use a non-root deployment account.'

cd "$app_path"
for command in git php composer npm node flock gzip mktemp; do
    command -v "$command" >/dev/null || fail "Missing required command: $command"
done
if command -v mariadb-dump >/dev/null; then
    dump_command=mariadb-dump
elif command -v mysqldump >/dev/null; then
    dump_command=mysqldump
else
    fail 'Install the MySQL or MariaDB client backup tool.'
fi

[[ -f artisan && -f .env && -f vendor/autoload.php ]] || fail 'Existing Laravel installation, .env and vendor dependencies are required.'
[[ $(git rev-parse --show-toplevel) == "$(pwd -P)" ]] || fail 'The application path must be the Git repository root.'
[[ $(git branch --show-current) == main ]] || fail 'The production checkout must be on main.'
exec 9>"$(git rev-parse --git-path lms-deploy.lock)"
flock -n 9 || fail 'Another deployment is running.'
git diff --quiet && git diff --cached --quiet || fail 'The VPS has modified tracked files. Review and resolve them before deployment.'
[[ ! -f storage/framework/down ]] || fail 'The site is already in maintenance mode. Investigate before retrying.'
[[ ! -e public/storage || -L public/storage ]] || fail 'public/storage is not a symlink. Resolve it without deleting uploaded content.'
if [[ -L public/storage ]]; then
    [[ $(readlink -f public/storage) == "$(readlink -f storage/app/public)" ]] || fail 'public/storage points to an unexpected directory.'
fi

export GIT_TERMINAL_PROMPT=0
git fetch --no-tags origin main
git merge-base --is-ancestor "$target" FETCH_HEAD || fail 'The requested commit is not part of origin/main.'
current=$(git rev-parse HEAD)
if [[ $current != "$target" ]] && git merge-base --is-ancestor "$target" "$current"; then
    printf 'Skipping older commit %s; %s is already deployed.\n' "$target" "$current"
    exit 0
fi
git merge-base --is-ancestor "$current" "$target" || fail 'Production has diverged from the tested commit; refusing to overwrite it.'

if [[ -d storage/app/public/passports ]] && [[ -n $(find storage/app/public/passports -type f -print -quit) ]]; then
    fail 'Legacy public passports require the one-time private storage upgrade in SETUP.md before automated deployment.'
fi

backup_dir="$HOME/.local/state/lms/backups"
mkdir -p "$backup_dir"
chmod 700 "$backup_dir"
options_file=$(mktemp)
partial_backup=''
maintenance=0
changed=0

cleanup() {
    status=$?
    rm -f -- "$options_file"
    if [[ -n $partial_backup ]]; then
        rm -f -- "$partial_backup"
    fi
    if (( status != 0 && maintenance == 1 )); then
        if (( changed == 0 )); then
            php artisan up </dev/null || printf 'Could not leave maintenance mode. Check the VPS.\n' >&2
        else
            printf 'Deployment failed after changes began. The site remains in maintenance mode. Review the logs and backup before restoring service.\n' >&2
        fi
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
chmod 600 "$options_file"

database=$(LMS_MYSQL_OPTIONS_FILE="$options_file" php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (!$app->environment('production') || config('app.debug')) {
    fwrite(STDERR, "Set APP_ENV=production and APP_DEBUG=false before deploying.\n");
    exit(1);
}

$db = config('database.connections.mysql');
$name = $db['database'] ?? '';
if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*$/D', $name) || str_ends_with(strtolower($name), '_testing')) {
    fwrite(STDERR, "Unexpected production database name.\n");
    exit(1);
}

$config = ['user' => $db['username'], 'password' => $db['password']];
if (!empty($db['unix_socket'])) {
    $config['socket'] = $db['unix_socket'];
} else {
    $config['host'] = $db['host'];
    $config['port'] = $db['port'];
}
if (!empty($db['options'][PDO::MYSQL_ATTR_SSL_CA])) {
    $config['ssl-ca'] = $db['options'][PDO::MYSQL_ATTR_SSL_CA];
}
$contents = "[client]\n";
foreach ($config as $key => $value) {
    $escaped = strtr((string) $value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);
    $contents .= $key . '="' . $escaped . '"' . "\n";
}
if (file_put_contents(getenv('LMS_MYSQL_OPTIONS_FILE'), $contents) === false) {
    exit(1);
}
echo $name;
PHP
)
[[ $database =~ ^[A-Za-z0-9_][A-Za-z0-9_-]*$ ]] || fail 'Could not identify production database.'

printf 'Deploying %s (previous commit %s).\n' "$target" "$current"
php artisan down --render='errors::503'
maintenance=1

partial_backup=$(mktemp "$backup_dir/$database-$(date -u +%Y%m%dT%H%M%SZ)-${current:0:12}.XXXXXX")
"$dump_command" --defaults-file="$options_file" --single-transaction --quick --no-tablespaces --hex-blob --databases "$database" | gzip -c > "$partial_backup"
gzip -t "$partial_backup"
[[ -s $partial_backup ]] || fail 'Database backup is empty.'
backup_file="$partial_backup.sql.gz"
mv -- "$partial_backup" "$backup_file"
partial_backup=''
printf 'Database backup saved: %s\n' "$backup_file"
rm -f -- "$options_file"

changed=1
php artisan config:clear
git merge --ff-only "$target"
[[ $(git rev-parse HEAD) == "$target" ]] || fail 'The deployed commit does not match the tested commit.'

composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress </dev/null
npm ci --no-audit --no-fund --include=dev </dev/null
npm run build </dev/null
[[ -s public/build/manifest.json ]] || fail 'Vite production manifest is missing.'
rm -f -- public/hot

php artisan migrate --force --no-interaction
if [[ -f app/Console/Commands/PrivatizeTrainingAssets.php ]]; then
    php artisan training:privatize-assets --no-interaction
fi
if [[ ! -L public/storage ]]; then
    php artisan storage:link --no-interaction
fi
php artisan route:clear
php artisan view:clear
php artisan config:cache
php artisan queue:restart
php artisan up
maintenance=0
printf 'Deployment completed successfully: %s\n' "$target"
