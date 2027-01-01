<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Service;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use InvalidArgumentException;
use SchmidtWebmedia\HtmlTextImporter\Model\ParseResult;
use SchmidtWebmedia\HtmlTextImporter\Model\Section;

final class HtmlParser
{
    private const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const WRAPPERS = ['div', 'span', 'main', 'article', 'section', 'header', 'footer'];
    private const BLOCK_ELEMENTS = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'hr', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'blockquote', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'div',
    ];
    private const LINE_CONTAINERS = ['div', 'blockquote', 'dl', 'dd', 'td', 'th'];
    private const ELEMENTS = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'br', 'hr', 'strong', 'b', 'em', 'i',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'a', 'blockquote', 'sub', 'sup', 'table',
        'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'div', 'span',
    ];

    /** @param list<string> $splitLevels */
    public function parse(string $html, array $splitLevels = ['h2'], bool $skipH1 = false): ParseResult
    {
        if ($splitLevels === [] || array_diff($splitLevels, self::HEADINGS) !== []) {
            throw new InvalidArgumentException('Split levels must be a comma-separated selection of h1 through h6.');
        }
        if (trim($html) === '' || !preg_match('//u', $html) || str_contains($html, "\0")) {
            return new ParseResult([], [], [], ['The document must contain non-empty, valid UTF-8 HTML.']);
        }

        [$document, $parseErrors] = $this->loadDocument($html);
        if ($document === null) {
            return new ParseResult([], [], [], ['The HTML document could not be parsed.']);
        }

        $warnings = [];
        $errors = [];
        foreach ($parseErrors as $parseError) {
            // libxml's HTML4 parser flags HTML5 structural wrappers as unknown tags.
            if ($parseError->code === 801) {
                continue;
            }
            $message = sprintf('HTML parser (line %d): %s', $parseError->line, trim($parseError->message));
            if ($parseError->level === LIBXML_ERR_FATAL) {
                $errors[] = $message;
            } else {
                $warnings[] = $message;
            }
        }

        $xpath = new DOMXPath($document);
        foreach ($xpath->query('/html/head/*') as $element) {
            if ($element instanceof DOMElement && !in_array($element->tagName, ['title', 'meta'], true)) {
                if (in_array($element->tagName, ['script', 'style', 'link'], true)) {
                    $warnings[] = 'Removed unsupported <' . $element->tagName . '> from the document head.';
                } else {
                    $errors[] = 'Unsupported element <' . $element->tagName . '> in the document head.';
                }
            }
        }

        $blocks = [];
        foreach ($xpath->query('/html/body') as $body) {
            $this->sanitizeChildren($body, $warnings, $errors);
            foreach ($body->childNodes as $node) {
                array_push($blocks, ...$this->headingBlocks($node));
            }
        }

        $headings = [];
        $headingNodes = $xpath->query('/html/body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]');
        foreach ($headingNodes as $heading) {
            $headings[] = strtoupper($heading->nodeName) . ' ' . $this->headingText($heading);
        }

        $sections = [];
        $header = '';
        $headerLayout = 0;
        $bodyNodes = [];
        $hasContent = false;
        $atStart = true;
        foreach ($blocks as $block) {
            $isHeading = $block instanceof DOMElement && in_array($block->tagName, self::HEADINGS, true);
            if ($atStart && $isHeading && $block->tagName === 'h1' && $skipH1) {
                $atStart = false;
                continue;
            }
            if ($this->hasContent($block, false)) {
                $atStart = false;
            }
            if ($isHeading && in_array($block->tagName, $splitLevels, true)) {
                if ($header !== '' || $hasContent) {
                    $sections[] = new Section($header, $headerLayout, $this->serializeContent($bodyNodes));
                }
                $header = '';
                $headerLayout = 0;
                $bodyNodes = [];
                $hasContent = false;
                $title = $this->headingText($block);
                if ($title === '') {
                    $errors[] = 'A split heading <' . $block->tagName . '> is empty.';
                } elseif ($block->tagName === 'h6') {
                    $warnings[] = 'H6 headings remain in the bodytext because the standard header layout has no H6 value.';
                    $bodyNodes[] = $block;
                    $hasContent = true;
                } elseif (
                    $block->getElementsByTagName('a')->length > 0
                    || $block->getElementsByTagName('sub')->length > 0
                    || $block->getElementsByTagName('sup')->length > 0
                ) {
                    $errors[] = 'A split heading contains inline markup incompatible with the header field: ' . $title;
                } else {
                    $header = $title;
                    $headerLayout = (int)substr($block->tagName, 1);
                    // Preserve fragment targets of headings promoted to the native header field.
                    $headingElements = [$block, ...iterator_to_array($block->getElementsByTagName('*'))];
                    foreach ($headingElements as $headingElement) {
                        if ($headingElement->hasAttribute('id')) {
                            $anchor = $document->createElement('a');
                            $anchor->setAttribute('id', $headingElement->getAttribute('id'));
                            $bodyNodes[] = $anchor;
                        }
                    }
                }
                continue;
            }

            if ($block instanceof DOMElement) {
                foreach ($splitLevels as $level) {
                    if ($block->getElementsByTagName($level)->length > 0) {
                        $errors[] = 'Cannot split a heading inside <' . $block->tagName
                            . '> without breaking its structure.';
                    }
                }
            }
            $bodyNodes[] = $block;
            $hasContent = $hasContent || $this->hasContent($block);
        }
        if ($header !== '' || $hasContent) {
            $sections[] = new Section($header, $headerLayout, $this->serializeContent($bodyNodes));
        }
        if ($sections === [] && $errors === []) {
            $errors[] = 'No importable content was found.';
        }

        return new ParseResult(
            $sections,
            $headings,
            array_values(array_unique($warnings)),
            array_values(array_unique($errors)),
        );
    }

    public function normalizeBodytext(string $html): string
    {
        if (trim($html) === '' || !preg_match('//u', $html) || str_contains($html, "\0")) {
            return $html;
        }
        [$document] = $this->loadDocument($html);
        if ($document === null) {
            return $html;
        }
        $xpath = new DOMXPath($document);
        $body = $xpath->query('/html/body')->item(0);
        if ($body === null || $xpath->query('/html/head/*')->length > 0) {
            return $html;
        }
        // Existing records may contain markup that the importer did not create.
        foreach ($xpath->query('/html/body//*') as $element) {
            if (!in_array($element->nodeName, self::ELEMENTS, true)) {
                return $html;
            }
        }
        if ($xpath->query('/html/body//comment() | /html/body//processing-instruction()')->length > 0) {
            return $html;
        }
        return $this->serializeContent(iterator_to_array($body->childNodes));
    }

    public function leadingHeading(string $html): ?string
    {
        if (trim($html) === '' || !preg_match('//u', $html) || str_contains($html, "\0")) {
            return null;
        }
        [$document] = $this->loadDocument($html);
        if ($document === null) {
            return null;
        }
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('/html/body') as $body) {
            foreach ($body->childNodes as $node) {
                foreach ($this->headingBlocks($node) as $block) {
                    if ($block instanceof DOMElement && in_array($block->tagName, self::HEADINGS, true)) {
                        $heading = $this->headingText($block);
                        return $heading !== '' ? $heading : null;
                    }
                    if ($this->hasContent($block, false)) {
                        return null;
                    }
                    if ($block instanceof DOMElement && !in_array($block->tagName, [...self::WRAPPERS, 'a', 'p'], true)) {
                        return null;
                    }
                }
            }
        }
        return null;
    }

    /** @return array{?DOMDocument, list<\LibXMLError>} */
    private function loadDocument(string $html): array
    {
        $html = $this->prepareHtml($html);
        $document = new DOMDocument('1.0', 'UTF-8');
        $previousErrorSetting = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
            $parseErrors = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorSetting);
        }
        $document->encoding = 'UTF-8';
        return [$loaded ? $document : null, $parseErrors];
    }

    private function prepareHtml(string $html): string
    {
        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        }
        // libxml implements HTML4 entities and can override its encoding based on a meta tag.
        // Numeric references preserve UTF-8 and HTML5 entities without exposing decoded markup.
        $html = preg_replace_callback('/&[a-zA-Z][a-zA-Z0-9]+;/', static function (array $match): string {
            $decoded = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $match[0]) {
                return $match[0];
            }
            return mb_encode_numericentity($decoded, [0, 0x10ffff, 0, 0x1fffff], 'UTF-8');
        }, $html);
        return mb_encode_numericentity($html, [0x80, 0x10ffff, 0, 0x1fffff], 'UTF-8');
    }

    /**
     * @param list<string> $warnings
     * @param list<string> $errors
     */
    private function sanitizeChildren(DOMNode $parent, array &$warnings, array &$errors): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof DOMText) {
                continue;
            }
            if (!$node instanceof DOMElement) {
                $parent->removeChild($node);
                continue;
            }
            $tag = $node->tagName;
            if (in_array($tag, ['script', 'style', 'link'], true)) {
                $warnings[] = 'Removed unsupported <' . $tag . '>.';
                $parent->removeChild($node);
                continue;
            }
            if (!in_array($tag, self::ELEMENTS, true) && !in_array($tag, self::WRAPPERS, true)) {
                $errors[] = 'Unsupported content element <' . $tag . '> must be reviewed before import.';
                $parent->removeChild($node);
                continue;
            }
            foreach (iterator_to_array($node->attributes) as $attribute) {
                $name = $attribute->name;
                $value = $attribute->value;
                if ($name === 'href' && $tag === 'a') {
                    if (!$this->isSafeUrl($value)) {
                        $warnings[] = 'Removed an unsafe link URL.';
                        $node->removeAttribute($name);
                    }
                    continue;
                }
                if (in_array($name, ['id', 'title', 'lang'], true) || ($tag === 'a' && $name === 'name')
                    || ($name === 'dir' && in_array(strtolower($value), ['ltr', 'rtl', 'auto'], true))) {
                    continue;
                }
                if (in_array($tag, ['td', 'th'], true) && in_array($name, ['colspan', 'rowspan'], true)
                    && (preg_match('/^[1-9][0-9]*$/D', $value) || ($name === 'rowspan' && $value === '0'))) {
                    continue;
                }
                if (
                    $tag === 'th' && $name === 'scope'
                    && in_array($value, ['row', 'col', 'rowgroup', 'colgroup'], true)
                ) {
                    continue;
                }
                if (($tag === 'ol' && $name === 'start' || $tag === 'li' && $name === 'value')
                    && preg_match('/^-?[0-9]+$/D', $value)) {
                    continue;
                }
                if ($tag === 'ol' && $name === 'reversed') {
                    continue;
                }
                if ($tag === 'ol' && $name === 'type' && in_array($value, ['1', 'A', 'a', 'I', 'i'], true)) {
                    continue;
                }
                $warnings[] = 'Removed attribute ' . $name . ' from <' . $tag . '>.';
                $node->removeAttribute($name);
            }
            $this->sanitizeChildren($node, $warnings, $errors);
            if (!in_array($tag, self::ELEMENTS, true)) {
                $replacement = $node->ownerDocument->createElement('div');
                foreach ($node->attributes as $attribute) {
                    $replacement->setAttribute($attribute->name, $attribute->value);
                }
                while ($node->firstChild !== null) {
                    $replacement->appendChild($node->firstChild);
                }
                $parent->replaceChild($replacement, $node);
            }
        }
    }

    private function isSafeUrl(string $url): bool
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $url) || str_contains($url, '\\')) {
            return false;
        }
        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', trim($url), $matches)) {
            return in_array(strtolower($matches[1]), ['http', 'https', 'mailto', 'tel'], true);
        }
        return true;
    }

    /** @return list<DOMNode> */
    private function headingBlocks(DOMNode $node): array
    {
        if (!$node instanceof DOMElement || !in_array($node->tagName, self::WRAPPERS, true)) {
            return [$node];
        }
        $blocks = [];
        $wrapper = $node->cloneNode(false);
        foreach ($node->childNodes as $child) {
            foreach ($this->headingBlocks($child) as $block) {
                if ($block instanceof DOMElement && in_array($block->tagName, self::HEADINGS, true)) {
                    if ($wrapper->hasChildNodes() || $wrapper->hasAttribute('id')) {
                        $blocks[] = $wrapper;
                    }
                    $blocks[] = $block;
                    $wrapper = $node->cloneNode(false);
                    $wrapper->removeAttribute('id');
                } else {
                    $wrapper->appendChild($block->cloneNode(true));
                }
            }
        }
        if ($wrapper->hasChildNodes() || $wrapper->hasAttribute('id')) {
            $blocks[] = $wrapper;
        }
        return $blocks;
    }

    /** @param list<DOMNode> $nodes */
    private function serializeContent(array $nodes, ?DOMElement $parent = null): string
    {
        $blockContext = $parent === null || $this->isBlockElement($parent);
        $separateBlocks = $parent === null || in_array($parent->tagName, self::LINE_CONTAINERS, true);
        $html = '';
        $previousRendered = null;
        foreach ($nodes as $index => $node) {
            if ($node instanceof DOMText) {
                $text = preg_replace('/[ \t\r\n\f]+/', ' ', $node->nodeValue);
                $previous = $nodes[$index - 1] ?? null;
                $next = $nodes[$index + 1] ?? null;
                if (($blockContext && $previous === null) || $this->isWhitespaceBoundary($previous)) {
                    $text = ltrim($text, ' ');
                }
                if (($blockContext && $next === null) || $this->isWhitespaceBoundary($next)) {
                    $text = rtrim($text, ' ');
                }
                if ($text === '') {
                    continue;
                }
                $markup = $node->ownerDocument->saveHTML($node->ownerDocument->createTextNode($text));
            } elseif ($node instanceof DOMElement) {
                $markup = $this->serializeElement($node);
            } else {
                continue;
            }

            // TYPO3's RTE renderer expects each complete block to occupy its own line.
            if ($separateBlocks && $previousRendered !== null
                && ($this->isBlockElement($previousRendered) || $this->isBlockElement($node))) {
                $html .= "\n";
            }
            $html .= $markup;
            $previousRendered = $node;
        }
        return $html;
    }

    private function serializeElement(DOMElement $element): string
    {
        // Serialize only the element shell to preserve attribute escaping, including literal line breaks in titles.
        $shell = $element->ownerDocument->saveHTML($element->cloneNode(false));
        $shell = str_replace(["\r", "\n", "\t", "\f"], ['&#13;', '&#10;', '&#9;', '&#12;'], $shell);
        if ($element->tagName === 'br') {
            return $shell;
        }
        if ($element->tagName === 'hr') {
            // TYPO3's encapsLines recognizes a standalone horizontal rule as a self-closing tag.
            return substr($shell, 0, -1) . ' />';
        }
        $closingTag = '</' . $element->tagName . '>';
        $openingTag = str_ends_with($shell, $closingTag) ? substr($shell, 0, -strlen($closingTag)) : $shell;
        return $openingTag . $this->serializeContent(iterator_to_array($element->childNodes), $element) . $closingTag;
    }

    private function isBlockElement(?DOMNode $node): bool
    {
        return $node instanceof DOMElement && in_array($node->tagName, self::BLOCK_ELEMENTS, true);
    }

    private function isWhitespaceBoundary(?DOMNode $node): bool
    {
        return $this->isBlockElement($node) || ($node instanceof DOMElement && $node->tagName === 'br');
    }

    private function headingText(DOMNode $heading): string
    {
        return trim(preg_replace('/[ \t\r\n\f]+/', ' ', $this->headingTextContent($heading)));
    }

    private function headingTextContent(DOMNode $heading): string
    {
        $text = '';
        foreach ($heading->childNodes as $child) {
            $text .= match (true) {
                $child instanceof DOMText => $child->nodeValue,
                $child->nodeName === 'br' => ' ',
                default => $this->headingTextContent($child),
            };
        }
        return $text;
    }

    private function hasContent(DOMNode $node, bool $includeAnchors = true): bool
    {
        if (preg_match('/[^\s\x{00a0}]/u', $node->textContent)) {
            return true;
        }
        if ($node instanceof DOMElement
            && (in_array($node->tagName, ['br', 'hr', 'table'], true)
                || ($includeAnchors && ($node->hasAttribute('id') || $node->hasAttribute('name'))))) {
            return true;
        }
        foreach ($node->childNodes as $child) {
            if ($this->hasContent($child, $includeAnchors)) {
                return true;
            }
        }
        return false;
    }
}
