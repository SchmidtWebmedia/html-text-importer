# HTML Text Importer for TYPO3

HTML Text Importer is a developer tool for importing structured local HTML documents into regular TYPO3 text content elements (`tt_content`, `CType=text`). It is especially useful for privacy policies, legal notices, terms and conditions, and other long-form documents with headings.

Each selected heading starts a new content element. The heading becomes its native `header`, the original level becomes `header_layout`, and the following content becomes `bodytext`. The importer retains the document's wording and language, the order of its sections, and nested text structures.

All content records use standard TYPO3 fields and can be edited in the backend, exported, or deployed to a TYPO3 system **without this extension installed**. The extension requires no database schema changes, custom content types, frontend plugins, or rendering templates.

## Requirements

- A Composer-based TYPO3 installation with `typo3/cms-fluid-styled-content` and an existing target page.
- PHP 8.2 or newer and the DOM, libxml, and mbstring extensions.
- A UTF-8 encoded local HTML file.

TYPO3 12.4, 13.4, and 14.3 are covered by the compatibility test matrix and have passed local tests. See [Testing](#testing) for verified patch versions. The target TYPO3 installation must meet its own PHP and system requirements.

## Installation

During development, add the checked-out extension as a Composer path repository in your TYPO3 project. Adjust the path to the extension as needed.

```bash
composer config repositories.html-text-importer path ../html-text-importer
composer require schmidtwebmedia/html-text-importer:@dev
```

For developer-only use, install it as a development dependency instead.

```bash
composer require --dev schmidtwebmedia/html-text-importer:@dev
```

After the package is published to Packagist, the path repository is optional and you can use `composer require schmidtwebmedia/html-text-importer` or `composer require --dev schmidtwebmedia/html-text-importer`.

Check the command registration using `vendor/bin/typo3 html:import --help`. Run the following commands in the TYPO3 project directory.

## Usage

Preview a privacy policy import on page 9, using H2 headings to split the document.

```bash
vendor/bin/typo3 html:import \
    --file=privacy.html \
    --page=9 \
    --split-level=h2 \
    --skip-h1 \
    --section-index \
    --dry-run
```

Review the recognized headings, new elements, kept records, warnings, and any errors. Remove `--dry-run` to perform the import.

Multiple heading levels and a target column or language can be selected.

```bash
vendor/bin/typo3 html:import \
    --file=terms.html \
    --page=9 \
    --col-pos=1 \
    --language=1 \
    --split-level=h2,h3
```

The target page UID is the default-language page UID. A non-default language must be configured for its site. Translated imports create standalone content records in that language, suitable for free-mode content editing.

### CLI options

| Option | Default | Description |
| --- | --- | --- |
| `--file` | Required | Path to a readable local UTF-8 HTML file. |
| `--page` | Required | UID of the target page in the live workspace. |
| `--col-pos` | `0` | Target column position (`colPos`). |
| `--language` | `0` | Target site language ID (`sys_language_uid`). |
| `--split-level` | `h2` | Comma-separated heading levels from `h1` through `h6`. |
| `--skip-h1` | Off | Skip the leading H1 document title when it precedes the document's other content. |
| `--section-index` | Off | Set the native `sectionIndex` field on created elements. |
| `--dry-run` | Off | Parse, validate, and display the plan without modifying content records. |
| `--replace` | None | Comma-separated positive UIDs of existing native text elements to delete after successful creation of the new elements. |
| `--preserve` | None | Comma-separated positive UIDs of records to explicitly keep. They may have any content type. |

Exit codes are `0` for a successful import or dry-run, `1` for execution or HTML validation failures, and `2` for invalid command options or target selections.

### Replacing existing text safely

Imports append content in document order to the target column. All existing content is kept by default. To replace selected old text elements, identify their UIDs in the TYPO3 backend and preview the operation. For example, replace text UIDs 123 and 456 while preserving a Matomo opt-out element with UID 42.

```bash
vendor/bin/typo3 html:import \
    --file=privacy.html \
    --page=9 \
    --skip-h1 \
    --section-index \
    --replace=123,456 \
    --preserve=42 \
    --dry-run
```

After review, use the same command without `--dry-run`. All selected records must exist on the target page and match the column and language. Replacement only accepts `CType=text`. Conflicting selections, connected translations and pending workspace versions of replacement records are rejected.

The command creates and verifies all new records before deleting any old ones. New elements are appended in their source order. The original UIDs are replaced by new UIDs, so review existing links to those old content UIDs and rearrange other elements in the backend if their placement requires it.

DataHandler operations can commit independently. If an operation fails, further operations stop and the command reports the UIDs it created and deleted. Review the backend and the TYPO3 logs before retrying. An import may leave successfully created elements alongside the original text. Run on a local development copy of the site before transferring the resulting records.

## Supported HTML

Both complete HTML documents and fragments are accepted. For full documents, the visible body is imported. The document head is metadata.

- Headings `h1` through `h6`
- Paragraphs, line breaks, and horizontal rules (`p`, `br`, `hr`)
- Inline formatting (`strong`, `b`, `em`, `i`, `sub`, `sup`)
- Ordered and unordered lists (`ol`, `ul`, `li`), including nested lists
- Definition lists (`dl`, `dt`, `dd`)
- Hyperlinks and anchors (`a`)
- Block quotes (`blockquote`)
- Tables (`table`, `caption`, `thead`, `tbody`, `tfoot`, `tr`, `th`, `td`), including column and row spans
- Neutral wrappers (`div`, `span`) and common structural wrappers (`main`, `article`, `section`, `header`, `footer`)

Text before the first matching heading is imported as a headerless text element. Unselected headings remain in the bodytext at their original levels. H6 can start a section, but is stored as an H6 heading in its bodytext because the standard TYPO3 header layouts only cover H1–H5.

For example, the following fragment with `--skip-h1 --split-level=h2` creates two content elements.

```html
<h1>Privacy policy</h1>
<h2>1. Overview</h2>
<p>General information.</p>
<h3>Data collection</h3>
<p>Further information.</p>
<h2>2. Hosting</h2>
<ul><li>First point</li><li>Second point</li></ul>
```

The first element has `header=1. Overview`, `header_layout=2` and a body containing the paragraph, H3, and second paragraph. The second has `header=2. Hosting`, `header_layout=2` and a body containing the list.

### Sanitization and limitations

The parser uses PHP DOM and XPath with network access disabled. It retains safe links, including relative URLs, fragments, and the HTTP, HTTPS, mailto and tel schemes. Embedded scripts, stylesheets, inline event handlers, inline styling and custom CSS classes are removed and reported. The text of links with unsafe URLs is retained while the unsafe link target is removed. External resources are never fetched.

Content-bearing elements outside the supported allowlist, such as images, audio, video, iframes, forms or unknown tags, cause the import to stop before modifying records. Geometric layouts and custom content blocks are outside the scope of text import. Review HTML parser warnings where malformed markup was recovered.

Native header fields hold plain text (up to 255 characters). Inline styling in promoted headings becomes plain text. Headings with links, subscript or superscript that would lose semantics when promoted are reported as errors. Split levels inside a list, table or similar structure are rejected if splitting would break that structure. Fragment IDs on promoted headings are retained as anchors at the start of the corresponding body. Site-specific frontend rendering and later RTE edits may affect how imported HTML or its anchors are displayed, so verify them in the target website.

## Example with eRecht24

Save the HTML output for your legal document from eRecht24 to a local UTF-8 file (for example `datenschutz.html`). The workflow works the same way for any other HTML provider.

```bash
vendor/bin/typo3 html:import \
    --file=datenschutz.html \
    --page=9 \
    --split-level=h2 \
    --skip-h1 \
    --section-index \
    --dry-run
```

Check that the page already provides the document title before using `--skip-h1`. Review the preview and perform the import without `--dry-run`. If the document includes a provider widget or opt-out control, retain an existing corresponding TYPO3 element using `--preserve` and review any unsupported markup separately.

## Exporting and importing with EXT:impexp

Install TYPO3's standard Import / Export extension in both systems (`composer require typo3/cms-impexp`). After the HTML import, review the new text elements in the local backend and export only the intended content UIDs. For example, if the importer reports new UIDs 201 and 202, create an XML file using the standard TYPO3 console command.

```bash
vendor/bin/typo3 impexp:export --type=xml \
    --record=tt_content:201 --record=tt_content:202 privacy
```

Transfer the export file reported by the command to the target system. Use the UID of the target system's existing page (25 in this example).

```bash
vendor/bin/typo3 impexp:import /path/to/privacy.xml 25
```

You can also use the Import / Export module in the TYPO3 backend. Review the import preview, page, column and language mappings on the target system before importing. See the [EXT:impexp documentation](https://docs.typo3.org/c/typo3/cms-impexp/14.3/en-us/Usage/CommandLine.html) for the available options.

The exported native text elements have no dependency on HTML Text Importer. The production system only needs its usual TYPO3 content rendering configuration.

## Testing

The unit tests run the HTML parser independently of TYPO3. Functional tests use the TYPO3 testing framework with an isolated SQLite database and exercise the native console command and DataHandler.

```bash
composer update
vendor/bin/phpunit -c phpunit.xml
TYPO3_PATH_ROOT="$PWD/public" vendor/bin/phpunit -c phpunit.functional.xml
```

The GitHub Actions workflow runs the following matrix with a compatible PHPUnit and testing framework for each target.

| TYPO3 | PHP | Testing framework | PHPUnit |
| --- | --- | --- | --- |
| 12.4 | 8.2 | 8.x | 10.5 |
| 13.4 | 8.3 | 9.x | 11.5 |
| 14.3 | 8.4 | 9.x | 11.5 |


The full suite has passed locally in DDEV for TYPO3 **12.4.45** (PHP 8.2.36), **13.4.42** (PHP 8.3.37), and **14.3.14** (PHP 8.4.28). Each run completed 14 unit tests and 15 functional tests with 122 assertions in total. The GitHub Actions workflow runs the same suites on future pushes and pull requests.

The public TYPO3 12.4 release line is end-of-life and Composer reports security advisories against its available packages. The isolated v12 compatibility job permits their installation for tests with synthetic data. Use a current, security-maintained TYPO3 release or appropriate extended support for actual sites. The extension's Composer configuration retains normal advisory blocking.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
