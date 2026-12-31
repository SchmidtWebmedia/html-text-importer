<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

final readonly class Section
{
    public function __construct(
        public string $header,
        public int $headerLayout,
        public string $bodytext,
    ) {
    }
}
