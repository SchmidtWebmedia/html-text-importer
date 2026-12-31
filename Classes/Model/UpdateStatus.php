<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Model;

enum UpdateStatus: string
{
    case Unchanged = 'UNCHANGED';
    case Updated = 'UPDATED';
    case Inserted = 'INSERTED';
    case NotInSource = 'NOT_IN_SOURCE';
    case Preserved = 'PRESERVED';
    case Conflict = 'CONFLICT';
}
