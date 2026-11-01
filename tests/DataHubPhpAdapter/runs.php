<?php
declare(strict_types=1);

// Run history, process isolation and scheduling, without a Pimcore installation: the run table lives in
// SQLite and a fake bin/console stands in for the export process (pattern from the Command Center tests).
require dirname(__DIR__) . '/bootstrap.php';

use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Watza\DataHubPhpAdapterBundle\Run\ExportFiles;
use Watza\DataHubPhpAdapterBundle\Run\ExportProcessRunner;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;
use Watza\DataHubPhpAdapterBundle\Scheduler\TickHandler;

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$directory = sys_get_temp_dir() . '/data-hub-php-adapter-runs-' . bin2hex(random_bytes(6));
mkdir($directory . '/bin', 0777, true);
$database = $directory . '/runs.sqlite';

$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $database]);
$connection->executeStatement('CREATE TABLE `' . RunRepository::TABLE . '` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `configuration` TEXT NOT NULL, `trigger_type` TEXT NOT NULL,
    `status` TEXT NOT NULL, `user_id` INTEGER NULL, `parameters` TEXT NULL, `created_at` INTEGER NOT NULL,
    `started_at` INTEGER NULL, `finished_at` INTEGER NULL, `row_count` INTEGER NULL, `file_name` TEXT NULL,
    `file_size` INTEGER NULL, `error` TEXT NULL, `log` TEXT NULL)');
$runs = new RunRepository($connection);
$files = new ExportFiles($directory . '/exports');

// Queue, claim, results
$first = $runs->create('feed', RunRepository::TRIGGER_MANUAL, 7, ['a' => 1]);
$second = $runs->create('feed', RunRepository::TRIGGER_SCHEDULE);
$check($runs->hasActive('feed') && !$runs->hasActive('other'), 'Active run detection mismatch.');
$claimed = $runs->claimNextQueued();
$check($claimed !== null && (int) $claimed['id'] === $first && $claimed['status'] === RunRepository::STATUS_RUNNING, 'Oldest queued run must be claimed first.');
$check(!$runs->claim($first), 'A running run must not be claimed twice.');
$check(json_decode((string) $claimed['parameters'], true) === ['a' => 1] && (int) $claimed['user_id'] === 7, 'Run data mismatch.');

$runs->markSucceeded($first, 'feed/1.csv', 12, 3, ['line']);
$runs->markFailed($first, 'late failure');
$check($runs->get($first)['status'] === RunRepository::STATUS_SUCCEEDED, 'A late failure must not overwrite a finished run.');
$check($runs->lastCreatedAt('feed', RunRepository::TRIGGER_SCHEDULE) !== null && $runs->lastCreatedAt('feed', 'http') === null, 'lastCreatedAt mismatch.');

// Stale runs (crashed worker) are failed
$runs->claim($second);
$connection->executeStatement('UPDATE `' . RunRepository::TABLE . '` SET `started_at` = ? WHERE `id` = ?', [time() - 1000, $second]);
$runs->failStale(500);
$check($runs->get($second)['status'] === RunRepository::STATUS_FAILED, 'Stale run was not failed.');
$check(!$runs->hasActive('feed'), 'No active run expected.');

// Pruning keeps the newest finished runs and returns the files of the removed ones
foreach (range(1, 4) as $i) {
    $id = $runs->create('prune', RunRepository::TRIGGER_MANUAL);
    $runs->claim($id);
    $runs->markSucceeded($id, "prune/$id.csv", 1, 1, []);
}
$removed = $runs->prune('prune', 2);
$check(count($removed) === 2 && count($runs->latest('prune')) === 2, 'Prune mismatch.');

// Process runner with a fake bin/console: the mode is chosen by an environment variable
file_put_contents($directory . '/bin/console', <<<'PHP'
<?php
[$runId] = array_slice($argv, 2, 1);
$pdo = new PDO('sqlite:' . getenv('TEST_RUNS_DATABASE'));
switch (getenv('TEST_EXPORT_MODE')) {
    case 'success':
        @mkdir(getenv('TEST_EXPORT_DIR') . '/feed', 0777, true);
        file_put_contents(getenv('TEST_EXPORT_DIR') . "/feed/$runId.csv", "a\n1\n");
        $pdo->prepare("UPDATE data_hub_php_adapter_run SET status = 'succeeded', file_name = ?, row_count = 1 WHERE id = ?")
            ->execute(["feed/$runId.csv", $runId]);
        exit(0);
    case 'fatal':
        @mkdir(getenv('TEST_EXPORT_DIR') . '/feed', 0777, true);
        file_put_contents(getenv('TEST_EXPORT_DIR') . "/feed/$runId.csv", 'partial');
        fwrite(STDERR, 'PHP Fatal error:  Cannot redeclare function twice() (previously declared in /tmp/cache/data_hub_php_adapter/'
            . str_repeat('ab', 32) . ".php:2) in /tmp/cache/data_hub_php_adapter/" . str_repeat('ab', 32) . ".php on line 3\n");
        exit(255);
    case 'slow':
        sleep(5);
        exit(0);
}
PHP);

// Symfony Process only passes variables that are also in $_SERVER/$_ENV to the child process
$env = static function (string $name, string $value): void {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
};
$env('TEST_RUNS_DATABASE', $database);
$env('TEST_EXPORT_DIR', $directory . '/exports');
$runner = new ExportProcessRunner($runs, $files, new NullLogger(), $directory, 'test');
$start = static function () use ($runs): int {
    $id = $runs->create('feed', RunRepository::TRIGGER_HTTP);
    $runs->claim($id);

    return $id;
};

$env('TEST_EXPORT_MODE', 'success');
$id = $start();
$run = $runner->run($id, 30);
$check($run['status'] === RunRepository::STATUS_SUCCEEDED && is_file($files->path("feed/$id.csv")), 'Successful process run mismatch.');

$env('TEST_EXPORT_MODE', 'fatal');
$id = $start();
$run = $runner->run($id, 30);
$check($run['status'] === RunRepository::STATUS_FAILED, 'Fatal error must fail the run.');
$check(
    $run['error'] === 'PHP fatal error: Cannot redeclare function twice() (previously declared in line 1) in line 2',
    'Fatal error message not mapped to code lines: ' . $run['error']
);
$check(!is_file($files->path("feed/$id.csv")), 'Partial file of a crashed run was not removed.');

$env('TEST_EXPORT_MODE', 'slow');
$id = $start();
$run = $runner->run($id, 1);
$check($run['status'] === RunRepository::STATUS_FAILED && str_contains((string) $run['error'], 'time limit of 1 seconds'), 'Timeout mismatch: ' . $run['error']);

// Export files never leave their directory
try {
    $files->path('../etc/passwd');
    throw new LogicException('Path traversal accepted.');
} catch (InvalidArgumentException) {
}
$check($files->downloadName('feed', 1793534400, 'feed/9.csv') === 'feed-' . date('Ymd-His', 1793534400) . '.csv', 'Download name mismatch.');

// Schedules fire once per due time and not for times before the schedule was set
$now = new DateTimeImmutable('2026-11-01 03:00:30', new DateTimeZone('UTC'));
$dueAt = (new DateTimeImmutable('2026-11-01 03:00:00', new DateTimeZone('UTC')))->getTimestamp();
$check(TickHandler::isDue('0 3 * * *', $now, 0, 'UTC'), 'Due schedule not detected.');
$check(!TickHandler::isDue('0 3 * * *', $now, $dueAt, 'UTC'), 'A due time must fire only once.');
$check(TickHandler::isDue('0 3 * * *', $now, $dueAt - 60, 'UTC'), 'Schedule set before the due time must fire.');
$check(!TickHandler::isDue('0 3 * * *', $now->modify('-2 minutes'), $dueAt - 86400, 'UTC'), 'Yesterday\'s run must not fire again.');
// 03:00 Berlin is 02:00 UTC, so at 02:30 UTC the Berlin schedule is due and the UTC one is not
$check(TickHandler::isDue('0 3 * * *', $now->modify('-30 minutes'), $dueAt - 7200, 'Europe/Berlin'), 'Timezone not applied.');
$check(!TickHandler::isDue('0 3 * * *', $now->modify('-30 minutes'), $dueAt - 7200, 'UTC'), 'UTC schedule must not be due yet.');

$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $child) {
            $remove($path . '/' . $child);
        }
        rmdir($path);
    } elseif (is_file($path)) {
        unlink($path);
    }
};
$connection->close();
$remove($directory);

echo "Data Hub PHP adapter run, process and schedule checks passed.\n";
