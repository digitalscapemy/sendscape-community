<?php

namespace App\Support;

use DOMDocument;
use DOMElement;

/**
 * Validates an uploaded logo against the parts of the SVG Tiny Portable/Secure
 * profile that inboxes actually reject on. Returns human-readable reasons so
 * the customer knows what to fix in their export, rather than a bare 422.
 *
 * Doubles as the XSS/XXE gate for the public /api/bimi/{token}.svg route: the
 * file is served from our origin, so no scripts, no external references and
 * no DTDs ever get through.
 */
final class BimiSvg
{
    public const MAX_BYTES = 32 * 1024;

    private const FORBIDDEN_ELEMENTS = [
        'script', 'foreignobject', 'image', 'animate', 'animatemotion',
        'animatetransform', 'animatecolor', 'set', 'iframe', 'video', 'audio',
    ];

    /**
     * @return array<int, string> empty when the SVG is acceptable
     */
    public static function errors(string $svg): array
    {
        if (strlen($svg) > self::MAX_BYTES) {
            return ['The file must be 32 KB or smaller.'];
        }

        // Rejected before parsing: a DTD is how entity expansion and XXE get in.
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svg)) {
            return ['Remove the <!DOCTYPE> declaration. SVG Tiny PS files must not contain one.'];
        }

        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || ! $doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            return ['The file is not a valid SVG.'];
        }

        $root = $doc->documentElement;
        $errors = [];

        if ($root->getAttribute('version') !== '1.2' || strtolower($root->getAttribute('baseProfile')) !== 'tiny-ps') {
            $errors[] = 'The <svg> element must have version="1.2" and baseProfile="tiny-ps".';
        }

        if ($root->hasAttribute('x') || $root->hasAttribute('y')) {
            $errors[] = 'Remove the x and y attributes from the <svg> element.';
        }

        $hasTitle = false;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->localName) === 'title' && trim($child->textContent) !== '') {
                $hasTitle = true;
            }
        }
        if (! $hasTitle) {
            $errors[] = 'Add a <title> element (your brand name) directly inside <svg>.';
        }

        $viewBox = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        if (count($viewBox) !== 4 || ! is_numeric($viewBox[2]) || (float) $viewBox[2] <= 0 || (float) $viewBox[2] !== (float) $viewBox[3]) {
            $errors[] = 'The logo must be square: set a viewBox with equal width and height, e.g. viewBox="0 0 512 512".';
        }

        $unsafe = false;
        foreach ($doc->getElementsByTagName('*') as $el) {
            if (in_array(strtolower($el->localName), self::FORBIDDEN_ELEMENTS, true)) {
                $unsafe = true;
            }
            foreach ($el->attributes as $attr) {
                $name = strtolower($attr->localName);
                if (str_starts_with($name, 'on')) {
                    $unsafe = true;
                }
                if ($name === 'href' && ! str_starts_with(trim($attr->value), '#')) {
                    $unsafe = true;
                }
                if (preg_match('/url\(\s*[\'"]?\s*(?!#)/i', $attr->value)) {
                    $unsafe = true;
                }
            }
        }
        foreach ($doc->getElementsByTagName('style') as $style) {
            if (preg_match('/@import|url\(\s*[\'"]?\s*(?!#)/i', $style->textContent)) {
                $unsafe = true;
            }
        }
        if ($unsafe) {
            $errors[] = 'Remove scripts, animations, embedded images, event handlers and external links. SVG Tiny PS allows plain vector shapes only.';
        }

        return $errors;
    }
}
