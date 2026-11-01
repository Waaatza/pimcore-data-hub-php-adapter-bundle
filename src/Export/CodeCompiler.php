<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export;

use Closure;
use ParseError;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns stored export code into a callable.
 *
 * The code is wrapped into `return static function (ExportContext $context) { ... };`, written to a
 * cache file named after its hash and included. Compared to eval() this lets opcache cache the code
 * and keeps error line numbers meaningful.
 *
 * Line numbers are preserved: the wrapper adds exactly one line in front of the code, and the function
 * opener is placed on the first line after the leading `use` statements (which are hoisted out of the
 * function, where they would be invalid).
 */
final readonly class CodeCompiler
{
    public const int LINE_OFFSET = 1;

    public function __construct(
        #[Autowire('%kernel.cache_dir%/data_hub_php_adapter')]
        private string $cacheDirectory,
    ) {
    }

    public function wrap(string $code): string
    {
        $lines = preg_split('/\R/', $code) ?: [];

        if (isset($lines[0])) {
            $lines[0] = (string) preg_replace('/^\s*<\?php\b/', '', $lines[0]);
        }

        $bodyStart = 0;
        foreach ($lines as $index => $line) {
            if (!preg_match('/^\s*(use\s+[^;]+;\s*)?(\/\/.*|#.*)?$/', $line)) {
                break;
            }
            $bodyStart = $index + 1;
        }

        $opener = 'return static function (\\' . ExportContext::class . ' $context) { ';

        if ($bodyStart >= count($lines)) {
            $lines[] = $opener;
        } else {
            $lines[$bodyStart] = $opener . $lines[$bodyStart];
        }

        return "<?php\n" . implode("\n", $lines) . "\n};\n";
    }

    /**
     * @return string|null Syntax error message with the line number of the stored code, null if valid
     */
    public function lint(string $code): ?string
    {
        try {
            token_get_all($this->wrap($code), TOKEN_PARSE);
        } catch (ParseError $error) {
            return sprintf('%s (line %d)', $error->getMessage(), max(1, $error->getLine() - self::LINE_OFFSET));
        }

        return null;
    }

    public function compile(string $code): Closure
    {
        $wrapped = $this->wrap($code);
        $file = $this->cacheDirectory . '/' . hash('sha256', $wrapped) . '.php';

        if (!is_file($file)) {
            if (!is_dir($this->cacheDirectory) && !@mkdir($this->cacheDirectory, 0775, true) && !is_dir($this->cacheDirectory)) {
                throw new \RuntimeException(sprintf('Cannot create directory "%s".', $this->cacheDirectory));
            }

            $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($temporary, $wrapped);
            rename($temporary, $file);
        }

        $callable = (static fn (string $path): mixed => require $path)($file);

        if (!$callable instanceof Closure) {
            throw new \UnexpectedValueException('The export code could not be compiled.');
        }

        return $callable;
    }

    /**
     * Maps a line number of the compiled cache file back to the stored code.
     */
    public function mapThrowable(\Throwable $throwable): string
    {
        $message = $throwable->getMessage();
        $line = null;

        if (str_starts_with($throwable->getFile(), $this->cacheDirectory)) {
            $line = $throwable->getLine();
        } else {
            foreach ($throwable->getTrace() as $frame) {
                if (isset($frame['file'], $frame['line']) && str_starts_with($frame['file'], $this->cacheDirectory)) {
                    $line = $frame['line'];
                    break;
                }
            }
        }

        $message = sprintf('%s: %s', $throwable::class, $message);

        return $line === null
            ? $message
            : sprintf('%s (line %d)', $message, max(1, $line - self::LINE_OFFSET));
    }
}
