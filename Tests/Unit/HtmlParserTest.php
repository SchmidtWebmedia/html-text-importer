<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchmidtWebmedia\HtmlTextImporter\Model\Section;
use SchmidtWebmedia\HtmlTextImporter\Service\HtmlParser;

final class HtmlParserTest extends TestCase
{
    #[Test]
    public function splitsFullDocumentAtH2AndSkipsTitle(): void
    {
        $result = (new HtmlParser())->parse(file_get_contents(__DIR__ . '/../Fixtures/privacy.html'), ['h2'], true);

        self::assertSame([], $result->errors);
        self::assertCount(2, $result->sections);
        self::assertSame('1. Datenschutz im Überblick', $result->sections[0]->header);
        self::assertSame(2, $result->sections[0]->headerLayout);
        self::assertStringContainsString('<h3>Datenerfassung auf dieser Website</h3>', $result->sections[0]->bodytext);
        self::assertStringNotContainsString('<h2>', $result->sections[0]->bodytext);
        self::assertSame('2. Hosting', $result->sections[1]->header);
        self::assertStringContainsString('<ul><li>Erster Punkt<ul><li>Unterpunkt</li></ul></li><li>Zweiter Punkt</li></ul>', $result->sections[1]->bodytext);
    }

    #[Test]
    public function splitsNestedWrappersAndPreservesPreambleAndHierarchy(): void
    {
        $html = '<main><div><h1>Title</h1><p>Intro</p><h2>First</h2><p>A</p>'
            . '<section><h3>Second</h3><h4>Detail</h4><p>B</p></section><h2>Third</h2></div></main>';
        $result = (new HtmlParser())->parse($html, ['h2', 'h3']);

        self::assertSame([], $result->errors);
        self::assertSame(['', 'First', 'Second', 'Third'], array_map(static fn(Section $section): string => $section->header, $result->sections));
        self::assertSame([0, 2, 3, 2], array_map(static fn(Section $section): int => $section->headerLayout, $result->sections));
        self::assertStringContainsString('<h1>Title</h1>', $result->sections[0]->bodytext);
        self::assertStringContainsString('<p>Intro</p>', $result->sections[0]->bodytext);
        self::assertStringContainsString('<h4>Detail</h4>', $result->sections[2]->bodytext);
        self::assertStringContainsString('<p>B</p>', $result->sections[2]->bodytext);
    }

    #[Test]
    public function skipsOnlyTheLeadingH1(): void
    {
        $result = (new HtmlParser())->parse('<div><h1>Title</h1><p>Intro</p></div><h1>Another</h1><h2>One</h2>', ['h2'], true);
        self::assertSame([], $result->errors);
        self::assertCount(2, $result->sections);
        self::assertStringNotContainsString('Title', $result->sections[0]->bodytext);
        self::assertStringContainsString('<h1>Another</h1>', $result->sections[0]->bodytext);
    }

    #[Test]
    public function preservesUnicodeEntitiesTablesAndDefinitionLists(): void
    {
        $result = (new HtmlParser())->parse('<h2>Ä &amp; <strong>Ö </strong>Ü 漢字</h2>'
            . '<p>Grüße &amp; &#x1F600;</p><table><caption>Costs</caption><thead><tr><th scope="col">Item</th></tr></thead>'
            . '<tbody><tr><td colspan="2">€</td></tr></tbody></table><dl><dt>Term</dt><dd>Definition</dd></dl>');
        self::assertSame([], $result->errors);
        self::assertSame('Ä & Ö Ü 漢字', $result->sections[0]->header);
        self::assertStringContainsString('<p>Grüße &amp; 😀</p>', $result->sections[0]->bodytext);
        self::assertStringContainsString('<th scope="col">Item</th>', $result->sections[0]->bodytext);
        self::assertStringContainsString('<td colspan="2">€</td>', $result->sections[0]->bodytext);
        self::assertStringContainsString("<dl><dt>Term</dt>\n<dd>Definition</dd></dl>", $result->sections[0]->bodytext);
    }

    #[Test]
    public function keepsUtf8AndHtml5EntitiesWithLegacyCharsetMetadata(): void
    {
        $html = "\xEF\xBB\xBF" . '<html><head><meta charset="ISO-8859-1"></head><body>'
            . '<h2>Grüße &NotEqualTilde; &lt;script&gt;</h2><p>Über &NoBreak; &amp;lt;</p></body></html>';
        $result = (new HtmlParser())->parse($html);
        self::assertSame([], $result->errors);
        self::assertSame('Grüße ≂̸ <script>', $result->sections[0]->header);
        self::assertSame('<p>Über ⁠ &amp;lt;</p>', $result->sections[0]->bodytext);
    }

    #[Test]
    public function sanitizesExecutableCodeAndPreservesSafeLinksAndText(): void
    {
        $result = (new HtmlParser())->parse('<h2 id="intro" class="heading"><strong id="nested">Intro</strong></h2><p style="color:red" onclick="evil()">'
            . '<a href="javascript&#58;alert(1)">Unsafe</a><a href="java&#x09;script:alert(1)">Obfuscated</a>'
            . '<a href="data:text/html,test">Data</a><a href="https://example.test/?x=1&amp;y=2">Safe</a>'
            . '<a href="#intro">Anchor</a><a href="mailto:a@example.test">Email</a><a href="/relative">Relative</a></p>'
            . '<script>alert(1)</script><style>p{color:red}</style>');
        self::assertSame([], $result->errors);
        self::assertNotEmpty($result->warnings);
        $body = $result->sections[0]->bodytext;
        self::assertStringContainsString('<a id="intro"></a><a id="nested"></a>', $body);
        self::assertStringContainsString('<a>Unsafe</a><a>Obfuscated</a><a>Data</a>', $body);
        self::assertStringContainsString('href="https://example.test/?x=1&amp;y=2"', $body);
        self::assertStringContainsString('href="#intro"', $body);
        self::assertStringContainsString('href="mailto:a@example.test"', $body);
        self::assertStringContainsString('href="/relative"', $body);
        self::assertStringNotContainsString('javascript', $body);
        self::assertStringNotContainsString('onclick', $body);
        self::assertStringNotContainsString('style=', $body);
        self::assertStringNotContainsString('<script', $body);
    }

    #[Test]
    public function reportsAllUnsupportedContentElements(): void
    {
        $result = (new HtmlParser())->parse('<h2>One</h2><img src="photo.jpg"><iframe src="https://example.test"></iframe><form><input></form><custom>Text</custom>');
        $errors = implode(' ', $result->errors);
        foreach (['img', 'iframe', 'form', 'custom'] as $tag) {
            self::assertStringContainsString('<' . $tag . '>', $errors);
        }
    }

    #[Test]
    public function handlesRecoverableMalformedMarkup(): void
    {
        $result = (new HtmlParser())->parse('<h2>Heading</h2><p>First<p>Second<ul><li>A<li>B</ul>');
        self::assertSame([], $result->errors);
        self::assertStringContainsString("<p>First</p>\n<p>Second</p>", $result->sections[0]->bodytext);
        self::assertStringContainsString('<ul><li>A</li><li>B</li></ul>', $result->sections[0]->bodytext);
    }

    #[Test]
    public function rejectsSplittingInsideListsOrTables(): void
    {
        $result = (new HtmlParser())->parse('<ul><li><h2>A</h2>Text</li></ul>');
        self::assertNotEmpty($result->errors);
    }

    #[Test]
    public function preservesH6InBodytextWhenUsedAsSplitLevel(): void
    {
        $result = (new HtmlParser())->parse('<h6>One</h6><p>A</p><h6>Two</h6>', ['h6']);
        self::assertSame([], $result->errors);
        self::assertNotEmpty($result->warnings);
        self::assertCount(2, $result->sections);
        self::assertSame("<h6>One</h6>\n<p>A</p>", $result->sections[0]->bodytext);
    }

    #[Test]
    public function normalizesMultilineAddressWithoutRemovingIntendedBreaks(): void
    {
        $html = "<h1>Impressum</h1>\r\n\r\n<p>\r\n    Example Name<br />\r\n\tMusterstra&szlig;e 2a<br>\n"
            . "    <br>\n    12345 Musterstadt\n</p>\n\n<p>&nbsp;</p>\n\n<p>Next paragraph</p>";
        $result = (new HtmlParser())->parse($html, ['h2'], true);

        self::assertSame([], $result->errors);
        self::assertCount(1, $result->sections);
        self::assertSame(
            "<p>Example Name<br>Musterstraße 2a<br><br>12345 Musterstadt</p>\n<p> </p>\n<p>Next paragraph</p>",
            $result->sections[0]->bodytext,
        );
    }

    #[Test]
    public function preservesWordSpacingAcrossInlineElementsAndNonBreakingSpaces(): void
    {
        $html = "<h2>Text</h2><p>Alpha\n    <strong>Beta</strong>\n<em>Gamma</em> and\n"
            . "<a href=\"/example\" title=\"Line 1&#10;Line 2\">a\nlink</a>\tend<br>\nlast&nbsp;word</p>"
            . "<p><span>One</span>\n<span>Two</span><span>Three</span></p>";
        $result = (new HtmlParser())->parse($html);

        self::assertSame([], $result->errors);
        self::assertSame(
            '<p>Alpha <strong>Beta</strong> <em>Gamma</em> and '
            . '<a href="/example" title="Line 1&#10;Line 2">a link</a> end<br>last word</p>' . "\n"
            . '<p><span>One</span> <span>Two</span><span>Three</span></p>',
            $result->sections[0]->bodytext,
        );
    }

    #[Test]
    public function formatsCompleteBlocksAndKeepsNestedHtmlStructures(): void
    {
        $html = <<<'HTML'
<h2>Section</h2>
<h3>Detail</h3>

<p>First
    paragraph</p>
<div>
    <p>Wrapped <br />
        text</p>
    <blockquote><p>Quoted</p>
        <p>Second quote</p></blockquote>
</div>
<ul>
    <li>Outer<ul>
        <li>Inner<br>
        More</li>
    </ul></li>
    <li>Other</li>
</ul>
<table>
    <tbody>
        <tr><th>Title</th><td><p>Cell A</p>
            <p>Cell B</p></td></tr>
    </tbody>
</table>
<dl><dt>Term</dt>
    <dd>Definition</dd></dl>
<hr id="divider">
<p>End</p>
HTML;
        $result = (new HtmlParser())->parse($html);
        self::assertSame([], $result->errors);
        $expected = "<h3>Detail</h3>\n<p>First paragraph</p>\n"
            . "<div><p>Wrapped<br>text</p>\n<blockquote><p>Quoted</p>\n<p>Second quote</p></blockquote></div>\n"
            . "<ul><li>Outer<ul><li>Inner<br>More</li></ul></li><li>Other</li></ul>\n"
            . "<table><tbody><tr><th>Title</th><td><p>Cell A</p>\n<p>Cell B</p></td></tr></tbody></table>\n"
            . "<dl><dt>Term</dt>\n<dd>Definition</dd></dl>\n<hr id=\"divider\" />\n<p>End</p>";
        self::assertSame($expected, $result->sections[0]->bodytext);
        self::assertSame($expected, (new HtmlParser())->normalizeBodytext($expected));
    }

    #[Test]
    public function normalizesLegacyStoredParagraphsButKeepsUnsupportedExistingMarkup(): void
    {
        $parser = new HtmlParser();
        $old = "<p>Example Name<br />\n\tMusterstraße 2a<br>\n 12345 Musterstadt</p>\n\n<p>Next</p>";
        $expected = "<p>Example Name<br>Musterstraße 2a<br>12345 Musterstadt</p>\n<p>Next</p>";
        self::assertSame($expected, $parser->normalizeBodytext($old));
        self::assertSame($expected, $parser->normalizeBodytext($expected));
        $unsupported = "<p>Existing text<br>\n<img src=\"photo.jpg\"></p>";
        self::assertSame($unsupported, $parser->normalizeBodytext($unsupported));
    }

    #[DataProvider('emptyDocuments')]
    #[Test]
    public function rejectsEmptyDocuments(string $html): void
    {
        self::assertNotEmpty((new HtmlParser())->parse($html)->errors);
    }

    public static function emptyDocuments(): iterable
    {
        yield [''];
        yield ['<html><head><title>Title</title></head><body> </body></html>'];
        yield ['<p> </p>'];
        yield ["\xff"];
    }
}
