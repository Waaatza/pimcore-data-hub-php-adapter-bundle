<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export\Writer;

/**
 * The header is taken from the keys of the first row. Later rows are written in header order;
 * missing keys become empty cells, unknown keys are ignored.
 */
final class CsvRowWriter extends RowWriter
{
    /**
     * @var list<string|int>|null
     */
    private ?array $header = null;

    /**
     * @param resource $handle
     */
    public function __construct($handle, private readonly string $delimiter = ';')
    {
        parent::__construct($handle);
    }

    public function write(array $row): void
    {
        if ($this->header === null) {
            $this->header = array_keys($row);
            // UTF-8 BOM, so spreadsheet applications detect the encoding
            $this->put("\u{FEFF}");
            $this->line(array_map('strval', $this->header));
        }

        $cells = [];
        foreach ($this->header as $key) {
            $cells[] = $this->cell($row[$key] ?? null);
        }

        $this->line($cells);
        ++$this->rowCount;
    }

    public function finish(): void
    {
    }

    private function cell(mixed $value): string
    {
        $value = $this->normalize($value);

        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            default => (string) $value,
        };
    }

    /**
     * @param list<string> $cells
     */
    private function line(array $cells): void
    {
        if (fputcsv($this->handle, $cells, $this->delimiter, '"', '') === false) {
            throw new \RuntimeException('Could not write the export file.');
        }
    }
}
