<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Service;

use SchmidtWebmedia\HtmlTextImporter\Model\Section;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateEntry;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateStatus;

final class UpdatePlanner
{
    public function __construct(private readonly HtmlParser $parser = new HtmlParser())
    {
    }

    /**
     * @param list<Section> $sections
     * @param list<array<string, mixed>> $pageRecords Records in ascending sorting order
     * @param list<int> $preserve
     * @return list<UpdateEntry>
     */
    public function plan(
        array $sections,
        array $pageRecords,
        int $colPos,
        int $language,
        array $preserve = [],
        bool $sectionIndex = false,
    ): array {
        $records = array_column($pageRecords, null, 'uid');
        $positions = array_flip(array_keys($records));
        $scoped = array_filter($records, static function (array $record) use ($colPos, $language): bool {
            return (int)$record['colPos'] === $colPos && (int)$record['sys_language_uid'] === $language;
        });
        $protected = array_fill_keys($preserve, true);
        $sectionKeys = [];
        $sectionLabels = [];
        foreach ($sections as $section) {
            [$key, $label] = $this->identity($section->header, $section->bodytext);
            $sectionKeys[] = $key;
            $sectionLabels[] = $label;
        }
        $sourceCounts = array_count_values($sectionKeys);
        $candidates = [];
        $recordKeys = [];
        $recordLabels = [];
        foreach ($scoped as $uid => $record) {
            if ($record['CType'] !== 'text') {
                continue;
            }
            [$key, $label] = $this->identity($record['header'], (string)$record['bodytext']);
            $recordKeys[$uid] = $key;
            $recordLabels[$uid] = $label;
            $candidates[$key][] = $uid;
        }

        $entries = [];
        $reported = [];
        $anchors = [];
        $lastPosition = -1;
        foreach ($sections as $index => $section) {
            $key = $sectionKeys[$index];
            $label = $sectionLabels[$index];
            $matches = $candidates[$key] ?? [];
            if ($sourceCounts[$key] > 1 || count($matches) > 1) {
                $detail = $sourceCounts[$key] > 1 ? 'The source section identity is duplicated.' : 'Multiple existing records match.';
                $entries[] = new UpdateEntry(UpdateStatus::Conflict, $label, $section, detail: $detail);
                continue;
            }
            if ($matches === []) {
                $entries[] = new UpdateEntry(UpdateStatus::Inserted, $label, $section);
                continue;
            }
            $uid = $matches[0];
            $record = $scoped[$uid];
            $reported[$uid] = true;
            if (isset($protected[$uid])) {
                $entry = new UpdateEntry(UpdateStatus::Preserved, $label, $section, $uid, detail: 'Explicitly protected.');
            } elseif (($section->header === '') !== ($record['header'] === '')) {
                $entry = (new UpdateEntry(UpdateStatus::Conflict, $label, $section, $uid))
                    ->withConflict('The heading representation changed. Use the original split options.');
            } else {
                $fields = [];
                if ($section->bodytext !== (string)$record['bodytext']) {
                    $fields['bodytext'] = $section->bodytext;
                }
                if ($sectionIndex && (int)($record['sectionIndex'] ?? 0) !== 1) {
                    $fields['sectionIndex'] = 1;
                }
                $status = $fields === [] ? UpdateStatus::Unchanged : UpdateStatus::Updated;
                $entry = new UpdateEntry(
                    $status,
                    $label,
                    $section,
                    $uid,
                    detail: $fields === [] ? '' : 'Changed fields: ' . implode(', ', array_keys($fields)) . '.',
                    fields: $fields,
                );
            }
            if ($positions[$uid] <= $lastPosition) {
                $entry = $entry->withConflict('The existing record order contradicts the source order.');
            }
            $lastPosition = max($lastPosition, $positions[$uid]);
            if ($entry->status !== UpdateStatus::Conflict) {
                $anchors[$index] = $uid;
            }
            $entries[] = $entry;
        }

        // Unheaded text can only be matched by identical normalized content, so changing an unmatched preamble is ambiguous.
        $unmatchedUnheaded = false;
        $ambiguousUnheaded = false;
        foreach ($recordKeys as $uid => $key) {
            if (str_starts_with($key, 'body:') && !isset($sourceCounts[$key]) && !isset($protected[$uid])) {
                $unmatchedUnheaded = true;
            }
        }
        $firstAnchor = reset($anchors);
        $previousUid = null;
        $previousInsertion = null;
        $recordUids = array_keys($records);
        $sortingCounts = array_count_values(array_map(static fn(array $record): int => (int)$record['sorting'], $records));
        foreach ($entries as $index => $entry) {
            if (isset($anchors[$index])) {
                $previousUid = $anchors[$index];
                $previousInsertion = null;
                continue;
            }
            if ($entry->status !== UpdateStatus::Inserted) {
                continue;
            }
            if (str_starts_with($sectionKeys[$index], 'body:') && $unmatchedUnheaded) {
                $ambiguousUnheaded = true;
                $entries[$index] = $entry->withConflict('An existing unheaded text element differs and cannot be identified safely.');
                continue;
            }
            if ($firstAnchor === false && $scoped !== []) {
                $entries[$index] = $entry->withConflict('No uniquely matched section provides an insertion position.');
                continue;
            }
            if ($previousInsertion !== null) {
                $entries[$index] = new UpdateEntry(UpdateStatus::Inserted, $entry->label, $entry->section, afterEntry: $previousInsertion);
            } else {
                $afterUid = $previousUid ?? ($firstAnchor === false ? 0 : ($recordUids[$positions[$firstAnchor] - 1] ?? 0));
                if ($afterUid !== 0 && $sortingCounts[(int)$records[$afterUid]['sorting']] > 1) {
                    $entries[$index] = $entry->withConflict('The insertion reference has an ambiguous sorting value.');
                    continue;
                }
                $detail = $previousUid === null && $firstAnchor !== false
                    ? 'Before the first matched section (UID: ' . $firstAnchor . ').'
                    : '';
                $entries[$index] = new UpdateEntry(
                    UpdateStatus::Inserted,
                    $entry->label,
                    $entry->section,
                    afterUid: $afterUid,
                    detail: $detail,
                );
            }
            $previousInsertion = $index;
        }

        foreach ($scoped as $uid => $record) {
            if (isset($reported[$uid])) {
                continue;
            }
            $label = $recordLabels[$uid] ?? ($record['header'] !== '' ? $record['header'] : '(' . $record['CType'] . ')');
            if (isset($protected[$uid]) || $record['CType'] !== 'text') {
                $entries[] = new UpdateEntry(UpdateStatus::Preserved, $label, uid: $uid);
            } elseif ($ambiguousUnheaded && str_starts_with($recordKeys[$uid], 'body:') && !isset($sourceCounts[$recordKeys[$uid]])) {
                $entries[] = new UpdateEntry(
                    UpdateStatus::Conflict,
                    $label,
                    uid: $uid,
                    detail: 'An unheaded source section cannot be assigned safely.',
                );
            } elseif (isset($sourceCounts[$recordKeys[$uid]])) {
                $entries[] = new UpdateEntry(UpdateStatus::Conflict, $label, uid: $uid, detail: 'The source assignment is ambiguous.');
            } else {
                $entries[] = new UpdateEntry(UpdateStatus::NotInSource, $label, uid: $uid);
            }
        }
        return $entries;
    }

    /** @return array{string, string} */
    private function identity(string $header, string $bodytext): array
    {
        $heading = $header !== '' ? $header : $this->parser->leadingHeading($bodytext);
        if ($heading !== null) {
            $heading = trim(preg_replace('/[\p{Z}\s]+/u', ' ', $heading));
            if ($heading !== '') {
                return ['heading:' . $heading, $heading];
            }
        }
        return ['body:' . hash('sha256', $this->parser->normalizeBodytext($bodytext)), '(bodytext without heading)'];
    }
}
