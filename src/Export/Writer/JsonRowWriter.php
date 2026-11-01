<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export\Writer;

/**
 * Writes a JSON array with one row object per line, without holding all rows in memory.
 */
final class JsonRowWriter extends RowWriter
{
    private const int FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function write(array $row): void
    {
        $this->put(($this->rowCount === 0 ? "[\n" : ",\n") . json_encode($this->normalize($row), self::FLAGS));
        ++$this->rowCount;
    }

    public function finish(): void
    {
        $this->put($this->rowCount === 0 ? "[]\n" : "\n]\n");
    }
}
