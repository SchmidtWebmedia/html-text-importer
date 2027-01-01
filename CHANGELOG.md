# Changelog

## Unreleased

- Normalize HTML formatting whitespace and block line boundaries to prevent extra paragraphs during TYPO3 RTE rendering, while retaining explicit breaks, inline elements, lists and tables.
- Match previously imported unheaded text by its normalized bodytext so formatting-only updates retain existing UIDs.

- Apply `--section-index` to matched existing text elements in update mode, even when their bodytext is unchanged, and report the changed fields in the update plan.

- Add `--clean` to replace all native text records in the target page, column, and language after successfully creating the new content.
- Add `--exclude` to preserve explicitly selected UIDs during clean imports, with dry-run reporting and scope validation.

- Add a non-destructive `--update` mode that matches unique headings, updates changed bodytext in place, and skips unchanged records.
- Insert new sections relative to matched sections while retaining the existing content order and protecting unrelated elements.
- Report `UNCHANGED`, `UPDATED`, `INSERTED`, `NOT_IN_SOURCE`, `PRESERVED`, and `CONFLICT` in update previews, including planned insertion references.
- Reject ambiguous identities and conflicting source order before writing content records. Retain all existing sections during updates.
- Extend unit and functional tests for idempotence, individual settings, insertion order, conflict handling, dry-run, and partial DataHandler failures.

- Add the `html:import` console command for local UTF-8 HTML files and native TYPO3 text content elements.
- Split documents by configurable heading levels while retaining preamble content, source order, and nested structures.
- Sanitize HTML and report unsupported content before updating content records.
- Add section-index, column, language, title-skipping, and dry-run options.
- Support explicit replacement and preservation by UID with scope validation, creation-before-deletion, and partial-failure reporting.
- Add parser unit tests, TYPO3 functional tests, and a GitHub Actions compatibility matrix for TYPO3 12.4, 13.4, and 14.3.
- Verify all import modes locally on TYPO3 12.4.45, 13.4.42, and 14.3.14 (65 tests per version).
