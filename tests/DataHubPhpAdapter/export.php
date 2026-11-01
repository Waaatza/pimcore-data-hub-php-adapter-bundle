<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Symfony\Component\DependencyInjection\Container;
use Watza\DataHubPhpAdapterBundle\Export\CodeCompiler;
use Watza\DataHubPhpAdapterBundle\Export\ExportContext;
use Watza\DataHubPhpAdapterBundle\Export\ExportSettings;
use Watza\DataHubPhpAdapterBundle\Export\Writer\RowWriter;

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$cacheDirectory = sys_get_temp_dir() . '/data-hub-php-adapter-test-' . bin2hex(random_bytes(4));
$compiler = new CodeCompiler($cacheDirectory);
$context = static fn (array $parameters = []): ExportContext => new ExportContext('demo', 'manual', $parameters, new Container());

// Generator code, hoisted use statement, access to $context
$code = <<<'PHP'
<?php
use ArrayObject as Bag;

$context->log('start');
foreach (new Bag([1, 2]) as $i) {
    yield ['id' => $i, 'name' => $context->parameter('prefix', 'item') . $i];
}
PHP;
$check($compiler->lint($code) === null, 'Valid code reported as invalid.');
$exportContext = $context(['prefix' => 'p']);
$rows = iterator_to_array($compiler->compile($code)($exportContext), false);
$check($rows === [['id' => 1, 'name' => 'p1'], ['id' => 2, 'name' => 'p2']], 'Generator rows mismatch.');
$check(count($exportContext->logs()) === 1 && str_ends_with($exportContext->logs()[0], 'start'), 'Log missing.');

// Returning an array works as well
$check($compiler->compile('return [["a" => 1]];')($context()) === [['a' => 1]], 'Returned rows mismatch.');

// Syntax errors are reported with the line number of the stored code
$error = $compiler->lint("\$a = 1;\n\$b = ;\n");
$check($error !== null && str_contains($error, '(line 2)'), 'Syntax error line mismatch: ' . var_export($error, true));

// Runtime errors map back to the stored code's line
try {
    $compiler->compile("\$a = 1;\n\nthrow new LogicException('boom');")($context());
    throw new RuntimeException('Exception expected.');
} catch (LogicException $exception) {
    $mapped = $compiler->mapThrowable($exception);
    $check(str_contains($mapped, 'boom') && str_contains($mapped, '(line 3)'), 'Runtime error line mismatch: ' . $mapped);
}

// Code consisting only of use statements/comments still compiles (and returns null)
$check($compiler->compile("// nothing\n")($context()) === null, 'Empty code must return null.');

$write = static function (ExportSettings $settings, array $rows): string {
    $handle = fopen('php://memory', 'w+b');
    $writer = RowWriter::create($settings, $handle);
    foreach ($rows as $row) {
        $writer->write($row);
    }
    $writer->finish();
    rewind($handle);

    return (string) stream_get_contents($handle);
};

// CSV: header from the first row, BOM, delimiter, missing keys, value normalisation
$csv = $write(new ExportSettings(format: 'csv', csvDelimiter: ';'), [
    ['id' => 1, 'name' => 'Ä "quoted"', 'active' => true, 'tags' => ['a', 'b']],
    ['id' => 2, 'active' => false, 'date' => new DateTimeImmutable('2026-11-01T12:00:00+00:00')],
]);
$check($csv === "\u{FEFF}id;name;active;tags\n1;\"Ä \"\"quoted\"\"\";1;\"[\"\"a\"\",\"\"b\"\"]\"\n2;;0;\n", 'CSV output mismatch: ' . var_export($csv, true));

// JSON: streamed array
$json = $write(new ExportSettings(format: 'json'), [['id' => 1, 'when' => new DateTimeImmutable('2026-11-01T12:00:00+00:00')], ['id' => 2]]);
$check(json_decode($json, true) === [['id' => 1, 'when' => '2026-11-01T12:00:00+00:00'], ['id' => 2]], 'JSON output mismatch: ' . $json);
$check($write(new ExportSettings(format: 'json'), []) === "[]\n", 'Empty JSON export must be an empty array.');

// Settings defaults and validation
$defaults = ExportSettings::fromConfiguration([]);
$check($defaults->format === 'csv' && $defaults->csvDelimiter === ';' && $defaults->schedule === '', 'Default settings mismatch.');
$check(ExportSettings::fromConfiguration(['php' => ['format' => 'xml']])->format === 'csv', 'Unknown format must fall back to csv.');
$check(ExportSettings::isValidSchedule('0 3 * * *') && ExportSettings::isValidSchedule(''), 'Valid schedules rejected.');
$check(!ExportSettings::isValidSchedule('every day'), 'Invalid schedule accepted.');

array_map('unlink', glob($cacheDirectory . '/*') ?: []);
@rmdir($cacheDirectory);

echo "Data Hub PHP adapter export checks passed.\n";
