<?php

declare(strict_types=1);

use App\Kernel;
use Doctrine\ORM\Tools\SchemaValidator;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$manager = $kernel->getContainer()->get('doctrine')->getManager();
$configuration = $manager->getConnection()->getConfiguration();
$previousFilter = $configuration->getSchemaAssetsFilter();

// These tables are managed through migrations and DBAL.
$unmappedTables = [
    'contract_history_events',
    'doctrine_migration_versions',
    'personal_calendar_completions',
    'role_calendar_completions',
    'role_calendar_events',
    'service_settings',
    'user_preferences',
];
$configuration->setSchemaAssetsFilter(static function (string $name) use ($previousFilter, $unmappedTables): bool {
    $table = str_starts_with($name, 'public.') ? substr($name, strlen('public.')) : $name;

    return !in_array($table, $unmappedTables, true) && (null === $previousFilter || $previousFilter($name));
});

$validator = new SchemaValidator($manager);
$mappingErrors = $validator->validateMapping();
$schemaDifferences = $validator->getUpdateSchemaList();

foreach ($mappingErrors as $entity => $errors) {
    fwrite(STDERR, $entity."\n".implode("\n", $errors)."\n");
}
foreach ($schemaDifferences as $difference) {
    fwrite(STDERR, $difference."\n");
}

if ([] !== $mappingErrors || [] !== $schemaDifferences) {
    exit(1);
}

fwrite(STDOUT, "Doctrine ORM mapping and test database schema match.\n");
