<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export\Writer;

/**
 * Format "none": rows are counted but not written anywhere.
 */
final class CountingRowWriter extends RowWriter
{
    public function write(array $row): void
    {
        ++$this->rowCount;
    }

    public function finish(): void
    {
    }
}
