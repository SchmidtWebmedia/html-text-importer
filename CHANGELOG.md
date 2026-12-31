# Changelog

## Unreleased

- Add the `html:import` console command for local UTF-8 HTML files and native TYPO3 text content elements.
- Split documents by configurable heading levels while retaining preamble content, source order, and nested structures.
- Sanitize HTML and report unsupported content before updating content records.
- Add section-index, column, language, title-skipping, and dry-run options.
- Support explicit replacement and preservation by UID with scope validation, creation-before-deletion, and partial-failure reporting.
- Add parser unit tests, TYPO3 functional tests, and a GitHub Actions compatibility matrix for TYPO3 12.4, 13.4, and 14.3.
- Verify the test suites locally on TYPO3 12.4.45, 13.4.42, and 14.3.14.
