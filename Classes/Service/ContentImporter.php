<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Service;

use InvalidArgumentException;
use RuntimeException;
use SchmidtWebmedia\HtmlTextImporter\Model\ImportPlan;
use SchmidtWebmedia\HtmlTextImporter\Model\ImportResult;
use SchmidtWebmedia\HtmlTextImporter\Model\ParseResult;
use SchmidtWebmedia\HtmlTextImporter\Model\Section;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdatePlan;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateStatus;
use Throwable;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\DataHandling\PageDoktypeRegistry;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class ContentImporter
{
    private const TABLE = 'tt_content';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly SiteFinder $siteFinder,
        private readonly PageDoktypeRegistry $pageDoktypeRegistry,
        private readonly UpdatePlanner $updatePlanner = new UpdatePlanner(),
    ) {
    }

    /**
     * @param list<int> $replace
     * @param list<int> $preserve
     */
    public function plan(
        ParseResult $parsed,
        int $pageId,
        int $colPos = 0,
        int $language = 0,
        bool $sectionIndex = false,
        array $replace = [],
        array $preserve = [],
        bool $clean = false,
    ): ImportPlan {
        if ($clean && $replace !== []) {
            throw new InvalidArgumentException('--clean and --replace cannot be combined.');
        }
        if (array_intersect($replace, $preserve) !== []) {
            throw new InvalidArgumentException(
                'The same content UID cannot be selected for replacement and preservation.'
            );
        }
        $page = $this->validateTarget($parsed, $pageId, $language);
        $records = $this->pageRecords($pageId);
        $this->assertSortingSafe($records);
        $existing = $this->scopedRecords($records, $colPos, $language);
        $this->validateSelection($existing, array_merge($replace, $preserve));
        if ($clean) {
            foreach ($existing as $uid => $record) {
                if ($record['CType'] === 'text' && !in_array($uid, $preserve, true)) {
                    $replace[] = $uid;
                }
            }
        }
        $replacementRecords = [];
        foreach (array_unique($replace) as $uid) {
            $record = $existing[$uid];
            if ($record['CType'] !== 'text') {
                throw new InvalidArgumentException('Content UID ' . $uid . ' is not a native text element.');
            }
            // Deleting an original record may also delete connected translations.
            if ($this->hasTranslations($uid) || $this->hasWorkspaceVersions($uid)) {
                throw new InvalidArgumentException(
                    'Content UID ' . $uid . ' has connected translations or workspace versions and cannot be replaced safely.'
                );
            }
            $replacementRecords[$uid] = $record;
            unset($existing[$uid]);
        }

        return new ImportPlan(
            $page,
            $colPos,
            $language,
            $sectionIndex,
            $parsed->sections,
            $replacementRecords,
            $existing,
            $clean,
        );
    }

    /** @param list<int> $preserve */
    public function planUpdate(
        ParseResult $parsed,
        int $pageId,
        int $colPos = 0,
        int $language = 0,
        bool $sectionIndex = false,
        array $preserve = [],
    ): UpdatePlan {
        $page = $this->validateTarget($parsed, $pageId, $language);
        $records = array_reverse($this->pageRecords($pageId));
        $scoped = $this->scopedRecords($records, $colPos, $language);
        $this->validateSelection($scoped, $preserve);
        $entries = $this->updatePlanner->plan($parsed->sections, $records, $colPos, $language, $preserve, $sectionIndex);
        foreach ($entries as $index => $entry) {
            if ($entry->status === UpdateStatus::Updated && $this->hasLinkedRecords($scoped[$entry->uid])) {
                $entries[$index] = $entry->withConflict('Connected translations or workspace versions require manual review.');
            }
        }
        return new UpdatePlan($page, $colPos, $language, $sectionIndex, $records, $entries);
    }

    /** @return array<string, mixed> */
    private function validateTarget(ParseResult $parsed, int $pageId, int $language): array
    {
        if ($parsed->errors !== [] || $parsed->sections === []) {
            throw new InvalidArgumentException('Cannot plan an import containing HTML errors or no sections.');
        }
        if ($pageId <= 0 || $language < 0) {
            throw new InvalidArgumentException('The page UID must be positive and the language ID non-negative.');
        }
        $page = $this->findRecord('pages', $pageId);
        if ($page === null) {
            throw new InvalidArgumentException('Target page UID ' . $pageId . ' does not exist in the live workspace.');
        }
        if ((int)$page['sys_language_uid'] !== 0) {
            throw new InvalidArgumentException(
                'Use the default-language page UID and select the content language with --language.'
            );
        }
        if (!$this->pageDoktypeRegistry->isRecordTypeAllowedForDoktype(self::TABLE, (int)$page['doktype'])) {
            throw new InvalidArgumentException('The target page type does not allow content elements.');
        }
        if ($language !== 0) {
            try {
                $this->siteFinder->getSiteByPageId($pageId)->getLanguageById($language);
            } catch (Throwable $exception) {
                throw new InvalidArgumentException(
                    'The requested language is not configured for the target site.',
                    0,
                    $exception,
                );
            }
        }
        foreach ($parsed->sections as $section) {
            if (mb_strlen($section->header, 'UTF-8') > 255) {
                throw new InvalidArgumentException(
                    'A heading exceeds the native header field limit of 255 characters: ' . $section->header
                );
            }
        }

        return $page;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<int, array<string, mixed>>
     */
    private function scopedRecords(array $records, int $colPos, int $language): array
    {
        $existing = [];
        foreach ($records as $record) {
            if ((int)$record['colPos'] === $colPos && (int)$record['sys_language_uid'] === $language) {
                $existing[(int)$record['uid']] = $record;
            }
        }
        return $existing;
    }

    /**
     * @param array<int, array<string, mixed>> $existing
     * @param list<int> $uids
     */
    private function validateSelection(array $existing, array $uids): void
    {
        foreach ($uids as $uid) {
            if (!isset($existing[$uid])) {
                throw new InvalidArgumentException(
                    'Content UID ' . $uid . ' does not belong to the target page, column and language.'
                );
            }
        }
    }

    public function execute(ImportPlan $plan): ImportResult
    {
        $created = [];
        $createdFields = [];
        $deleted = [];
        $errors = [];
        $pageId = (int)$plan->page['uid'];
        $locker = null;
        $locked = false;
        try {
            $locker = GeneralUtility::makeInstance(LockFactory::class)->createLocker('html_text_importer:' . $pageId);
            $locked = $locker->acquire();
            if (!$locked) {
                throw new RuntimeException('Could not acquire the import lock for the target page.');
            }
            if ((int)($GLOBALS['BE_USER']->workspace ?? -1) !== 0) {
                throw new RuntimeException('An authenticated live-workspace backend user is required.');
            }
            $this->assertPlanCurrent($plan);
            foreach ($plan->sections as $section) {
                $records = $this->pageRecords($pageId);
                $this->assertSortingSafe($records);
                $lastRecord = $records[0] ?? null;
                $fields = $this->newRecordFields(
                    $section,
                    $lastRecord === null ? $pageId : -(int)$lastRecord['uid'],
                    $plan->colPos,
                    $plan->language,
                    $plan->sectionIndex,
                );
                $uid = $this->createRecord($fields, $pageId, $created);
                $record = $this->findRecord(self::TABLE, $uid);
                $fields['pid'] = $pageId;
                if ($record === null || ($lastRecord !== null && (int)$record['sorting'] <= (int)$lastRecord['sorting'])) {
                    throw new RuntimeException('DataHandler did not append content UID ' . $uid . ' in document order.');
                }
                $createdFields[$uid] = $fields;
            }
            // Verify the complete replacement set again before removing any original records.
            foreach ($createdFields as $uid => $fields) {
                $record = $this->findRecord(self::TABLE, $uid);
                if ($record === null || !$this->matches($record, $fields)) {
                    throw new RuntimeException('New content UID ' . $uid . ' changed during import. Replacement stopped.');
                }
            }
            $this->assertPlanCurrent($plan, $created);
            foreach ($plan->replace as $uid => $original) {
                $this->assertReplaceable($uid, $original);
                $handler = GeneralUtility::makeInstance(DataHandler::class);
                try {
                    $handler->start([], [self::TABLE => [$uid => ['delete' => 1]]]);
                    $handler->process_cmdmap();
                } finally {
                    if ($this->findRecord(self::TABLE, $uid) === null) {
                        $deleted[] = $uid;
                    }
                }
                if ($handler->errorLog !== []) {
                    throw new RuntimeException(
                        'Deletion of content UID ' . $uid . ' failed: ' . implode(' | ', $handler->errorLog)
                    );
                }
                if (!in_array($uid, $deleted, true)) {
                    throw new RuntimeException('DataHandler did not delete content UID ' . $uid . '.');
                }
            }
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        } finally {
            if ($locked) {
                try {
                    $locker->release();
                } catch (Throwable $exception) {
                    $errors[] = 'Could not release the import lock: ' . $exception->getMessage();
                }
            }
        }

        return new ImportResult($created, $deleted, $errors);
    }

    public function executeUpdate(UpdatePlan $plan): ImportResult
    {
        if ($plan->hasConflicts()) {
            return new ImportResult([], [], ['The update plan contains conflicts. No content records were changed.']);
        }
        $created = [];
        $updated = [];
        $errors = [];
        $pageId = (int)$plan->page['uid'];
        $locker = null;
        $locked = false;
        try {
            $locker = GeneralUtility::makeInstance(LockFactory::class)->createLocker('html_text_importer:' . $pageId);
            $locked = $locker->acquire();
            if (!$locked) {
                throw new RuntimeException('Could not acquire the import lock for the target page.');
            }
            if ((int)($GLOBALS['BE_USER']->workspace ?? -1) !== 0) {
                throw new RuntimeException('An authenticated live-workspace backend user is required.');
            }
            $this->assertTargetPageCurrent($plan->page);
            $current = $plan->pageRecords;
            $order = array_map(static fn(array $record): int => (int)$record['uid'], $current);
            $insertedByEntry = [];
            foreach ($plan->entries as $index => $entry) {
                if (!in_array($entry->status, [UpdateStatus::Inserted, UpdateStatus::Updated], true)) {
                    continue;
                }
                if (array_reverse($this->pageRecords($pageId)) !== $current) {
                    throw new RuntimeException('Content records changed after validation. Run a fresh update.');
                }
                $updatedUid = null;
                if ($entry->status === UpdateStatus::Updated) {
                    $record = $this->findRecord(self::TABLE, $entry->uid);
                    if ($record === null || $this->hasLinkedRecords($record)) {
                        throw new RuntimeException('Content UID ' . $entry->uid . ' acquired linked records or disappeared.');
                    }
                    $this->updateRecord($entry->uid, $entry->fields, $updated);
                    $updatedUid = $entry->uid;
                } else {
                    $afterUid = $entry->afterEntry !== null ? $insertedByEntry[$entry->afterEntry] : $entry->afterUid;
                    $position = $afterUid === 0 ? 0 : array_search($afterUid, $order, true);
                    if ($position === false) {
                        throw new RuntimeException('The insertion reference could not be found.');
                    }
                    $fields = $this->newRecordFields(
                        $entry->section,
                        $afterUid === 0 ? $pageId : -$afterUid,
                        $plan->colPos,
                        $plan->language,
                        $plan->sectionIndex,
                    );
                    $uid = $this->createRecord($fields, $pageId, $created);
                    $insertedByEntry[$index] = $uid;
                    array_splice($order, $afterUid === 0 ? 0 : $position + 1, 0, [$uid]);
                }
                $after = array_reverse($this->pageRecords($pageId));
                $this->assertUpdateEffects($current, $after, $order, $updatedUid, $entry->fields);
                $current = $after;
            }
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        } finally {
            if ($locked) {
                try {
                    $locker->release();
                } catch (Throwable $exception) {
                    $errors[] = 'Could not release the import lock: ' . $exception->getMessage();
                }
            }
        }
        return new ImportResult($created, [], $errors, $updated);
    }

    /**
     * @param array{bodytext?: string, sectionIndex?: int} $fields
     * @param list<int> $updated
     */
    private function updateRecord(int $uid, array $fields, array &$updated): void
    {
        if ($fields === [] || array_diff_key($fields, ['bodytext' => true, 'sectionIndex' => true]) !== []) {
            throw new RuntimeException('Invalid update fields for content UID ' . $uid . '.');
        }
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        try {
            $handler->dontProcessTransformations = true;
            $handler->start([self::TABLE => [$uid => $fields]], []);
            $handler->process_datamap();
        } finally {
            $record = $this->findRecord(self::TABLE, $uid);
            if ($record !== null && $this->matches($record, $fields)) {
                $updated[] = $uid;
            }
        }
        if ($handler->errorLog !== []) {
            throw new RuntimeException('Update of content UID ' . $uid . ' failed: ' . implode(' | ', $handler->errorLog));
        }
        if (!in_array($uid, $updated, true)) {
            throw new RuntimeException('DataHandler did not save the requested fields for content UID ' . $uid . '.');
        }
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     * @param list<int> $order
     * @param array{bodytext?: string, sectionIndex?: int} $updatedFields
     */
    private function assertUpdateEffects(
        array $before,
        array $after,
        array $order,
        ?int $updatedUid,
        array $updatedFields,
    ): void {
        $actualOrder = array_map(static fn(array $record): int => (int)$record['uid'], $after);
        if ($actualOrder !== $order) {
            throw new RuntimeException('DataHandler did not retain the planned content order.');
        }
        $afterByUid = array_column($after, null, 'uid');
        foreach ($before as $original) {
            // DataHandler can make space between records by adjusting sorting values.
            $allowed = ['sorting' => true];
            $uid = (int)$original['uid'];
            if ($uid === $updatedUid) {
                $allowed += array_fill_keys(array_keys($updatedFields), true);
                $allowed += ['tstamp' => true, 'l18n_diffsource' => true];
            }
            $expected = array_diff_key($original, $allowed);
            $actual = array_diff_key($afterByUid[$uid], $allowed);
            if ($expected !== $actual) {
                $different = array_keys(array_filter(
                    $expected,
                    static fn(mixed $value, string $field): bool => $actual[$field] !== $value,
                    ARRAY_FILTER_USE_BOTH,
                ));
                throw new RuntimeException(
                    'Unexpected changes to content UID ' . $uid . ': ' . implode(', ', $different) . '. Update stopped.'
                );
            }
        }
    }

    /** @return array<string, string|int> */
    private function newRecordFields(Section $section, int $pid, int $colPos, int $language, bool $sectionIndex): array
    {
        return [
            'pid' => $pid,
            'CType' => 'text',
            'header' => $section->header,
            'header_layout' => $section->headerLayout,
            'bodytext' => $section->bodytext,
            'colPos' => $colPos,
            'sys_language_uid' => $language,
            'l18n_parent' => 0,
            'sectionIndex' => (int)$sectionIndex,
            'hidden' => 0,
        ];
    }

    /**
     * @param array<string, string|int> $fields
     * @param list<int> $created
     */
    private function createRecord(array $fields, int $pageId, array &$created): int
    {
        $newId = 'NEW' . bin2hex(random_bytes(8));
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        try {
            // The parser already produced sanitized HTML. Store it without RTE rewriting.
            $handler->dontProcessTransformations = true;
            $handler->start([self::TABLE => [$newId => $fields]], []);
            $handler->process_datamap();
        } finally {
            $uid = (int)($handler->substNEWwithIDs[$newId] ?? 0);
            if ($uid > 0) {
                $created[] = $uid;
            }
        }
        if ($handler->errorLog !== []) {
            throw new RuntimeException('Creation failed: ' . implode(' | ', $handler->errorLog));
        }
        $record = $uid > 0 ? $this->findRecord(self::TABLE, $uid) : null;
        $fields['pid'] = $pageId;
        if ($record === null || !$this->matches($record, $fields)) {
            $different = implode(', ', $this->differentFields($record ?? [], $fields));
            throw new RuntimeException(
                'DataHandler did not create a record with the requested fields for heading "'
                . $fields['header'] . '". Different or missing fields: ' . $different . '.'
            );
        }
        return $uid;
    }

    /** @param list<int> $created */
    private function assertPlanCurrent(ImportPlan $plan, array $created = []): void
    {
        $this->assertTargetPageCurrent($plan->page);
        if ($plan->clean) {
            $current = $this->scopedRecords(
                $this->pageRecords((int)$plan->page['uid']),
                $plan->colPos,
                $plan->language,
            );
            $expected = $plan->replace + $plan->preserve;
            $unexpected = array_diff_key($current, $expected, array_fill_keys($created, true));
            if ($unexpected !== []) {
                throw new RuntimeException('New content records appeared after validation. Run a fresh clean import.');
            }
        }
        foreach ($plan->replace as $uid => $original) {
            $this->assertReplaceable($uid, $original);
        }
        foreach ($plan->preserve as $uid => $original) {
            if ($this->findRecord(self::TABLE, $uid) !== $original) {
                throw new RuntimeException('Content UID ' . $uid . ' changed after validation. Run a fresh import.');
            }
        }
    }

    /** @param array<string, mixed> $originalPage */
    private function assertTargetPageCurrent(array $originalPage): void
    {
        $pageFields = array_intersect_key($originalPage, array_flip(['uid', 'pid', 'doktype', 'sys_language_uid']));
        $page = $this->findRecord('pages', (int)$originalPage['uid']);
        if ($page === null || !$this->matches($page, $pageFields)) {
            throw new RuntimeException('The target page changed after validation. Run a fresh import.');
        }
    }

    /** @param array<string, mixed> $record */
    private function hasLinkedRecords(array $record): bool
    {
        $uid = (int)$record['uid'];
        return (int)$record['l18n_parent'] > 0 || $this->hasTranslations($uid) || $this->hasWorkspaceVersions($uid);
    }

    /** @param array<string, mixed> $original */
    private function assertReplaceable(int $uid, array $original): void
    {
        if (
            $this->findRecord(self::TABLE, $uid) !== $original
            || $this->hasTranslations($uid)
            || $this->hasWorkspaceVersions($uid)
        ) {
            throw new RuntimeException(
                'Content UID ' . $uid . ' changed or has connected translations or workspace versions. Replacement stopped.'
            );
        }
    }

    /** @param list<array<string, mixed>> $records */
    private function assertSortingSafe(array $records): void
    {
        if (isset($records[1]) && (int)$records[0]['sorting'] === (int)$records[1]['sorting']) {
            throw new InvalidArgumentException(
                'The target page has duplicate final sorting values. Resolve these before appending content.'
            );
        }
    }

    private function hasWorkspaceVersions(int $uid): bool
    {
        $query = $this->recordQuery(self::TABLE, ['t3ver_oid' => $uid, 'deleted' => 0]);
        return (int)$query->count('*')->executeQuery()->fetchOne() > 0;
    }

    private function hasTranslations(int $uid): bool
    {
        $query = $this->recordQuery(self::TABLE, ['l18n_parent' => $uid, 'deleted' => 0]);
        return (int)$query->count('*')->executeQuery()->fetchOne() > 0;
    }

    /** @return array<string, mixed>|null */
    private function findRecord(string $table, int $uid): ?array
    {
        $record = $this->recordQuery($table, ['uid' => $uid, 'deleted' => 0, 't3ver_wsid' => 0])
            ->select('*')->executeQuery()->fetchAssociative();
        return $record === false ? null : $record;
    }

    /** @return list<array<string, mixed>> */
    private function pageRecords(int $pageId): array
    {
        return $this->recordQuery(self::TABLE, ['pid' => $pageId, 'deleted' => 0, 't3ver_wsid' => 0])
            ->select('*')->orderBy('sorting', 'DESC')->addOrderBy('uid', 'DESC')->executeQuery()->fetchAllAssociative();
    }

    /** @param array<string, int> $criteria */
    private function recordQuery(string $table, array $criteria): QueryBuilder
    {
        $query = $this->connectionPool->getQueryBuilderForTable($table);
        $query->getRestrictions()->removeAll();
        $query->from($table);
        foreach ($criteria as $field => $value) {
            $query->andWhere($query->expr()->eq($field, $query->createNamedParameter($value, Connection::PARAM_INT)));
        }
        return $query;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, string|int> $fields
     */
    private function matches(array $record, array $fields): bool
    {
        return $this->differentFields($record, $fields) === [];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, string|int> $fields
     * @return list<string>
     */
    private function differentFields(array $record, array $fields): array
    {
        $different = [];
        foreach ($fields as $field => $value) {
            if (!array_key_exists($field, $record) || (string)$record[$field] !== (string)$value) {
                $different[] = $field;
            }
        }
        return $different;
    }
}
