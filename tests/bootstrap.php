<?php

declare(strict_types=1);

// PHPUnit must select test before any application or dependency bootstrap.
if (($_ENV['APP_ENV'] ?? getenv('APP_ENV')) !== 'test') {
    throw new LogicException('Tests require APP_ENV=test. Use phpunit.xml.dist.');
}

// Deliberately do not load .env, .env.local or the developer's Docker env file.
// Force fictitious values in every environment API used by the legacy services.
$testEnvironment = [
    'APP_ENV' => 'test',
    'APP_DEBUG' => '0',
    'APP_SECRET' => 'meteo-test-fake-secret-not-for-production',
    'RAPIDAPI_KEY' => 'meteo-test-fake-key',
    'USERAGENT' => 'MeteoV2-UnitTests-Fake',
    'DATABASE_URL' => 'mysql://test:test@database.invalid:3306/meteo_v2_test?serverVersion=8.0.0',
    'KERNEL_CLASS' => 'App\\Kernel',
    'LOCK_DSN' => 'flock',
    'CORS_ALLOW_ORIGIN' => '^https?://localhost:8085$',
    'WEATHER_CACHE_DIR' => sys_get_temp_dir().'/meteo-v2-unit-tests',
];

foreach ($testEnvironment as $name => $value) {
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
    putenv($name.'='.$value);
}
unset($testEnvironment, $name, $value);

date_default_timezone_set('UTC');

// Composer autoload only: no Symfony Runtime, Kernel, SQL or real HTTP client.
require dirname(__DIR__).'/vendor/autoload.php';
