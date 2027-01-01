<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Tests\Functional;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SchmidtWebmedia\HtmlTextImporter\Service\ContentImporter;
use SchmidtWebmedia\HtmlTextImporter\Service\HtmlParser;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Console\CommandRegistry;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\DataHandling\PageDoktypeRegistry;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ContentImporterTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['frontend', 'fluid_styled_content'];
    protected array $testExtensionsToLoad = ['schmidtwebmedia/html-text-importer'];
    private ContentImporter $importer;
    private HtmlParser $parser;
    private ConnectionPool $pool;
    private SiteFinder $siteFinder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/records.csv');
        $backendUser = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
        $this->pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $this->siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
        $this->importer = new ContentImporter(
            $this->pool,
            $this->siteFinder,
            GeneralUtility::makeInstance(PageDoktypeRegistry::class),
        );
        $this->parser = new HtmlParser();
    }

    #[Test]
    public function createsNativeContentInOrderAndKeepsExistingRecords(): void
    {
        $before = $this->records();
        $plan = $this->importer->plan($this->parser->parse('<h2>One</h2><p>A</p><h2>Two</h2><p>B</p>'), 9, 0, 0, true);
        $result = $this->importer->execute($plan);
        self::assertSame([], $result->errors);
        self::assertCount(2, $result->created);
        self::assertSame([], $result->deleted);
        $after = $this->records();
        foreach ($before as $uid => $record) {
            self::assertSame($record, $after[$uid]);
        }
        [$first, $second] = $result->created;
        self::assertSame('text', $after[$first]['CType']);
        self::assertSame('One', $after[$first]['header']);
        self::assertSame('<p>A</p>', $after[$first]['bodytext']);
        self::assertSame(2, (int)$after[$first]['header_layout']);
        self::assertSame(1, (int)$after[$first]['sectionIndex']);
        self::assertSame('Two', $after[$second]['header']);
        self::assertGreaterThan((int)$after[$first]['sorting'], (int)$after[$second]['sorting']);
        self::assertGreaterThan((int)$before[15]['sorting'], (int)$after[$first]['sorting']);
    }

    #[Test]
    public function replacesOnlySelectedTextRecords(): void
    {
        $before = $this->records();
        $plan = $this->importer->plan($this->parser->parse('<h2>Replacement</h2><p>New</p>'), 9, 0, 0, false, [11], [12]);
        $result = $this->importer->execute($plan);
        self::assertSame([], $result->errors);
        self::assertSame([11], $result->deleted);
        self::assertCount(1, $result->created);
        $after = $this->records();
        self::assertSame(1, (int)$after[11]['deleted']);
        foreach ([12, 13, 14, 15] as $uid) {
            self::assertSame($before[$uid], $after[$uid]);
        }
        self::assertSame('Replacement', $after[$result->created[0]]['header']);
    }

    #[Test]
    public function dryRunDoesNotChangeRecords(): void
    {
        $before = $this->records();
        $tester = new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
        $exit = $tester->execute(['--file' => __DIR__ . '/../Fixtures/privacy.html', '--page' => '9', '--skip-h1' => true, '--dry-run' => true, '--replace' => '11', '--preserve' => '12']);
        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringContainsString('[REPLACE] Old text', $tester->getDisplay());
        self::assertStringContainsString('[KEEP] Matomo Opt-out', $tester->getDisplay());
        self::assertStringContainsString('No database changes performed.', $tester->getDisplay());
        self::assertSame($before, $this->records());
    }

    #[Test]
    #[DataProvider('invalidSelections')]
    public function rejectsInvalidSelections(int $page, array $replace, array $preserve): void
    {
        $before = $this->records();
        try {
            $this->importer->plan($this->parser->parse('<h2>New</h2>'), $page, 0, 0, false, $replace, $preserve);
            self::fail('Expected validation to fail.');
        } catch (InvalidArgumentException) {
            self::assertSame($before, $this->records());
        }
    }

    public static function invalidSelections(): iterable
    {
        yield 'nonexistent page' => [999, [], []];
        yield 'wrong content type' => [9, [12], []];
        yield 'wrong column' => [9, [13], []];
        yield 'wrong page' => [9, [14], []];
        yield 'overlap' => [9, [11], [11]];
        yield 'missing preserved record' => [9, [], [999]];
    }

    #[Test]
    public function creationFailureDoesNotDeleteOriginalRecords(): void
    {
        $before = $this->records();
        $plan = $this->importer->plan($this->parser->parse('<h2>First</h2><h2>Second</h2>'), 9, 0, 0, false, [11]);
        $realHandler = GeneralUtility::makeInstance(DataHandler::class);
        $failingHandler = $this->createMock(DataHandler::class);
        $failingHandler->errorLog = ['Simulated creation error'];
        $failingHandler->expects(self::once())->method('process_datamap');
        GeneralUtility::addInstance(DataHandler::class, $realHandler);
        GeneralUtility::addInstance(DataHandler::class, $failingHandler);
        $result = $this->importer->execute($plan);
        self::assertCount(1, $result->created);
        self::assertSame([], $result->deleted);
        self::assertStringContainsString('Simulated creation error', implode(' ', $result->errors));
        $after = $this->records();
        foreach ($before as $uid => $record) {
            self::assertSame($record, $after[$uid]);
        }
    }

    #[Test]
    public function deletionFailureReportsCompletedOperations(): void
    {
        $plan = $this->importer->plan($this->parser->parse('<h2>New</h2>'), 9, 0, 0, false, [11, 15], [12]);
        $creationHandler = GeneralUtility::makeInstance(DataHandler::class);
        $deletionHandler = GeneralUtility::makeInstance(DataHandler::class);
        $failingHandler = $this->createMock(DataHandler::class);
        $failingHandler->errorLog = ['Simulated deletion error'];
        $failingHandler->method('process_cmdmap');
        GeneralUtility::addInstance(DataHandler::class, $creationHandler);
        GeneralUtility::addInstance(DataHandler::class, $deletionHandler);
        GeneralUtility::addInstance(DataHandler::class, $failingHandler);

        $result = $this->importer->execute($plan);
        self::assertCount(1, $result->created);
        self::assertSame([11], $result->deleted, implode(' | ', $result->errors));
        self::assertStringContainsString('Simulated deletion error', implode(' ', $result->errors), json_encode($result));
        self::assertSame(0, (int)$this->records()[15]['deleted']);
        self::assertSame(0, (int)$this->records()[12]['deleted']);
    }

    #[Test]
    public function rejectsConnectedTranslationsBeforeAnyChanges(): void
    {
        $this->pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 9, 'CType' => 'text', 'header' => 'Translation', 'sys_language_uid' => 1, 'l18n_parent' => 11,
        ]);
        $before = $this->records();
        try {
            $this->importer->plan($this->parser->parse('<h2>New</h2>'), 9, 0, 0, false, [11]);
            self::fail('Expected selection validation to fail.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('connected translations', $exception->getMessage());
            self::assertSame($before, $this->records());
        }
    }

    #[Test]
    public function commandImportsThroughRegisteredService(): void
    {
        $tester = new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
        $exit = $tester->execute(['--file' => __DIR__ . '/../Fixtures/privacy.html', '--page' => '9', '--skip-h1' => true, '--col-pos' => '1']);
        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringContainsString('Import completed.', $tester->getDisplay());
        $records = $this->records();
        $newRecords = array_slice($records, -2);
        self::assertSame('1. Datenschutz im Überblick', $newRecords[0]['header']);
        self::assertSame('2. Hosting', $newRecords[1]['header']);
        self::assertSame([1, 1], array_map(static fn(array $record): int => (int)$record['colPos'], $newRecords));
    }

    #[Test]
    public function createsStandaloneContentForConfiguredLanguage(): void
    {
        $sitePath = Environment::getConfigPath() . '/sites/privacy';
        GeneralUtility::mkdir_deep($sitePath);
        copy(__DIR__ . '/../Fixtures/site.yaml', $sitePath . '/config.yaml');
        $this->pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 19, 'pid' => 0, 'doktype' => 1, 'title' => 'Datenschutz', 'sys_language_uid' => 1, 'l10n_parent' => 9,
        ]);
        $this->siteFinder->getAllSites(false);
        $plan = $this->importer->plan($this->parser->parse('<h2>Überschrift</h2><p>Inhalt</p>'), 9, 0, 1);
        $result = $this->importer->execute($plan);
        self::assertSame([], $result->errors);
        self::assertCount(1, $result->created);
        $record = $this->records()[$result->created[0]];
        self::assertSame(1, (int)$record['sys_language_uid']);
        self::assertSame(0, (int)$record['l18n_parent']);
        self::assertSame(9, (int)$record['pid']);
        self::assertSame('Überschrift', $record['header']);
    }

    #[Test]
    public function rejectsUnsupportedHtmlBeforeWriting(): void
    {
        $before = $this->records();
        $file = tempnam(sys_get_temp_dir(), 'html-import-test-');
        file_put_contents($file, '<h2>Title</h2><p>Text</p><img src="file.jpg">');
        try {
            $tester = new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
            $exit = $tester->execute(['--file' => $file, '--page' => '9', '--replace' => '11']);
            self::assertSame(1, $exit);
            self::assertStringContainsString('Unsupported content element <img>', $tester->getDisplay());
            self::assertSame($before, $this->records());
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function cleanPreviewsAndReplacesOnlyScopedTextElementsExceptExcludedUids(): void
    {
        $connection = $this->pool->getConnectionForTable('tt_content');
        $connection->insert('tt_content', [
            'uid' => 16, 'pid' => 9, 'CType' => 'text', 'header' => 'Old text', 'bodytext' => '<p>Old</p>',
            'colPos' => 0, 'sys_language_uid' => 0, 'sorting' => 1280,
        ]);
        $connection->insert('tt_content', [
            'uid' => 17, 'pid' => 9, 'CType' => 'text', 'header' => 'Other language', 'bodytext' => '<p>Other</p>',
            'colPos' => 0, 'sys_language_uid' => 1, 'sorting' => 1536,
        ]);
        $before = $this->records();
        $options = [
            '--file' => __DIR__ . '/../Fixtures/privacy.html', '--page' => '9', '--skip-h1' => true,
            '--clean' => true, '--exclude' => '15,12,15', '--preserve' => '12',
        ];
        $preview = new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
        self::assertSame(0, $preview->execute($options + ['--dry-run' => true]), $preview->getDisplay());
        self::assertStringContainsString('clean (dry-run)', $preview->getDisplay());
        self::assertStringContainsString('[REPLACE] Old text (UID: 11)', $preview->getDisplay());
        self::assertStringContainsString('[REPLACE] Old text (UID: 16)', $preview->getDisplay());
        self::assertStringContainsString('[KEEP] Hidden text (UID: 15)', $preview->getDisplay());
        self::assertStringContainsString('[KEEP] Matomo Opt-out (UID: 12)', $preview->getDisplay());
        self::assertSame($before, $this->records());

        $apply = new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
        self::assertSame(0, $apply->execute($options), $apply->getDisplay());
        $after = $this->records();
        self::assertSame(1, (int)$after[11]['deleted']);
        self::assertSame(1, (int)$after[16]['deleted']);
        foreach ([12, 13, 14, 15, 17] as $uid) {
            self::assertSame($before[$uid], $after[$uid]);
        }
        $newRecords = array_values(array_diff_key($after, $before));
        self::assertCount(2, $newRecords);
        self::assertSame('1. Datenschutz im Überblick', $newRecords[0]['header']);
        self::assertSame('2. Hosting', $newRecords[1]['header']);
        self::assertSame([0, 0], array_map(static fn(array $record): int => (int)$record['deleted'], $newRecords));
    }

    #[Test]
    public function cleanWithoutExclusionsResetsAllTargetTextRecords(): void
    {
        $before = $this->records();
        $plan = $this->importer->plan($this->parser->parse('<h2>Reset</h2><p>New text</p>'), 9, clean: true);
        self::assertEqualsCanonicalizing([11, 15], array_keys($plan->replace));
        $result = $this->importer->execute($plan);
        self::assertSame([], $result->errors);
        self::assertEqualsCanonicalizing([11, 15], $result->deleted);
        self::assertCount(1, $result->created);
        $after = $this->records();
        foreach ([12, 13, 14] as $uid) {
            self::assertSame($before[$uid], $after[$uid]);
        }
        self::assertSame('Reset', $after[$result->created[0]]['header']);
    }

    #[Test]
    #[DataProvider('invalidCleanOptions')]
    public function rejectsConflictingCleanOptionsBeforeWriting(array $options): void
    {
        $before = $this->records();
        $tester = new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
        self::assertSame(2, $tester->execute($options + [
            '--file' => __DIR__ . '/../Fixtures/privacy.html', '--page' => '9',
        ]));
        self::assertSame($before, $this->records());
    }

    public static function invalidCleanOptions(): iterable
    {
        yield 'clean and update' => [['--clean' => true, '--update' => true]];
        yield 'clean and replace' => [['--clean' => true, '--replace' => '11']];
        yield 'exclude without clean' => [['--exclude' => '11']];
        yield 'exclude from another page' => [['--clean' => true, '--exclude' => '14']];
        yield 'invalid exclude UID' => [['--clean' => true, '--exclude' => '0']];
    }

    #[Test]
    public function cleanRejectsRecordsAddedAfterValidation(): void
    {
        $plan = $this->importer->plan($this->parser->parse('<h2>Reset</h2><p>New text</p>'), 9, clean: true);
        $this->pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 9, 'CType' => 'text', 'header' => 'Concurrent addition', 'sorting' => 1280,
        ]);
        $before = $this->records();
        $result = $this->importer->execute($plan);
        self::assertStringContainsString('New content records appeared after validation', implode(' ', $result->errors));
        self::assertSame([], $result->created);
        self::assertSame([], $result->deleted);
        self::assertSame($before, $this->records());
    }

    #[Test]
    public function cleanKeepsAllOriginalRecordsWhenCreationFails(): void
    {
        $before = $this->records();
        $plan = $this->importer->plan($this->parser->parse('<h2>First</h2><h2>Second</h2>'), 9, clean: true);
        $realHandler = GeneralUtility::makeInstance(DataHandler::class);
        $failingHandler = $this->createMock(DataHandler::class);
        $failingHandler->errorLog = ['Simulated creation error'];
        $failingHandler->expects(self::once())->method('process_datamap');
        GeneralUtility::addInstance(DataHandler::class, $realHandler);
        GeneralUtility::addInstance(DataHandler::class, $failingHandler);
        $result = $this->importer->execute($plan);
        self::assertCount(1, $result->created);
        self::assertSame([], $result->deleted);
        self::assertStringContainsString('Simulated creation error', implode(' ', $result->errors));
        $after = $this->records();
        foreach ($before as $uid => $record) {
            self::assertSame($record, $after[$uid]);
        }
    }

    #[Test]
    public function storesCompleteParagraphsForTypo3RteLineProcessing(): void
    {
        $html = "<h2>Address</h2>\n<p>Example Name<br />\n    Musterstraße 2a<br />\n    12345 Musterstadt</p>"
            . "\n\n<h3>Contact</h3>\n<p>Phone<br>\n    Email</p>\n<hr>\n<p>End</p>";
        $plan = $this->importer->plan($this->parser->parse($html), 9);
        $result = $this->importer->execute($plan);
        self::assertSame([], $result->errors);
        self::assertCount(1, $result->created);
        $stored = $this->records()[$result->created[0]]['bodytext'];
        $expected = "<p>Example Name<br>Musterstraße 2a<br>12345 Musterstadt</p>\n"
            . "<h3>Contact</h3>\n<p>Phone<br>Email</p>\n<hr />\n<p>End</p>";
        self::assertSame($expected, $stored);

        $renderer = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        // These are the encapsLines settings from the standard lib.parseFunc_RTE configuration.
        $rendered = $renderer->encaps_lineSplit($stored, [
            'encapsTagList' => 'p,pre,h1,h2,h3,h4,h5,h6,hr,dt',
            'nonWrappedTag' => 'P',
            'innerStdWrap_all.' => ['ifBlank' => '&nbsp;'],
        ]);
        self::assertSame($expected, $rendered);
    }

    private function records(): array
    {
        $query = $this->pool->getQueryBuilderForTable('tt_content');
        $query->getRestrictions()->removeAll();
        $records = $query->select('*')->from('tt_content')->orderBy('uid')->executeQuery()->fetchAllAssociative();
        return array_column($records, null, 'uid');
    }
}
