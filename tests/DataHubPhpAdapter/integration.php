<?php
declare(strict_types=1);

// Opt-in integration check against an installed application (bundle enabled, migrations run).
// Run inside the application container: php packages/data-hub-php-adapter/tests/DataHubPhpAdapter/integration.php --live-app
// Creates a temporary php configuration and API client, runs real export processes and removes everything afterwards.
require dirname(__DIR__) . '/bootstrap.php';

use Pimcore\Bundle\DataHubBundle\Configuration;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientConfig;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientRepository;
use Watza\DataHubPhpAdapterBundle\Export\ExportSettings;
use Watza\DataHubPhpAdapterBundle\Export\ObjectSelection;
use Watza\DataHubPhpAdapterBundle\Run\ExportFiles;
use Watza\DataHubPhpAdapterBundle\Run\ExportProcessRunner;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;

if (!in_array('--live-app', $argv, true)) {
    throw new RuntimeException('Run inside the application container with --live-app.');
}

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$kernel = Pimcore\Bootstrap::startupCli();
$container = $kernel->getContainer();

// The bundle services are private, so the collaborators are built directly
$runs = new RunRepository(Pimcore\Db::get());
$files = new ExportFiles($kernel->getProjectDir() . '/var/data-hub-php-adapter/exports');
$runner = new ExportProcessRunner($runs, $files, new Psr\Log\NullLogger(), $kernel->getProjectDir(), $kernel->getEnvironment());
$clients = new ApiClientRepository(Pimcore\Db::get(), new Watza\DataHubPhpAdapterBundle\Client\CredentialCipher($container->getParameter('pimcore.encryption.secret')));

$name = 'zz-integration-' . bin2hex(random_bytes(3));
$client = 'zz-integration-' . bin2hex(random_bytes(3));

$save = static function (string $code, string $format = ExportSettings::FORMAT_CSV) use ($name): void {
    $configuration = Configuration::getByName($name) ?? new Configuration('php', '', $name);
    $data = $configuration->getConfiguration() ?: [];
    $data['general'] = ['type' => 'php', 'name' => $name, 'active' => true];
    $data['php'] = (new ExportSettings(code: $code, format: $format, objects: new ObjectSelection()))->toArray();
    $configuration->setConfiguration($data);
    $configuration->save();
    Watza\DataHubPhpAdapterBundle\Support\DataHubConfigurationCache::reset();
};
$run = static function () use ($runs, $runner, $name): array {
    $id = $runs->create($name, RunRepository::TRIGGER_MANUAL);
    $runs->claim($id);

    return $runner->run($id, 120);
};

try {
    // Rows from code, written as CSV in a separate process
    $save("\$context->log('integration');\nyield ['a' => 1, 'b' => 'x'];\nyield ['a' => 2, 'b' => 'y'];");
    $result = $run();
    $check($result['status'] === RunRepository::STATUS_SUCCEEDED, 'Export failed: ' . ($result['error'] ?? ''));
    $check((int) $result['row_count'] === 2, 'Row count mismatch.');
    $check(file_get_contents($files->path((string) $result['file_name'])) === "\u{FEFF}a;b\n1;x\n2;y\n", 'CSV content mismatch.');
    $check(str_contains((string) $result['log'], 'integration'), 'Log missing.');

    // Exceptions are reported with the line of the stored code
    $save("yield ['a' => 1];\n\nthrow new RuntimeException('integration failure');");
    $result = $run();
    $check($result['status'] === RunRepository::STATUS_FAILED && str_contains((string) $result['error'], 'integration failure (line 3)'), 'Exception mismatch: ' . $result['error']);

    // API clients are resolved inside the export process
    $clients->save(new ApiClientConfig($client, 'Integration', 'https://example.invalid', ApiClientConfig::AUTH_BEARER, credentials: ['token' => 't']), 'integration');
    $save("\$http = \$context->client('$client');\nyield ['client' => \$http instanceof Symfony\\Contracts\\HttpClient\\HttpClientInterface];", ExportSettings::FORMAT_NONE);
    $result = $run();
    $check($result['status'] === RunRepository::STATUS_SUCCEEDED && $result['file_name'] === null, 'Client export failed: ' . ($result['error'] ?? ''));

    echo "Data Hub PHP adapter integration checks passed.\n";
} finally {
    Configuration::getByName($name)?->delete();
    $files->delete($runs->deleteForConfiguration($name));
    @rmdir($files->path($name));
    $clients->delete($client);
}
