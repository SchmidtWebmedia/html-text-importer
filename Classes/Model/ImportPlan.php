<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

final readonly class ImportPlan
{
    /**
     * @param array<string, mixed> $page
     * @param list<Section> $sections
     * @param array<int, array<string, mixed>> $replace
     * @param array<int, array<string, mixed>> $preserve
     */
    public function __construct(
        public array $page,
        public int $colPos,
        public int $language,
        public bool $sectionIndex,
        public array $sections,
        public array $replace,
        public array $preserve,
        public bool $clean = false,
    ) {
    }
}
