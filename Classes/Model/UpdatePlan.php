<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

final readonly class UpdatePlan
{
    /**
     * @param array<string, mixed> $page
     * @param list<array<string, mixed>> $pageRecords Records in ascending sorting order
     * @param list<UpdateEntry> $entries
     */
    public function __construct(
        public array $page,
        public int $colPos,
        public int $language,
        public bool $sectionIndex,
        public array $pageRecords,
        public array $entries,
    ) {
    }

    public function hasConflicts(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry->status === UpdateStatus::Conflict) {
                return true;
            }
        }
        return false;
    }
}
