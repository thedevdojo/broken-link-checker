<?php

namespace DevDojo\BrokenLinks;

/**
 * Where a link is written, and how to change it there.
 *
 * A compiled page's `href="/team"` was written somewhere in the site's
 * sources (a page, a layout, a section component, a collection's JSON), and
 * that is where a fix has to land, or the next compile puts the old address
 * straight back. The one reading shared by the check (which files hold this
 * link?) and the fix (change it in each of them): the address exactly as the
 * page spelt it, standing alone, in every spelling a source can give it:
 * HTML's (`&amp;` for `&`, which the parser decoded on the way in), JSON's
 * (`\/`), and the bare one.
 *
 * "Standing alone" is stricter for a bare word than for a path: `/team` may
 * sit between the commas and spaces of a `srcset`, but `about` (a relative
 * link) or `#pricing` counts only inside a quote or a bracket, so a sentence
 * that says "about", or a stylesheet's `#pricing {`, is never taken for the
 * link and never rewritten.
 */
class SourceLinks
{
    public static function contains(string $contents, string $raw): bool
    {
        if ($raw === '') {
            return false;
        }

        foreach (array_keys(self::spellings($raw)) as $spelling) {
            if (str_contains($contents, (string) $spelling) && preg_match(self::pattern($raw, (string) $spelling), $contents) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$contents` with every standalone occurrence of any of `$raws` swapped
     * for `$to`, in the reference's own spelling: an address JSON escaped as
     * `\/team` becomes `\/our-team`, and one written with `&amp;` keeps its
     * entities, so the file still reads.
     *
     * @param  list<string>  $raws
     * @return array{contents: string, count: int}
     */
    public static function rewrite(string $contents, array $raws, string $to): array
    {
        $count = 0;

        foreach ($raws as $raw) {
            if ($raw === '' || $raw === $to) {
                continue;
            }

            foreach (self::spellings($raw) as $spelling => $spell) {
                if (! str_contains($contents, (string) $spelling)) {
                    continue;
                }

                $contents = (string) preg_replace(self::pattern($raw, (string) $spelling), self::escapeReplacement($spell($to)), $contents, -1, $replaced);
                $count += $replaced;
            }
        }

        return ['contents' => $contents, 'count' => $count];
    }

    /**
     * Every way a source can spell `$raw`, each with how to spell another
     * address the same way.
     *
     * @return array<string, callable(string): string>
     */
    protected static function spellings(string $raw): array
    {
        $spellings = [$raw => fn (string $to): string => $to];
        $html = htmlspecialchars($raw, ENT_QUOTES | ENT_HTML5);

        if ($html !== $raw) {
            $spellings[$html] = fn (string $to): string => htmlspecialchars($to, ENT_QUOTES | ENT_HTML5);
        }

        if (str_contains($raw, '/')) {
            $spellings[str_replace('/', '\/', $raw)] = fn (string $to): string => str_replace('/', '\/', $to);
        }

        return $spellings;
    }

    protected static function pattern(string $raw, string $spelling): string
    {
        // A path or an address may stand between a srcset's separators too;
        // a bare word or a fragment only inside a quote or a bracket.
        $before = preg_match('~^(?:/|https?://|//)~i', $raw) === 1 ? '(?<=["\'(,\s]|^)' : '(?<=["\'(])';

        return '~'.$before.preg_quote($spelling, '~').'(?=["\')\s,]|$)~';
    }

    protected static function escapeReplacement(string $value): string
    {
        return str_replace(['\\', '$'], ['\\\\', '\$'], $value);
    }
}
