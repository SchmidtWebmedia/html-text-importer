<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateStatus;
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
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ContentUpdaterTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['frontend', 'fluid_styled_content'];
    protected array $testExtensionsToLoad = ['schmidtwebmedia/html-text-importer'];
    private ContentImporter $importer;
    private HtmlParser $parser;
    private ConnectionPool $pool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/update-records.csv');
        $user = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($user);
        $this->pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $this->parser = new HtmlParser();
        $this->importer = new ContentImporter(
            $this->pool,
            GeneralUtility::makeInstance(SiteFinder::class),
            GeneralUtility::makeInstance(PageDoktypeRegistry::class),
        );
    }

    #[Test]
    public function commandPreviewsAndAppliesNonDestructiveUpdateIdempotently(): void
    {
        $before = $this->records();
        $options = ['--file' => __DIR__ . '/../Fixtures/update.html', '--page' => '20', '--update' => true];
        $preview = $this->command();
        self::assertSame(0, $preview->execute($options + ['--dry-run' => true]), $preview->getDisplay());
        $display = $preview->getDisplay();
        self::assertStringContainsString('[UNCHANGED] A – General information (UID: 101)', $display);
        self::assertStringContainsString('[UPDATED] B – Hosting (UID: 102)', $display);
        self::assertStringContainsString('[INSERTED] C – Cookies (after UID: 102)', $display);
        self::assertStringContainsString('[INSERTED] E – Analytics (after UID: 103)', $display);
        self::assertStringContainsString('[PRESERVED] Matomo Opt-out (UID: 104)', $display);
        self::assertStringContainsString('[NOT_IN_SOURCE] Obsolete section (UID: 106)', $display);
        self::assertSame($before, $this->records());

        $apply = $this->command();
        self::assertSame(0, $apply->execute($options), $apply->getDisplay());
        $after = $this->records();
        self::assertCount(count($before) + 2, $after);
        self::assertSame('<p>Updated hosting</p>', $after[102]['bodytext']);
        self::assertSame(
            array_diff_key($before[102], ['bodytext' => true, 'tstamp' => true, 'l18n_diffsource' => true]),
            array_diff_key($after[102], ['bodytext' => true, 'tstamp' => true, 'l18n_diffsource' => true]),
        );
        foreach ([101, 103, 104, 105, 106, 107, 108] as $uid) {
            self::assertSame($before[$uid], $after[$uid]);
        }
        self::assertSame([
            'A – General information', 'B – Hosting', 'C – Cookies', 'D – Contact form', 'E – Analytics',
            'Matomo Opt-out', 'F – User rights', 'Obsolete section',
        ], $this->orderedHeaders());
        foreach ($after as $record) {
            self::assertSame(0, (int)$record['deleted']);
        }
        $repeat = $this->command();
        self::assertSame(0, $repeat->execute($options), $repeat->getDisplay());
        self::assertStringContainsString('[UNCHANGED] B – Hosting (UID: 102)', $repeat->getDisplay());
        self::assertStringContainsString('No database changes performed.', $repeat->getDisplay());
        self::assertSame($after, $this->records());
    }

    #[Test]
    public function insertsGroupsInDenseSortingSpaceWithoutChangingRelativeOrder(): void
    {
        $connection = $this->pool->getConnectionForTable('tt_content');
        foreach ($this->records() as $uid => $record) {
            $connection->update('tt_content', ['sorting' => $uid - 100], ['uid' => $uid]);
        }
        $before = $this->records();
        $html = '<h2>Prefix 1</h2><h2>Prefix 2</h2><h2>A – General information</h2><p>General</p>'
            . '<h2>B – Hosting</h2><p>Old hosting</p><h2>Middle 1</h2><h2>Middle 2</h2>'
            . '<h2>D – Contact form</h2><p>Contact</p><h2>F – User rights</h2><p>Rights</p>'
            . '<h2>Suffix 1</h2><h2>Suffix 2</h2>';
        $plan = $this->importer->planUpdate($this->parser->parse($html), 20);
        self::assertFalse($plan->hasConflicts());
        $result = $this->importer->executeUpdate($plan);
        self::assertSame([], $result->errors);
        self::assertCount(6, $result->created);
        self::assertSame([], $result->updated);
        self::assertSame([], $result->deleted);
        self::assertSame([
            'Prefix 1', 'Prefix 2', 'A – General information', 'B – Hosting', 'Middle 1', 'Middle 2',
            'D – Contact form', 'Matomo Opt-out', 'F – User rights', 'Suffix 1', 'Suffix 2', 'Obsolete section',
        ], $this->orderedHeaders());
        $after = $this->records();
        foreach ($before as $uid => $record) {
            self::assertSame(array_diff_key($record, ['sorting' => true]), array_diff_key($after[$uid], ['sorting' => true]));
        }
    }

    #[Test]
    public function rejectsConflictBeforeAnyContentChanges(): void
    {
        $before = $this->records();
        $html = '<h2>B – Hosting</h2><p>Changed</p><h2>A – General information</h2><p>Changed</p><h2>New</h2>';
        $plan = $this->importer->planUpdate($this->parser->parse($html), 20);
        self::assertTrue($plan->hasConflicts());
        self::assertNotEmpty($this->importer->executeUpdate($plan)->errors);
        self::assertSame($before, $this->records());
        $tester = $this->command();
        $file = tempnam(sys_get_temp_dir(), 'html-update-');
        file_put_contents($file, $html);
        try {
            self::assertSame(1, $tester->execute(['--file' => $file, '--page' => '20', '--update' => true, '--dry-run' => true]));
            self::assertStringContainsString('[CONFLICT]', $tester->getDisplay());
            self::assertStringContainsString('order contradicts', $tester->getDisplay());
            self::assertSame($before, $this->records());
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function rejectsReplaceInUpdateMode(): void
    {
        $before = $this->records();
        $tester = $this->command();
        self::assertSame(2, $tester->execute([
            '--file' => __DIR__ . '/../Fixtures/update.html', '--page' => '20', '--update' => true, '--replace' => '102',
        ]));
        self::assertStringContainsString('--update and --replace cannot be combined.', $tester->getDisplay());
        self::assertSame($before, $this->records());
    }

    #[Test]
    public function preservesExplicitlySelectedMatchingSection(): void
    {
        $before = $this->records();
        $plan = $this->importer->planUpdate($this->parser->parse(file_get_contents(__DIR__ . '/../Fixtures/update.html')), 20, preserve: [102]);
        self::assertSame(UpdateStatus::Preserved, $plan->entries[1]->status);
        $result = $this->importer->executeUpdate($plan);
        self::assertSame([], $result->errors);
        self::assertSame([], $result->updated);
        self::assertCount(2, $result->created);
        self::assertSame($before[102], $this->records()[102]);
    }

    #[Test]
    public function updatesHeaderlessDocumentTitleAndSupportsEmptyTarget(): void
    {
        $original = '<h1>Privacy</h1><p>Old preamble</p><h2>A</h2><p>Body</p>';
        $initial = $this->importer->executeUpdate($this->importer->planUpdate($this->parser->parse($original), 21));
        self::assertSame([], $initial->errors);
        self::assertCount(2, $initial->created);
        $new = '<h1>Privacy</h1><p>New preamble</p><h2>A</h2><p>Body</p>';
        $plan = $this->importer->planUpdate($this->parser->parse($new), 21);
        self::assertFalse($plan->hasConflicts());
        $result = $this->importer->executeUpdate($plan);
        self::assertSame([], $result->errors);
        self::assertSame([$initial->created[0]], $result->updated);
        self::assertSame([], $result->created);
        self::assertSame("<h1>Privacy</h1>\n<p>New preamble</p>", $this->records()[$initial->created[0]]['bodytext']);
    }

    #[Test]
    public function reportsPartialDataHandlerFailureWithoutDeletingContent(): void
    {
        $before = $this->records();
        $plan = $this->importer->planUpdate($this->parser->parse(file_get_contents(__DIR__ . '/../Fixtures/update.html')), 20);
        $real = GeneralUtility::makeInstance(DataHandler::class);
        $failure = $this->createMock(DataHandler::class);
        $failure->errorLog = ['Simulated insertion failure'];
        $failure->expects(self::once())->method('process_datamap');
        GeneralUtility::addInstance(DataHandler::class, $real);
        GeneralUtility::addInstance(DataHandler::class, $failure);
        $result = $this->importer->executeUpdate($plan);
        self::assertSame([102], $result->updated);
        self::assertSame([], $result->created);
        self::assertSame([], $result->deleted);
        self::assertStringContainsString('Simulated insertion failure', implode(' ', $result->errors));
        $after = $this->records();
        foreach ($before as $uid => $record) {
            if ($uid !== 102) {
                self::assertSame($record, $after[$uid]);
            }
        }
    }

    #[Test]
    public function stalePlanStopsBeforeWriting(): void
    {
        $plan = $this->importer->planUpdate($this->parser->parse(file_get_contents(__DIR__ . '/../Fixtures/update.html')), 20);
        $this->pool->getConnectionForTable('tt_content')->update('tt_content', ['bodytext' => '<p>Concurrent edit</p>'], ['uid' => 102]);
        $before = $this->records();
        $result = $this->importer->executeUpdate($plan);
        self::assertNotEmpty($result->errors);
        self::assertSame([], $result->updated);
        self::assertSame([], $result->created);
        self::assertSame($before, $this->records());
    }

    #[Test]
    public function doesNotChangeLinkedTranslations(): void
    {
        $this->pool->getConnectionForTable('tt_content')->update('tt_content', ['l18n_parent' => 102], ['uid' => 108]);
        $before = $this->records();
        $plan = $this->importer->planUpdate($this->parser->parse(file_get_contents(__DIR__ . '/../Fixtures/update.html')), 20);
        self::assertTrue($plan->hasConflicts());
        self::assertStringContainsString('Connected translations', $plan->entries[1]->detail);
        self::assertNotEmpty($this->importer->executeUpdate($plan)->errors);
        self::assertSame($before, $this->records());
    }

    #[Test]
    public function updatesStandaloneContentInSelectedLanguageOnly(): void
    {
        $sitePath = Environment::getConfigPath() . '/sites/update';
        GeneralUtility::mkdir_deep($sitePath);
        $siteConfiguration = str_replace('rootPageId: 9', 'rootPageId: 20', file_get_contents(__DIR__ . '/../Fixtures/site.yaml'));
        file_put_contents($sitePath . '/config.yaml', $siteConfiguration);
        $this->pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 22, 'pid' => 0, 'doktype' => 1, 'title' => 'Translated privacy', 'sys_language_uid' => 1, 'l10n_parent' => 20,
        ]);
        $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
        $siteFinder->getAllSites(false);
        $importer = new ContentImporter($this->pool, $siteFinder, GeneralUtility::makeInstance(PageDoktypeRegistry::class));
        $before = $this->records();
        $plan = $importer->planUpdate($this->parser->parse('<h2>B – Hosting</h2><p>Translated update</p>'), 20, language: 1);
        self::assertFalse($plan->hasConflicts());
        $result = $importer->executeUpdate($plan);
        self::assertSame([], $result->errors);
        self::assertSame([108], $result->updated);
        self::assertSame([], $result->created);
        $after = $this->records();
        self::assertSame('<p>Translated update</p>', $after[108]['bodytext']);
        foreach ($before as $uid => $record) {
            if ($uid !== 108) {
                self::assertSame($record, $after[$uid]);
            }
        }
    }

    #[Test]
    public function sectionIndexOptionUpdatesExistingContentWithIdenticalBodytext(): void
    {
        $connection = $this->pool->getConnectionForTable('tt_content');
        foreach ([101, 102, 103] as $uid) {
            $connection->update('tt_content', ['sectionIndex' => 0], ['uid' => $uid]);
        }
        $before = $this->records();
        $html = '<h2>A – General information</h2><p>General</p><h2>B – Hosting</h2><p>Old hosting</p>'
            . '<h2>D – Contact form</h2><p>Contact</p><h2>F – User rights</h2><p>Rights</p>';
        $file = tempnam(sys_get_temp_dir(), 'html-section-index-');
        file_put_contents($file, $html);
        $options = [
            '--file' => $file, '--page' => '20', '--update' => true, '--section-index' => true, '--preserve' => '103',
        ];
        try {
            $preview = $this->command();
            self::assertSame(0, $preview->execute($options + ['--dry-run' => true]), $preview->getDisplay());
            self::assertStringContainsString('[UPDATED] A – General information (UID: 101)', $preview->getDisplay());
            self::assertStringContainsString('Changed fields: sectionIndex.', $preview->getDisplay());
            self::assertStringContainsString('[PRESERVED] D – Contact form (UID: 103)', $preview->getDisplay());
            self::assertStringContainsString('[UNCHANGED] F – User rights (UID: 105)', $preview->getDisplay());
            self::assertSame($before, $this->records());

            $apply = $this->command();
            self::assertSame(0, $apply->execute($options), $apply->getDisplay());
            $after = $this->records();
            self::assertSame(array_keys($before), array_keys($after));
            foreach ([101, 102] as $uid) {
                self::assertSame(1, (int)$after[$uid]['sectionIndex']);
                $allowed = ['sectionIndex' => true, 'tstamp' => true, 'l18n_diffsource' => true];
                self::assertSame(array_diff_key($before[$uid], $allowed), array_diff_key($after[$uid], $allowed));
            }
            foreach ([103, 104, 105, 106, 107, 108] as $uid) {
                self::assertSame($before[$uid], $after[$uid]);
            }
            $repeat = $this->command();
            self::assertSame(0, $repeat->execute($options), $repeat->getDisplay());
            self::assertStringContainsString('[UNCHANGED] A – General information (UID: 101)', $repeat->getDisplay());
            self::assertStringContainsString('No database changes performed.', $repeat->getDisplay());
            self::assertSame($after, $this->records());
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function sectionIndexOptionUpdatesChangedTextAndEnablesNewSections(): void
    {
        $this->pool->getConnectionForTable('tt_content')->update('tt_content', ['sectionIndex' => 0], ['uid' => 102]);
        $plan = $this->importer->planUpdate(
            $this->parser->parse(file_get_contents(__DIR__ . '/../Fixtures/update.html')),
            20,
            sectionIndex: true,
        );
        self::assertSame(['bodytext' => '<p>Updated hosting</p>', 'sectionIndex' => 1], $plan->entries[1]->fields);
        $result = $this->importer->executeUpdate($plan);
        self::assertSame([], $result->errors);
        self::assertSame([102], $result->updated);
        self::assertCount(2, $result->created);
        $records = $this->records();
        self::assertSame('<p>Updated hosting</p>', $records[102]['bodytext']);
        foreach ([102, ...$result->created] as $uid) {
            self::assertSame(1, (int)$records[$uid]['sectionIndex']);
        }
    }

    #[Test]
    public function updatesPreviouslyImportedUnheadedAddressWithNormalizedHtml(): void
    {
        $legacy = "<p>Example Name<br>\n\tMusterstraße 2a<br>\n\t12345 Musterstadt</p>";
        $this->pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 109, 'pid' => 21, 'CType' => 'text', 'header' => '', 'bodytext' => $legacy, 'sorting' => 256,
        ]);
        $before = $this->records();
        $parsed = $this->parser->parse('<h1>Impressum</h1>' . $legacy, ['h2'], true);
        $plan = $this->importer->planUpdate($parsed, 21);
        self::assertFalse($plan->hasConflicts());
        self::assertSame(UpdateStatus::Updated, $plan->entries[0]->status);
        self::assertSame(109, $plan->entries[0]->uid);
        $result = $this->importer->executeUpdate($plan);
        self::assertSame([], $result->errors);
        self::assertSame([109], $result->updated);
        self::assertSame([], $result->created);
        self::assertSame([], $result->deleted);
        $after = $this->records();
        self::assertSame('<p>Example Name<br>Musterstraße 2a<br>12345 Musterstadt</p>', $after[109]['bodytext']);
        self::assertSame(array_keys($before), array_keys($after));
        $repeat = $this->importer->planUpdate($parsed, 21);
        self::assertSame(UpdateStatus::Unchanged, $repeat->entries[0]->status);
        self::assertSame([], $this->importer->executeUpdate($repeat)->updated);
        self::assertSame($after, $this->records());
    }

    private function command(): CommandTester
    {
        return new CommandTester(GeneralUtility::makeInstance(CommandRegistry::class)->get('html:import'));
    }

    private function records(): array
    {
        $query = $this->pool->getQueryBuilderForTable('tt_content');
        $query->getRestrictions()->removeAll();
        $records = $query->select('*')->from('tt_content')->orderBy('uid')->executeQuery()->fetchAllAssociative();
        return array_column($records, null, 'uid');
    }

    private function orderedHeaders(): array
    {
        $query = $this->pool->getQueryBuilderForTable('tt_content');
        $query->getRestrictions()->removeAll();
        $records = $query->select('header')->from('tt_content')->where(
            'pid = 20', 'colPos = 0', 'sys_language_uid = 0', 'deleted = 0',
        )->orderBy('sorting')->addOrderBy('uid')->executeQuery()->fetchAllAssociative();
        return array_column($records, 'header');
    }
}
