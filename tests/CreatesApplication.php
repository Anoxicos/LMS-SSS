<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use RuntimeException;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            if (! $app->environment('testing')) {
                throw new RuntimeException('Tests require APP_ENV=testing. Clear any cached application configuration.');
            }

            $config = $app['config'];
            $mysql = $config->get('database.connections.mysql');
            $testDatabase = env('DB_TEST_DATABASE', 'lms_sss_testing');

            if (! is_string($testDatabase) || ! preg_match('/^[a-zA-Z0-9_]+_testing$/D', $testDatabase)
                || strcasecmp($testDatabase, (string) $mysql['database']) === 0) {
                throw new RuntimeException('DB_TEST_DATABASE must be a separate MySQL database with a name ending in _testing.');
            }

            $config->set('database.default', 'mysql');
            $config->set('database.connections.mysql', array_replace($mysql, [
                'url' => null,
                'host' => env('DB_TEST_HOST', $mysql['host']),
                'port' => env('DB_TEST_PORT', $mysql['port']),
                'database' => $testDatabase,
                'username' => env('DB_TEST_USERNAME', 'lms_sss_test'),
                'password' => env('DB_TEST_PASSWORD', ''),
                'unix_socket' => env('DB_TEST_SOCKET', ''),
            ]));
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
