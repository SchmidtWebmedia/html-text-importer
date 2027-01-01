<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

final readonly class UpdateEntry
{
    /** @param array{bodytext?: string, sectionIndex?: int} $fields */
    public function __construct(
        public UpdateStatus $status,
        public string $label,
        public ?Section $section = null,
        public ?int $uid = null,
        public ?int $afterUid = null,
        public ?int $afterEntry = null,
        public string $detail = '',
        public array $fields = [],
    ) {
    }

    public function withConflict(string $detail): self
    {
        return new self(UpdateStatus::Conflict, $this->label, $this->section, $this->uid, detail: $detail);
    }
}
