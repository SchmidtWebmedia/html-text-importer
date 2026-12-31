<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

final readonly class ImportResult
{
    /**
     * @param list<int> $created
     * @param list<int> $deleted
     * @param list<string> $errors
     * @param list<int> $updated
     */
    public function __construct(
        public array $created,
        public array $deleted,
        public array $errors,
        public array $updated = [],
    ) {
    }
}
