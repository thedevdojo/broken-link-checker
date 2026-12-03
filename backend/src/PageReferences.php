<?php

namespace DevDojo\BrokenLinks;

use Dom\Element;
use Dom\HTMLDocument;
use Throwable;

/**
 * What one compiled page points at: every link a visitor can follow and
 * every file the page loads, each with the words beside it (so a result can
 * say "the link “Our team”" rather than quote a path), and every id a
 * `#fragment` can land on.
 *
 * Read with the HTML5 parser rather than a pattern: the words of
 * `<a href="/team">Meet <em>the</em> team</a>` are its text content, and an
 * unquoted `id=pricing` is valid HTML a pattern would miss. A page that will
 * not parse yields nothing, never an exception: the check is a report, and
 * one unreadable page must not stop it.
 */
class PageReferences
{
    /** The most characters of a link's words a result carries. */
    protected const TEXT_LIMIT = 80;

    /**
     * Attributes read as "the page loads this file", by element.
     *
     * @var array<string, list<string>>
     */
    protected const FILE_ATTRIBUTES = [
        'img' => ['src', 'srcset'],
        'source' => ['src', 'srcset'],
        'video' => ['src', 'poster'],
        'audio' => ['src'],
        'track' => ['src'],
        'script' => ['src'],
        'link' => ['href'],
    ];

    /** `<link>` relations that name a file the page needs; the rest (canonical, preconnect…) are not loads. */
    protected const FILE_LINK_RELATIONS = ['stylesheet', 'icon', 'apple-touch-icon', 'manifest', 'preload', 'modulepreload'];

    /**
     * @return array{references: list<array{kind: 'link'|'file', raw: string, text: string}>, anchors: array<string, true>}
     *                                                                                                                      `raw` is the attribute as the parser reads it
     *                                                                                                                      (entities decoded); `anchors` holds every `id`
     *                                                                                                                      on the page and the `name` of every `<a>`.
     */
    public static function read(string $html): array
    {
        if (trim($html) === '') {
            return ['references' => [], 'anchors' => []];
        }

        try {
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        } catch (Throwable) {
            return ['references' => [], 'anchors' => []];
        }

        $references = [];

        foreach ($document->getElementsByTagName('a') as $anchor) {
            if ($anchor->hasAttribute('href')) {
                $references[] = ['kind' => 'link', 'raw' => (string) $anchor->getAttribute('href'), 'text' => self::textOf($anchor)];
            }
        }

        foreach (self::FILE_ATTRIBUTES as $tag => $attributes) {
            foreach ($document->getElementsByTagName($tag) as $element) {
                if ($tag === 'link' && ! self::isFileLink($element)) {
                    continue;
                }

                foreach ($attributes as $attribute) {
                    if (! $element->hasAttribute($attribute)) {
                        continue;
                    }

                    $value = (string) $element->getAttribute($attribute);

                    foreach ($attribute === 'srcset' ? self::srcsetUrls($value) : [$value] as $raw) {
                        $references[] = ['kind' => 'file', 'raw' => $raw, 'text' => self::fileTextOf($element, $tag)];
                    }
                }
            }
        }

        $anchors = [];

        foreach ($document->querySelectorAll('[id]') as $element) {
            $anchors[(string) $element->getAttribute('id')] = true;
        }

        foreach ($document->querySelectorAll('a[name]') as $element) {
            $anchors[(string) $element->getAttribute('name')] = true;
        }

        unset($anchors['']);

        return ['references' => $references, 'anchors' => $anchors];
    }

    /** The words of a link: its text, else what it is labelled, else its picture's description. */
    protected static function textOf(Element $anchor): string
    {
        $text = self::collapse((string) $anchor->textContent);

        foreach (['aria-label', 'title'] as $attribute) {
            if ($text === '') {
                $text = self::collapse((string) $anchor->getAttribute($attribute));
            }
        }

        if ($text === '') {
            foreach ($anchor->getElementsByTagName('img') as $image) {
                $text = self::collapse((string) $image->getAttribute('alt'));

                if ($text !== '') {
                    break;
                }
            }
        }

        return self::limit($text);
    }

    /** The words of a file reference: a picture's description, else what the tag is. */
    protected static function fileTextOf(Element $element, string $tag): string
    {
        $text = self::collapse((string) $element->getAttribute('alt'));

        if ($text === '' && $tag === 'link') {
            $text = self::collapse((string) $element->getAttribute('rel'));
        }

        if ($text === '' && $tag === 'source') {
            $parent = $element->parentElement;
            $tag = $parent instanceof Element ? strtolower($parent->tagName) : 'source';
        }

        return self::limit($text !== '' ? $text : $tag);
    }

    protected static function isFileLink(Element $link): bool
    {
        $relations = preg_split('/\s+/', strtolower(trim((string) $link->getAttribute('rel')))) ?: [];

        return array_intersect($relations, self::FILE_LINK_RELATIONS) !== [];
    }

    /**
     * The addresses in a `srcset`: each candidate is an address and an
     * optional descriptor, separated by commas.
     *
     * @return list<string>
     */
    protected static function srcsetUrls(string $srcset): array
    {
        $urls = [];

        foreach (preg_split('/,\s+|,(?=\S*\s+\d)/', $srcset) ?: [] as $candidate) {
            $url = trim((string) strtok(trim($candidate), " \t\n\r"));

            if ($url !== '') {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    protected static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    protected static function limit(string $text): string
    {
        return mb_strlen($text) > self::TEXT_LIMIT ? rtrim(mb_substr($text, 0, self::TEXT_LIMIT - 1)).'…' : $text;
    }
}
