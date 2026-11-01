<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export;

use Generator;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;

/**
 * Resolves an ObjectSelection into data objects.
 *
 * Rule-based objects are loaded in batches ordered by id; manually picked objects are always included
 * (independent of the published filter). Every object is returned once.
 */
final class ObjectSelectionResolver
{
    private const int BATCH_SIZE = 200;

    /**
     * @return Generator<int, Concrete>
     */
    public function objects(ObjectSelection $selection): Generator
    {
        $seen = [];

        foreach ($this->listings($selection) as $listing) {
            $offset = 0;

            do {
                $listing->setOffset($offset);
                $listing->setLimit(self::BATCH_SIZE);
                $batch = $listing->load();
                $offset += self::BATCH_SIZE;

                foreach ($batch as $object) {
                    if ($object instanceof Concrete && !isset($seen[$object->getId()])) {
                        $seen[$object->getId()] = true;
                        yield $object;
                    }
                }

                // Keep memory flat on large exports
                \Pimcore::collectGarbage();
            } while (count($batch) === self::BATCH_SIZE);
        }

        foreach ($selection->objects as $item) {
            if (isset($seen[$item['id']])) {
                continue;
            }

            $object = DataObject::getById($item['id']);
            if ($object instanceof Concrete) {
                $seen[$item['id']] = true;
                yield $object;
            }
        }
    }

    /**
     * @return array{count: int, sample: list<array{id: int, path: string}>}
     */
    public function preview(ObjectSelection $selection, int $sampleSize = 10): array
    {
        $ids = [];

        foreach ($this->listings($selection) as $listing) {
            foreach ($listing->loadIdList() as $id) {
                $ids[(int) $id] = true;
            }
        }

        foreach ($selection->objects as $item) {
            $ids[$item['id']] = true;
        }

        $sampleIds = array_slice(array_keys($ids), 0, $sampleSize);
        $sample = [];

        if ($sampleIds !== []) {
            $rows = Db::get()->fetchAllAssociative(
                'SELECT `id`, CONCAT(`path`, `key`) AS `fullPath` FROM `objects` WHERE `id` IN (?) ORDER BY `id`',
                [$sampleIds],
                [\Doctrine\DBAL\ArrayParameterType::INTEGER]
            );

            foreach ($rows as $row) {
                $sample[] = ['id' => (int) $row['id'], 'path' => (string) $row['fullPath']];
            }
        }

        return ['count' => count($ids), 'sample' => $sample];
    }

    /**
     * One listing per selected class (so the condition may use class fields), or a single generic
     * listing over all classes when only folders are selected.
     *
     * @return list<DataObject\Listing>
     */
    private function listings(ObjectSelection $selection): array
    {
        if (!$selection->hasRules()) {
            return [];
        }

        $listings = [];

        if ($selection->classIds === []) {
            $listings[] = new DataObject\Listing();
        } else {
            foreach ($selection->classIds as $classId) {
                $class = ClassDefinition::getById($classId);
                if ($class === null) {
                    throw new \RuntimeException(sprintf('Data object class "%s" not found.', $classId));
                }

                $listClass = '\\Pimcore\\Model\\DataObject\\' . ucfirst($class->getName()) . '\\Listing';
                $listings[] = new $listClass();
            }
        }

        foreach ($listings as $listing) {
            $this->applyRules($listing, $selection);
        }

        return $listings;
    }

    private function applyRules(DataObject\Listing $listing, ObjectSelection $selection): void
    {
        $db = Db::get();
        $conditions = [
            sprintf('`type` IN (%s, %s)', $db->quote(DataObject::OBJECT_TYPE_OBJECT), $db->quote(DataObject::OBJECT_TYPE_VARIANT)),
        ];

        if ($selection->folders !== []) {
            $paths = [];

            foreach ($selection->folders as $folder) {
                $object = DataObject::getById($folder['id']);
                if ($object === null) {
                    continue;
                }

                $path = rtrim((string) $object->getRealFullPath(), '/') . '/';
                $paths[] = $selection->includeSubfolders
                    ? sprintf('`path` LIKE %s', $db->quote(addcslashes($path, '%_\\') . '%'))
                    : sprintf('`path` = %s', $db->quote($path));
            }

            // Selected folders that no longer exist must not widen the selection to everything
            $conditions[] = $paths === [] ? '1 = 0' : '(' . implode(' OR ', $paths) . ')';
        }

        if ($selection->onlyPublished) {
            $conditions[] = '`published` = 1';
        }

        if ($selection->condition !== '') {
            $conditions[] = '(' . $selection->condition . ')';
        }

        $listing->setUnpublished(true);
        $listing->setObjectTypes([DataObject::OBJECT_TYPE_OBJECT, DataObject::OBJECT_TYPE_VARIANT]);
        $listing->setCondition(implode(' AND ', $conditions));
        $listing->setOrderKey('id');
        $listing->setOrder('ASC');
    }
}
