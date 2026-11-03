<?php

declare(strict_types=1);

namespace Tangible\Doctrine;

use Doctrine\ORM\Mapping\NamingStrategy as INamingStrategy;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;

class NamingStrategy extends UnderscoreNamingStrategy implements INamingStrategy {
    public function __construct(
        private string $tablePrefix,
        int $case = \CASE_LOWER
    ) {
        parent::__construct($case);
    }

    public function classToTableName(string $className): string {
        return $this->tablePrefix.parent::classToTableName($className);
    }

    /**
     * The parent builds the join table name out of classToTableName(), which
     * this class already prefixes, so delegating to it would prefix each half
     * and then the whole. Build the name from the unprefixed parts instead.
     */
    public function joinTableName(string $sourceEntity, string $targetEntity, string $propertyName): string {
        return $this->tablePrefix.parent::classToTableName($sourceEntity).'_'.parent::classToTableName($targetEntity);
    }

    /**
     * Join key columns (`tag_entity_id` in a join table) are built from the
     * class name too; a column name must never carry the table prefix.
     */
    public function joinKeyColumnName(string $entityName, ?string $referencedColumnName): string {
        return parent::classToTableName($entityName).'_'.($referencedColumnName ?: $this->referenceColumnName());
    }

    public function getTablePrefix(): string {
        return $this->tablePrefix;
    }
}
