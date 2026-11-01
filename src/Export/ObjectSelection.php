<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export;

/**
 * Which data objects $context->objects() returns: rule-based (classes, folders, published, condition)
 * plus manually picked objects.
 */
final readonly class ObjectSelection
{
    /**
     * @param list<string> $classIds
     * @param list<array{id: int, path: string}> $folders
     * @param list<array{id: int, path: string}> $objects Manually picked objects
     */
    public function __construct(
        public array $classIds = [],
        public array $folders = [],
        public bool $includeSubfolders = true,
        public bool $onlyPublished = true,
        public string $condition = '',
        public array $objects = [],
    ) {
    }

    /**
     * @param mixed $data The "objects" entry of the php settings
     */
    public static function fromArray(mixed $data): self
    {
        $data = is_array($data) ? $data : [];

        $elements = static function (mixed $items): array {
            $result = [];

            foreach (is_array($items) ? $items : [] as $item) {
                $id = (int) (is_array($item) ? ($item['id'] ?? 0) : $item);
                if ($id > 0 && !isset($result[$id])) {
                    $result[$id] = ['id' => $id, 'path' => is_array($item) ? (string) ($item['path'] ?? '') : ''];
                }
            }

            return array_values($result);
        };

        $classIds = array_values(array_unique(array_filter(
            array_map('strval', is_array($data['classIds'] ?? null) ? $data['classIds'] : []),
            static fn (string $id): bool => $id !== ''
        )));

        return new self(
            classIds: $classIds,
            folders: $elements($data['folders'] ?? []),
            includeSubfolders: (bool) ($data['includeSubfolders'] ?? true),
            onlyPublished: (bool) ($data['onlyPublished'] ?? true),
            condition: trim((string) ($data['condition'] ?? '')),
            objects: $elements($data['objects'] ?? []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'classIds' => $this->classIds,
            'folders' => $this->folders,
            'includeSubfolders' => $this->includeSubfolders,
            'onlyPublished' => $this->onlyPublished,
            'condition' => $this->condition,
            'objects' => $this->objects,
        ];
    }

    public function hasRules(): bool
    {
        return $this->classIds !== [] || $this->folders !== [];
    }

    public function isEmpty(): bool
    {
        return !$this->hasRules() && $this->objects === [];
    }

    public function withCondition(string $condition): self
    {
        return new self($this->classIds, $this->folders, $this->includeSubfolders, $this->onlyPublished, $condition, $this->objects);
    }
}
