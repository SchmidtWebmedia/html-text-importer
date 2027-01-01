<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchmidtWebmedia\HtmlTextImporter\Model\Section;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateEntry;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateStatus;
use SchmidtWebmedia\HtmlTextImporter\Service\HtmlParser;
use SchmidtWebmedia\HtmlTextImporter\Service\UpdatePlanner;

final class UpdatePlannerTest extends TestCase
{
    #[Test]
    public function assignsUpdatesAndInsertsUsingExistingSectionsAsReferences(): void
    {
        $records = [
            $this->record(11, 'A', '<p>A</p>'),
            $this->record(12, 'B', '<p>Old</p>'),
            $this->record(14, 'D', '<p>D</p>'),
            $this->record(15, 'Matomo Opt-out', '', 'html'),
            $this->record(16, 'F', '<p>F</p>'),
            $this->record(17, 'Obsolete', '<p>Keep this</p>'),
        ];
        $sections = (new HtmlParser())->parse('<h2>A</h2><p>A</p><h2>B</h2><p>New</p><h2>C</h2><p>C</p>'
            . '<h2>D</h2><p>D</p><h2>E</h2><p>E</p><h2>F</h2><p>F</p>')->sections;
        $entries = (new UpdatePlanner())->plan($sections, $records, 0, 0);
        self::assertSame([
            UpdateStatus::Unchanged, UpdateStatus::Updated, UpdateStatus::Inserted, UpdateStatus::Unchanged,
            UpdateStatus::Inserted, UpdateStatus::Unchanged, UpdateStatus::Preserved, UpdateStatus::NotInSource,
        ], $this->statuses($entries));
        self::assertSame(12, $entries[1]->uid);
        self::assertSame(12, $entries[2]->afterUid);
        self::assertSame(14, $entries[4]->afterUid);
        self::assertSame(15, $entries[6]->uid);
        self::assertSame(17, $entries[7]->uid);
    }

    #[Test]
    public function placesGroupsBeforeFirstAndAfterLastMatchWithoutMovingExistingRecords(): void
    {
        $records = [
            $this->record(1, 'Widget', '', 'html'),
            $this->record(2, 'A'),
            $this->record(3, 'B'),
            $this->record(4, 'Last widget', '', 'html'),
        ];
        $sections = $this->sections('Prefix 1', 'Prefix 2', 'A', 'Middle 1', 'Middle 2', 'B', 'Suffix 1', 'Suffix 2');
        $entries = (new UpdatePlanner())->plan($sections, $records, 0, 0);
        self::assertSame(1, $entries[0]->afterUid);
        self::assertSame(0, $entries[1]->afterEntry);
        self::assertSame(2, $entries[3]->afterUid);
        self::assertSame(3, $entries[4]->afterEntry);
        self::assertSame(3, $entries[6]->afterUid);
        self::assertSame(6, $entries[7]->afterEntry);
    }

    #[Test]
    public function reportsOrderConflictsAndAmbiguousHeadings(): void
    {
        $planner = new UpdatePlanner();
        $records = [$this->record(1, 'A'), $this->record(2, 'B')];
        $reversed = $planner->plan($this->sections('B', 'A'), $records, 0, 0);
        self::assertSame(UpdateStatus::Conflict, $reversed[1]->status);
        self::assertStringContainsString('order', $reversed[1]->detail);
        $duplicateSource = $planner->plan($this->sections('A', 'A'), $records, 0, 0);
        self::assertSame(UpdateStatus::Conflict, $duplicateSource[0]->status);
        self::assertSame(UpdateStatus::Conflict, $duplicateSource[1]->status);
        self::assertSame(UpdateStatus::Conflict, $duplicateSource[2]->status);
        self::assertSame(UpdateStatus::NotInSource, $duplicateSource[3]->status);
        $duplicateRecords = $planner->plan($this->sections('A'), [...$records, $this->record(3, 'A')], 0, 0);
        self::assertSame(UpdateStatus::Conflict, $duplicateRecords[0]->status);
        self::assertStringContainsString('Multiple existing records', $duplicateRecords[0]->detail);
    }

    #[Test]
    public function reportsMissingPositionAndAllowsAnEmptyTarget(): void
    {
        $planner = new UpdatePlanner();
        $records = [$this->record(1, 'Other')];
        $entries = $planner->plan($this->sections('New'), $records, 0, 0);
        self::assertSame(UpdateStatus::Conflict, $entries[0]->status);
        self::assertStringContainsString('insertion position', $entries[0]->detail);
        self::assertSame(UpdateStatus::NotInSource, $entries[1]->status);
        $empty = $planner->plan($this->sections('New', 'Second'), $records, 1, 0);
        self::assertSame(UpdateStatus::Inserted, $empty[0]->status);
        self::assertSame(0, $empty[0]->afterUid);
        self::assertSame(0, $empty[1]->afterEntry);
    }

    #[Test]
    public function respectsScopeAndExplicitPreservationAndNormalizesHeadingWhitespace(): void
    {
        $records = [
            $this->record(1, 'A   Title', '<p>Old</p>'),
            $this->record(2, 'A Title', '<p>Other column</p>', colPos: 1),
            $this->record(3, 'A Title', '<p>Other language</p>', language: 1),
            $this->record(4, 'B', '<p>B</p>'),
        ];
        $entries = (new UpdatePlanner())->plan([
            new Section('A Title', 2, '<p>New</p>'), new Section('New', 2, ''), new Section('B', 2, '<p>B</p>'),
        ], $records, 0, 0, [1]);
        self::assertSame([UpdateStatus::Preserved, UpdateStatus::Inserted, UpdateStatus::Unchanged], $this->statuses($entries));
        self::assertSame(1, $entries[1]->afterUid);
    }

    #[Test]
    public function matchesLeadingBodyHeadingAndOnlyIdenticalUnheadedPreamble(): void
    {
        $planner = new UpdatePlanner();
        $records = [
            $this->record(1, '', '<h1>Title</h1><p>Old</p>'),
            $this->record(2, 'A'),
        ];
        $entries = $planner->plan([
            new Section('', 0, '<h1>Title</h1><p>New</p>'), new Section('A', 2, ''),
        ], $records, 0, 0);
        self::assertSame(UpdateStatus::Updated, $entries[0]->status);
        self::assertSame(1, $entries[0]->uid);
        $plain = [$this->record(1, '', '<p>Preamble</p>'), $this->record(2, 'A')];
        $same = $planner->plan([new Section('', 0, '<p>Preamble</p>'), new Section('A', 2, '')], $plain, 0, 0);
        self::assertSame(UpdateStatus::Unchanged, $same[0]->status);
        $changed = $planner->plan([new Section('', 0, '<p>Changed</p>'), new Section('A', 2, '')], $plain, 0, 0);
        self::assertSame(UpdateStatus::Conflict, $changed[0]->status);
        self::assertStringContainsString('unheaded text', $changed[0]->detail);
    }

    #[Test]
    public function rejectsAnAmbiguousSortingReference(): void
    {
        $first = $this->record(1, 'A');
        $duplicateSorting = $this->record(2, 'Widget', '', 'html');
        $duplicateSorting['sorting'] = $first['sorting'];
        $entries = (new UpdatePlanner())->plan($this->sections('A', 'New'), [$first, $duplicateSorting], 0, 0);
        self::assertSame(UpdateStatus::Conflict, $entries[1]->status);
        self::assertStringContainsString('sorting value', $entries[1]->detail);
    }

    #[Test]
    public function considersAnExistingNullBodytextEquivalentToAnEmptySection(): void
    {
        $records = [$this->record(1, 'Heading', null)];
        $entries = (new UpdatePlanner())->plan($this->sections('Heading'), $records, 0, 0);
        self::assertSame(UpdateStatus::Unchanged, $entries[0]->status);
        self::assertSame(1, $entries[0]->uid);
    }

    #[Test]
    public function plansOnlyChangedFieldsWhenSectionIndexIsRequested(): void
    {
        $records = [
            $this->record(1, 'A', '<p>Same</p>'),
            $this->record(2, 'B', '<p>Old</p>'),
            $this->record(3, 'C', '<p>Same</p>', sectionIndex: 1),
            $this->record(4, 'D', '<p>Protected</p>'),
            $this->record(5, 'Absent'),
        ];
        $sections = [
            new Section('A', 2, '<p>Same</p>'), new Section('B', 2, '<p>New</p>'),
            new Section('C', 2, '<p>Same</p>'), new Section('D', 2, '<p>Protected</p>'),
        ];
        $planner = new UpdatePlanner();
        $default = $planner->plan($sections, $records, 0, 0, [4]);
        self::assertSame(UpdateStatus::Unchanged, $default[0]->status);
        self::assertSame([], $default[0]->fields);
        self::assertSame(['bodytext' => '<p>New</p>'], $default[1]->fields);

        $enabled = $planner->plan($sections, $records, 0, 0, [4], sectionIndex: true);
        self::assertSame([
            UpdateStatus::Updated, UpdateStatus::Updated, UpdateStatus::Unchanged,
            UpdateStatus::Preserved, UpdateStatus::NotInSource,
        ], $this->statuses($enabled));
        self::assertSame(['sectionIndex' => 1], $enabled[0]->fields);
        self::assertSame(['bodytext' => '<p>New</p>', 'sectionIndex' => 1], $enabled[1]->fields);
        self::assertSame([], $enabled[2]->fields);
        self::assertSame([], $enabled[3]->fields);
        self::assertSame([], $enabled[4]->fields);
    }

    private function record(
        int $uid,
        string $header,
        ?string $bodytext = '',
        string $type = 'text',
        int $colPos = 0,
        int $language = 0,
        int $sectionIndex = 0,
    ): array {
        return ['uid' => $uid, 'header' => $header, 'bodytext' => $bodytext, 'CType' => $type, 'colPos' => $colPos,
            'sys_language_uid' => $language, 'sorting' => $uid * 256, 'sectionIndex' => $sectionIndex];
    }

    /** @return list<Section> */
    private function sections(string ...$headings): array
    {
        return array_map(static fn(string $heading): Section => new Section($heading, 2, ''), $headings);
    }

    /** @param list<UpdateEntry> $entries @return list<UpdateStatus> */
    private function statuses(array $entries): array
    {
        return array_map(static fn(UpdateEntry $entry): UpdateStatus => $entry->status, $entries);
    }
}
