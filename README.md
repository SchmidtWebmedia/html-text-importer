# HTML Text Importer for TYPO3

**English** · [Deutsch](README.de.md)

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

### Command-line reference

The command accepts named options only. For an import, `--file` and `--page` are mandatory. All other options are optional.

```bash
vendor/bin/typo3 html:import --file=privacy.html --page=9
```

This minimal command immediately appends text elements to column `0` in the default language (`0`), splitting the document at H2 headings. The leading H1 is included and section indexes are disabled. Use `--dry-run` to preview any import mode first.

#### Importer options

Options that take a value can be supplied as `--option=value` or `--option value`. Quote file paths containing spaces. Boolean options such as `--update` are switches and take no value. Comma-separated UID lists accept positive integers (for example `--preserve=42,43`), and duplicate UIDs are ignored.

| Option | Required? | Default if omitted | Description |
| --- | --- | --- | --- |
| `--file=PATH` | Yes | None | A readable, non-empty local UTF-8 HTML file or fragment. Absolute and relative paths are accepted. Relative paths resolve from the command's working directory. Remote URLs are unsupported. |
| `--page=UID` | Yes | None | Positive UID of the target TYPO3 page in the live workspace. Supply the default-language page UID even when importing translated content. The page type must allow content elements. |
| `--col-pos=INTEGER` | No | `0` | Target backend column (`tt_content.colPos`). Use the column position configured in the page layout. Existing-record matching, replacement and preservation are restricted to this column. |
| `--language=ID` | No | `0` | Non-negative TYPO3 site language ID (`sys_language_uid`). For example, `--language=1` targets language ID 1 if it is configured for the site. `0` is the default language. This selects the record language. The HTML text is imported in its original language. |
| `--split-level=LEVELS` | No | `h2` | Start a new text element at every heading of the selected levels. Accepts `h1` through `h6`, for example `--split-level=h2,h3`. Other headings stay in the bodytext at their original level. H6 starts a new element with an H6 body heading. |
| `--skip-h1` | No | Off | Skip the leading H1 document title when it appears before other content. Useful when the TYPO3 page already renders the document title. Subsequent H1 headings follow the normal split rules. |
| `--section-index` | No | Off (new elements: `0`, existing elements: current value) | Enable the native `sectionIndex` flag (`1`) for newly created elements and, with `--update`, uniquely matched existing text elements. This applies even when their bodytext is identical. Omit the option to preserve the existing flag during updates. |
| `--update` | No | Off | Match existing native text elements using unique headings, update changed bodytext and the explicitly requested section-index setting in place, and insert new sections at the corresponding positions. Existing UIDs and other settings are retained. Unchanged elements are skipped, old sections are kept, and conflicts block the plan. |
| `--clean` | No | Off | Reset all existing native text elements in the target scope, including duplicates and hidden elements. The entire source is created with new UIDs before the old selected text elements are deleted. Other content types and protected UIDs are kept. |
| `--exclude=UIDS` | No | None | Protect specific existing UIDs during `--clean`, for example `--exclude=42,43`. Requires `--clean`. Combines with `--preserve`. The full source is still imported, so a protected element with a source heading can remain alongside a newly imported element. |
| `--replace=UIDS` | No | None | Replace only the explicitly selected existing native text elements, for example `--replace=123,456`. Creates and verifies the entire source with new UIDs before deleting the listed old elements. Other existing records are kept. |
| `--preserve=UIDS` | No | None | Explicitly protect existing record UIDs inside the target scope, regardless of content type. With `--update`, protected records are kept as-is. With `--clean`, they are excluded from deletion. With `--replace`, protected UIDs must be different from the replacement UIDs. The default append mode already retains all existing elements. |
| `--dry-run` | No | Off | Analyze and validate the selected operation, display the planned actions and applicable existing UIDs, and exit without changing content records. Update previews also list per-section status, insertion positions and conflicts. When omitted, the selected operation is executed after successful validation. |

All explicit record UIDs must belong to the selected page, column and language. The importer validates the source and selections before changing content records. `--help` and `--version` can be used without the required import options.

#### Import modes and valid combinations

The mode is determined by the selected switch. If none of the mode options is supplied, the default is append mode.

| Mode | Select with | Existing native text elements | New native text elements |
| --- | --- | --- | --- |
| Append (default) | Omit `--update`, `--clean` and `--replace` | All retained | Full source appended on every run, even if identical content already exists. |
| Update | `--update` | Matched elements updated in place if bodytext or an explicitly requested section index differs. Unmatched and unchanged elements retained. | New sections inserted in source order using existing matches. |
| Clean | `--clean` | All text elements in the selected scope deleted after successful creation, except protected UIDs. | Full source created with new UIDs. |
| Selective replacement | `--replace=UIDS` | Only listed text elements deleted after successful creation. | Full source created with new UIDs. |

- Choose at most one of `--update`, `--clean` and `--replace`. These modes are mutually exclusive.
- `--preserve` is available in all modes. `--exclude` is available with `--clean` only. Both lists are combined when supplied together.
- `--replace` and `--preserve` must contain disjoint UID lists.
- `--dry-run` combines with every mode. A preview by itself selects append mode. Use `--update --dry-run` to see which existing text elements would change.
- `--col-pos`, `--language`, `--split-level`, `--skip-h1` and `--section-index` apply to every mode.

#### Standard TYPO3 console options

These optional flags are supplied by TYPO3's Symfony Console application. Their exact availability and output behavior depend on the installed Symfony version. View `vendor/bin/typo3 html:import --help` for the flags supported by your installation.

| Option | Default | Description |
| --- | --- | --- |
| `-h`, `--help` | Off | Display command help and exit. |
| `-V`, `--version` | Off | Display the console application's version and exit. |
| `-q`, `--quiet` | Off | Suppress normal console output. Error output behavior depends on the Symfony version. |
| `--silent` | Off (where supported) | Suppress all console output, including errors. Available with newer Symfony Console versions. |
| `-v`, `-vv`, `-vvv`, `--verbose` | Normal verbosity | Increase console verbosity to verbose, very verbose or debug output. The importer reports its plan at normal verbosity. |
| `--ansi`, `--no-ansi` | Automatic | Force or disable ANSI formatting and colors in console output. |
| `-n`, `--no-interaction` | Off | Disable interactive questions. The importer performs the selected operation without an interactive confirmation, subject to validation. |

These output flags leave the selected import mode unchanged. Use `--dry-run` for an analysis without changes. Exit codes are `0` for a successful import, update, clean import or dry-run, `1` for execution errors, HTML validation failures or update conflicts, and `2` for invalid command options or target selections.

#### Paths in the DDEV development environment

The multi-version DDEV setup in this repository executes `ddev 12 typo3` from `/var/www/html/.Build/12`. The project root is mounted at `/var/www/html`. A file at `public/test_data/datenschutz.html` in the local repository can therefore be passed with either an absolute container path or a path relative to the version's working directory.

```bash
ddev 12 typo3 html:import \
    --file=/var/www/html/public/test_data/datenschutz.html \
    --page=2 \
    --update \
    --dry-run
```

The equivalent relative file option is `--file=../../public/test_data/datenschutz.html`. For the version-specific commands `ddev 13 typo3` and `ddev 14 typo3`, use the corresponding installed TYPO3 version.

### Updating existing text non-destructively

Use `--update` to synchronize a revised HTML document with text elements that have already been imported or created in TYPO3. Preview the changes first using the same page, column, language, and splitting options as the original import.

```bash
vendor/bin/typo3 html:import \
    --file=privacy.html \
    --page=9 \
    --split-level=h2 \
    --skip-h1 \
    --update \
    --dry-run
```

Remove `--dry-run` to apply the plan. To protect specific native text elements from updates, add `--preserve=42,43`. `--replace` and `--clean` are incompatible with `--update`.

#### Matching and preservation

The importer matches native `CType=text` records within the selected page, column, and language using unique heading text. Whitespace in headings is normalized for matching, while letter case, punctuation, and numbering are significant. A title in the leading body heading (for example an imported H1 or H6) can identify a headerless element. A preamble without an identifiable heading can only match by identical normalized bodytext. This lets previously imported text with source-formatting whitespace be identified and normalized while keeping its UID. If substantive content or structure changes and an existing unheaded element cannot be assigned safely, the plan reports a conflict.

Matched text elements keep their UID, native header and header layout, visibility, frame, and other individual settings. The importer passes only changed fields to the DataHandler. In addition to differing sanitized `bodytext`, an explicitly supplied `--section-index` enables `sectionIndex` on matched existing text elements, including those with identical bodytext. Omit the flag to preserve existing section-index settings. Newly inserted elements receive the selected flag value. TYPO3 maintains its usual modification and localization-difference metadata. When the normalized bodytext and all requested values are already stored, the element is skipped, making repeated imports of the same document and options idempotent. Protected and absent source records retain their section-index settings.

All existing sections remain in TYPO3, including sections absent from the source. Other content types and records selected with `--preserve` are protected. Changed text records with connected translations or pending workspace versions are reported as conflicts for manual review, since DataHandler synchronization could affect related records.

#### Insertion order

New sections are inserted directly after the preceding uniquely matched section. Consecutive new sections are inserted in the order they appear in the HTML. At the beginning of a document, new sections are placed immediately before the first following match. An empty target column and language can be initialized at the beginning of the page. A populated target without a unique position reference produces a conflict.

Existing content elements retain their relative order. TYPO3 DataHandler may adjust native sorting values to make room for an insertion. For example, an update with new Cookies and Analytics sections produces the following result.

| Existing order | Updated source | Planned TYPO3 order |
| --- | --- | --- |
| General information | General information | General information |
| Hosting | Hosting (changed) | Hosting (existing UID) |
| Contact form | Cookies | Cookies (new UID) |
| Matomo Opt-out | Contact form | Contact form |
| User rights | Analytics | Analytics (new UID) |
| | User rights | Matomo Opt-out |
| | | User rights |

Duplicate source headings, ambiguous existing headings, conflicting source order, or ambiguous insertion references produce a conflict. The entire update plan is blocked until the conflicts are resolved. Existing sections with changed heading text are treated as separate identities, so the former sections remain in the page.

#### Import report

| Status | Meaning |
| --- | --- |
| `UNCHANGED` | Unique match with identical bodytext and all requested settings already applied. |
| `UPDATED` | Unique match with differing bodytext or a changed explicitly requested section-index setting. The existing UID will be retained. The report lists the changed fields. |
| `INSERTED` | New source section with a determined insertion position. |
| `NOT_IN_SOURCE` | Existing text section whose identity is absent from the source. It remains in TYPO3. |
| `PRESERVED` | Other content type or explicitly protected record. |
| `CONFLICT` | An assignment, record change, or insertion cannot be applied safely. |

The dry-run lists the planned statuses, existing UIDs, and insertion positions, including references to earlier planned sections. If the plan has conflicts, it exits with an error before writing content records. The update mode has no deletion operation. If a DataHandler operation fails during execution, the command stops and reports the UIDs already inserted or updated. A fresh dry-run shows the remaining work before retrying.

### Resetting the target text with a clean import

Use `--clean` to explicitly reset the text content of the selected page, column, and language. This is useful for cleaning up repeated imports or fully replacing a previous document.

```bash
vendor/bin/typo3 html:import \
    --file=privacy.html \
    --page=9 \
    --clean \
    --exclude=42,43 \
    --dry-run
```

The preview lists all native text records (`CType=text`) in the target scope that will be replaced, including hidden elements and duplicate headings. Content elements of other types and records in other pages, columns, or languages are preserved. `--exclude` and `--preserve` can be used together to keep specific records by UID. Every protected UID must belong to the target scope. The complete source document is imported, including headings that coincide with protected records.

Review the preview before removing `--dry-run`. The command creates and verifies the entire new document first, then deletes the selected old text records using DataHandler. The replacement text receives new UIDs. If creating the new records fails, the original records remain. Connected translations and pending workspace versions of selected replacement records require review before a clean import can proceed.

`--clean` is mutually exclusive with `--update` and `--replace`. A readable HTML file is required for the reset and re-import operation.

### Replacing existing text safely

The default import mode appends content in document order to the target column. All existing content is kept by default. To replace selected old text elements, identify their UIDs in the TYPO3 backend and preview the operation. For example, replace text UIDs 123 and 456 while preserving a Matomo opt-out element with UID 42.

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

### HTML normalization for TYPO3 rendering

Before storing bodytext, the importer normalizes source formatting whitespace so that TYPO3's RTE frontend processing can handle complete HTML blocks. Normal HTML whitespace within text is collapsed to a single space where a word separator is needed. Complete paragraphs and headings occupy individual source lines, with single line separators at block boundaries where TYPO3 expects them. Explicit `<br>` tags, consecutive breaks, intentional empty paragraphs, non-breaking spaces, inline formatting, lists, and tables are retained.

For example, the following address is accepted in a formatted source file.

```html
<p>Example Name<br />
    Example Street 2<br />
    12345 Example Town</p>
```

The stored bodytext uses this representation.

```html
<p>Example Name<br>Example Street 2<br>12345 Example Town</p>
```

Each explicit HTML line break remains visible. The additional line breaks and indentation used to format the source file are normalized so that TYPO3's line-based `lib.parseFunc_RTE` does not generate extra paragraphs from them. Use `--update` to apply the normalization to previously imported, uniquely identifiable sections while retaining their UIDs.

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

The unit tests exercise the HTML parser and update planner independently of TYPO3. Functional tests use the TYPO3 testing framework with an isolated SQLite database and exercise all import modes, the native console command, and DataHandler.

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

The full suite has passed locally in DDEV for TYPO3 **12.4.45** (PHP 8.2.36), **13.4.42** (PHP 8.3.37), and **14.3.14** (PHP 8.4.28). Each run completed 27 unit tests and 38 functional tests with 377 assertions in total, including the update and clean modes. The GitHub Actions workflow runs the same suites on future pushes and pull requests.

The public TYPO3 12.4 release line is end-of-life and Composer reports security advisories against its available packages. The isolated v12 compatibility job permits their installation for tests with synthetic data. Use a current, security-maintained TYPO3 release or appropriate extended support for actual sites. The extension's Composer configuration retains normal advisory blocking.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
