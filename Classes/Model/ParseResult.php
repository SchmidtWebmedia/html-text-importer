<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

final readonly class ParseResult
{
    /**
     * @param list<Section> $sections
     * @param list<string> $headings
     * @param list<string> $warnings
     * @param list<string> $errors
     */
    public function __construct(
        public array $sections,
        public array $headings,
        public array $warnings,
        public array $errors,
    ) {
    }
}
