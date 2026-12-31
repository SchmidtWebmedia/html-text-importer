<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Service;

use InvalidArgumentException;
use RuntimeException;
use SchmidtWebmedia\HtmlTextImporter\Model\ImportPlan;
use SchmidtWebmedia\HtmlTextImporter\Model\ImportResult;
use SchmidtWebmedia\HtmlTextImporter\Model\ParseResult;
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
    ): ImportPlan {
        if ($parsed->errors !== [] || $parsed->sections === []) {
            throw new InvalidArgumentException('Cannot plan an import containing HTML errors or no sections.');
        }
        if ($pageId <= 0 || $language < 0) {
            throw new InvalidArgumentException('The page UID must be positive and the language ID non-negative.');
        }
        if (array_intersect($replace, $preserve) !== []) {
            throw new InvalidArgumentException(
                'The same content UID cannot be selected for replacement and preservation.'
            );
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

        $records = $this->pageRecords($pageId);
        $this->assertSortingSafe($records);
        $existing = [];
        foreach ($records as $record) {
            if ((int)$record['colPos'] === $colPos && (int)$record['sys_language_uid'] === $language) {
                $existing[(int)$record['uid']] = $record;
            }
        }
        foreach (array_merge($replace, $preserve) as $uid) {
            if (!isset($existing[$uid])) {
                throw new InvalidArgumentException(
                    'Content UID ' . $uid . ' does not belong to the target page, column and language.'
                );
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
        );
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
                $fields = [
                    'pid' => $lastRecord === null ? $pageId : -(int)$lastRecord['uid'],
                    'CType' => 'text',
                    'header' => $section->header,
                    'header_layout' => $section->headerLayout,
                    'bodytext' => $section->bodytext,
                    'colPos' => $plan->colPos,
                    'sys_language_uid' => $plan->language,
                    'l18n_parent' => 0,
                    'sectionIndex' => (int)$plan->sectionIndex,
                    'hidden' => 0,
                ];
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
                        . $section->header . '". Different or missing fields: ' . $different . '.'
                    );
                }
                if ($lastRecord !== null && (int)$record['sorting'] <= (int)$lastRecord['sorting']) {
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
            $this->assertPlanCurrent($plan);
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

    private function assertPlanCurrent(ImportPlan $plan): void
    {
        $pageFields = array_intersect_key($plan->page, array_flip(['uid', 'pid', 'doktype', 'sys_language_uid']));
        $page = $this->findRecord('pages', (int)$plan->page['uid']);
        if ($page === null || !$this->matches($page, $pageFields)) {
            throw new RuntimeException('The target page changed after validation. Run a fresh import.');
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
