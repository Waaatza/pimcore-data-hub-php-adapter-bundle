<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export\Writer;

use Watza\DataHubPhpAdapterBundle\Export\ExportSettings;

/**
 * Streams rows into a file handle.
 */
abstract class RowWriter
{
    protected int $rowCount = 0;

    /**
     * @param resource $handle
     */
    public function __construct(protected $handle)
    {
    }

    public static function create(ExportSettings $settings, mixed $handle): self
    {
        return match ($settings->format) {
            ExportSettings::FORMAT_JSON => new JsonRowWriter($handle),
            ExportSettings::FORMAT_NONE => new CountingRowWriter($handle),
            default => new CsvRowWriter($handle, $settings->csvDelimiter),
        };
    }

    /**
     * @param array<string|int, mixed> $row
     */
    abstract public function write(array $row): void;

    abstract public function finish(): void;

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    /**
     * Converts the value types export code commonly yields into JSON-compatible values.
     */
    protected function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \JsonSerializable => $this->normalize($value->jsonSerialize()),
            $value instanceof \Stringable => (string) $value,
            is_array($value) => array_map($this->normalize(...), $value),
            is_object($value) => throw new \UnexpectedValueException(sprintf(
                'Rows may only contain scalar values, arrays, dates or stringable objects, got %s.',
                $value::class
            )),
            default => $value,
        };
    }

    protected function put(string $data): void
    {
        if (fwrite($this->handle, $data) === false) {
            throw new \RuntimeException('Could not write the export file.');
        }
    }
}
