<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export;

use Cron\CronExpression;
use Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle;

/**
 * The adapter-specific "php" section of a Data Hub configuration.
 */
final readonly class ExportSettings
{
    public const string FORMAT_CSV = 'csv';

    public const string FORMAT_JSON = 'json';

    /** Rows are only counted, no file is written (push exports via API clients). */
    public const string FORMAT_NONE = 'none';

    public const array FORMATS = [self::FORMAT_CSV, self::FORMAT_JSON, self::FORMAT_NONE];

    public const array CSV_DELIMITERS = [';', ',', "\t"];

    public const int MAX_CODE_LENGTH = 1_000_000;

    public function __construct(
        public string $code = '',
        public string $format = self::FORMAT_CSV,
        public string $csvDelimiter = ';',
        public string $schedule = '',
        public ?int $scheduleUpdatedAt = null,
        public ?string $codeModifiedBy = null,
        public ?int $codeModifiedAt = null,
        public ObjectSelection $objects = new ObjectSelection(),
    ) {
    }

    /**
     * @param array<string, mixed> $configuration The full Data Hub configuration array
     */
    public static function fromConfiguration(array $configuration): self
    {
        $data = $configuration[PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE] ?? [];
        $data = is_array($data) ? $data : [];

        $format = (string) ($data['format'] ?? self::FORMAT_CSV);
        $delimiter = (string) ($data['csvDelimiter'] ?? ';');

        return new self(
            code: (string) ($data['code'] ?? ''),
            format: in_array($format, self::FORMATS, true) ? $format : self::FORMAT_CSV,
            csvDelimiter: in_array($delimiter, self::CSV_DELIMITERS, true) ? $delimiter : ';',
            schedule: trim((string) ($data['schedule'] ?? '')),
            scheduleUpdatedAt: isset($data['scheduleUpdatedAt']) ? (int) $data['scheduleUpdatedAt'] : null,
            codeModifiedBy: isset($data['codeModifiedBy']) ? (string) $data['codeModifiedBy'] : null,
            codeModifiedAt: isset($data['codeModifiedAt']) ? (int) $data['codeModifiedAt'] : null,
            objects: ObjectSelection::fromArray($data['objects'] ?? []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'format' => $this->format,
            'csvDelimiter' => $this->csvDelimiter,
            'schedule' => $this->schedule,
            'scheduleUpdatedAt' => $this->scheduleUpdatedAt,
            'codeModifiedBy' => $this->codeModifiedBy,
            'codeModifiedAt' => $this->codeModifiedAt,
            'objects' => $this->objects->toArray(),
        ];
    }

    public function hasSchedule(): bool
    {
        return $this->schedule !== '';
    }

    public function writesFile(): bool
    {
        return $this->format !== self::FORMAT_NONE;
    }

    public function fileExtension(): string
    {
        return $this->format;
    }

    public function contentType(): string
    {
        return $this->format === self::FORMAT_JSON ? 'application/json' : 'text/csv; charset=UTF-8';
    }

    public static function isValidSchedule(string $schedule): bool
    {
        return $schedule === '' || CronExpression::isValidExpression($schedule);
    }
}
