<?php

namespace DevDojo\BrokenLinks;

use Closure;
use DevDojo\Plugin\Net;
use DevDojo\Plugin\Site;

/**
 * Every link on a site's draft that leads nowhere, read off the compiled
 * pages: what a visitor would be served, not what a file says.
 *
 * Four kinds of link, answered four ways. A link to a page of the site is
 * answered by the site itself (its pages, its `public/` files, its
 * redirects: an old address that forwards is not broken), and a link the
 * page list does not know is put to the engine before it is called broken.
 * A file the page loads (a picture, a script, a stylesheet, a download) the
 * same way, and a Media Library address by whether its file still exists. A
 * `#fragment` is looked up among the target page's ids. A link to another
 * website is asked over HTTP ({@see Net::probe()}), and one that could
 * not be settled is reported apart from one its host says is gone.
 *
 * One result per target, however many pages carry it: a dead link in the
 * header is one problem on twelve pages, not twelve problems. Each result
 * names the source files that spell the link ({@see SourceLinks}), so it can
 * be changed where it is written, and, where the site has something close,
 * the address it most likely meant.
 */
final class LinkScanner
{
    public const KIND_PAGE = 'page';

    public const KIND_FILE = 'file';

    public const KIND_ANCHOR = 'anchor';

    public const KIND_EXTERNAL = 'external';

    public const BROKEN = 'broken';

    public const UNVERIFIED = 'unverified';

    public const PHASE_PAGES = 'pages';

    public const PHASE_EXTERNAL = 'external';

    /** Bump when the reading of a link changes, so no kept list outlives it. */
    protected const CACHE_VERSION = 'v1';

    /** Schemes that are not web addresses at all. */
    protected const SKIPPED_SCHEMES = ['mailto', 'tel', 'sms', 'javascript', 'data', 'blob', 'ftp', 'geo', 'whatsapp', 'skype', 'facetime', 'callto', 'about'];

    /** Text files a link can be written in. Scripts and stylesheets are left alone. */
    protected const SOURCE_EXTENSIONS = ['php', 'html', 'htm', 'json', 'yml', 'yaml', 'md', 'txt', 'xml'];

    /** How many addresses the page list does not know are put to the engine before the rest are trusted to the list. */
    protected const ENGINE_CONFIRMS = 40;

    /** @param  array<string, int>  $limits  the plugin's `limits` config (see Plugin::LIMITS) */
    public function __construct(protected array $limits = []) {}

    protected function limit(string $key, int $default): int
    {
        return (int) ($this->limits[$key] ?? $default);
    }

    /**
     * What the answer depends on, in one string: the draft's revision, the
     * site's redirects and the addresses it answers at. A list kept under
     * this fingerprint is the list for the site as it is now.
     */
    public function fingerprint(Site $site): string
    {
        return hash('sha256', json_encode([
            self::CACHE_VERSION,
            $site->id(),
            $site->revision(),
            $site->redirects(),
            $site->hosts(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  (Closure(string, int, int): void)|null  $progress  called with (phase, done, total) as the check goes
     * @return array{results: list<array<string, mixed>>, pages: int, truncated: bool, skipped_external: int}
     */
    public function scan(Site $site, ?Closure $progress = null): array
    {
        // Every address the site's pages answer, and the documents to read:
        // each static page, and each entry of a dynamic page's collection.
        $routes = [];
        $documents = [];

        foreach ($site->routes() as $route) {
            $routes[$route['url']] = true;
            $documents[] = $route['dynamic'] ? ['route' => $route['url'], 'url' => $route['url']] : ['route' => $route['url'], 'path' => $route['path']];
        }

        $limit = max(1, $this->limit('max_pages', 150));
        $truncated = count($documents) > $limit;
        $documents = array_slice($documents, 0, $limit);
        $files = $this->publicFiles($site);
        $ownHosts = $site->hosts();
        $anchors = [];
        $groups = [];
        $total = count($documents);

        $progress?->__invoke(self::PHASE_PAGES, 0, $total);

        foreach ($documents as $read => $document) {
            $html = isset($document['path']) ? $site->renderPage($document['path']) : $site->render($document['url']);

            if ($html !== null) {
                $page = PageReferences::read($html);
                $anchors[$document['route']] = $page['anchors'];

                foreach ($page['references'] as $reference) {
                    $target = $this->classify($site, $reference['raw'], $reference['kind'], $document['route'], $ownHosts);

                    if ($target === null) {
                        continue;
                    }

                    $key = $target['kind'].'|'.$target['target'].'|'.($target['fragment'] ?? '');
                    $groups[$key] ??= $target + ['raws' => [], 'text' => $reference['text'], 'pages' => []];
                    $groups[$key]['raws'][$reference['raw']] = true;
                    $groups[$key]['pages'][$document['route']] = true;
                }
            }

            $progress?->__invoke(self::PHASE_PAGES, $read + 1, $total);
        }

        $results = [];
        $external = [];
        $confirms = self::ENGINE_CONFIRMS;

        foreach ($groups as $key => $group) {
            if ($group['kind'] === self::KIND_EXTERNAL) {
                $external[$key] = $group;

                continue;
            }

            $reason = $this->internalVerdict($site, $group, $routes, $files, $anchors, $confirms);

            if ($reason !== null) {
                $results[] = $this->result($group, self::BROKEN, $reason, null, $this->suggestion($group, $routes, $files, $anchors));
            }
        }

        $skipped = 0;

        if ($external !== []) {
            [$externalResults, $skipped] = $this->externalResults($site, $external, $progress);
            $results = [...$results, ...$externalResults];
        }

        usort($results, fn (array $a, array $b) => [$a['state'] === self::BROKEN ? 0 : 1, $this->kindOrder($a['kind']), $a['target']]
            <=> [$b['state'] === self::BROKEN ? 0 : 1, $this->kindOrder($b['kind']), $b['target']]);

        $results = array_slice($results, 0, max(1, $this->limit('max_results', 300)));

        return [
            'results' => $this->withSources($site, $results),
            'pages' => $total,
            'truncated' => $truncated,
            'skipped_external' => $skipped,
        ];
    }

    /**
     * Where a reference points, in the check's terms, or null for one that
     * is not a link to check at all (an email address, a phone number, a
     * data URI, an empty fragment, another site on this platform).
     *
     * @param  list<string>  $ownHosts
     * @return array{kind: string, target: string, fragment: string|null, media?: string}|null
     */
    protected function classify(Site $site, string $raw, string $kind, string $route, array $ownHosts): ?array
    {
        $raw = trim($raw);

        if ($raw === '' || str_contains($raw, '{{') || str_contains($raw, '{!!')) {
            return null;
        }

        if (str_starts_with($raw, '#')) {
            $fragment = $this->fragment(substr($raw, 1));

            return $fragment === null ? null : ['kind' => self::KIND_ANCHOR, 'target' => $route, 'fragment' => $fragment];
        }

        if (str_starts_with($raw, '//')) {
            $raw = 'https:'.$raw;
        }

        $scheme = preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $raw, $match) === 1 ? strtolower($match[1]) : null;

        if ($scheme !== null && ! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if ($scheme !== null) {
            $parts = parse_url($raw);

            if (! is_array($parts) || ! is_string($parts['host'] ?? null)) {
                return null;
            }

            $host = (string) preg_replace('/^www\\./', '', strtolower(trim($parts['host'], '.')));
            $path = (string) ($parts['path'] ?? '/');

            if ($media = $site->mediaKey($raw)) {
                return ['kind' => self::KIND_FILE, 'target' => $raw, 'fragment' => null, 'media' => $media];
            }

            if (! in_array($host, $ownHosts, true)) {
                // Another address on this platform (another site's address,
                // the platform itself) is not this check's to judge.
                if ($site->isPlatformHost($host)) {
                    return null;
                }

                return ['kind' => self::KIND_EXTERNAL, 'target' => (string) preg_replace('/#.*$/', '', $raw), 'fragment' => null];
            }

            $fragment = isset($parts['fragment']) ? $this->fragment($parts['fragment']) : null;
        } else {
            $fragment = null;
            $hash = strpos($raw, '#');

            if ($hash !== false) {
                $fragment = $this->fragment(substr($raw, $hash + 1));
                $raw = substr($raw, 0, $hash);
            }

            $query = strpos($raw, '?');
            $path = $query === false ? $raw : substr($raw, 0, $query);
            $path = $path === '' ? $route : $this->resolve($path, $route);

            if ($media = $site->mediaKey($path)) {
                return ['kind' => self::KIND_FILE, 'target' => $path, 'fragment' => null, 'media' => $media];
            }
        }

        $path = $this->normalizePath(rawurldecode($path));

        if ($kind === 'file' || $this->looksLikeFile($path)) {
            return ['kind' => self::KIND_FILE, 'target' => $path, 'fragment' => null];
        }

        return $fragment === null
            ? ['kind' => self::KIND_PAGE, 'target' => $path, 'fragment' => null]
            : ['kind' => self::KIND_ANCHOR, 'target' => $path, 'fragment' => $fragment];
    }

    /** A fragment worth looking up, or null for `#`, `#top` and a script's `#!`-style one. */
    protected function fragment(string $raw): ?string
    {
        $fragment = rawurldecode($raw);

        if ($fragment === '' || strtolower($fragment) === 'top' || str_starts_with($fragment, '!') || str_contains($fragment, '/') || str_contains($fragment, '=')) {
            return null;
        }

        return $fragment;
    }

    /**
     * Why an internal reference is broken, or null when the site answers it.
     *
     * @param  array<string, mixed>  $group
     * @param  array<string, true>  $routes
     * @param  array<string, true>  $files
     * @param  array<string, array<string, true>>  $anchors  route => ids
     */
    protected function internalVerdict(Site $site, array $group, array $routes, array $files, array $anchors, int &$confirms): ?string
    {
        if (isset($group['media'])) {
            return $site->mediaExists($group['media'])
                ? null
                : 'That file is no longer in the Media Library.';
        }

        $path = $group['target'];
        $exists = isset($routes[$path])
            || isset($files[$path])
            || in_array($path, $site->generatedFiles(), true)
            || $site->redirectFor($path) !== null
            || ($group['kind'] !== self::KIND_FILE && $this->engineAnswers($site, $path, $confirms));

        if ($group['kind'] === self::KIND_FILE) {
            return $exists ? null : 'There is no file at '.$path.' on this site.';
        }

        if (! $exists) {
            return 'There is no page at '.$path.' on this site.';
        }

        if ($group['kind'] === self::KIND_PAGE) {
            return null;
        }

        // An anchor: the page is there, so is the section it names?
        if (! isset($anchors[$path])) {
            // Answered by a file or a redirect, or not read: nothing to look the id up in.
            return null;
        }

        $fragment = (string) $group['fragment'];

        if (isset($anchors[$path][$fragment])) {
            return null;
        }

        $where = count($group['pages']) === 1 && isset($group['pages'][$path]) ? 'This page' : 'The page '.$path;

        return $where.' has no section with the id “'.$fragment.'”.';
    }

    /**
     * Whether the engine serves an address the page list does not name (a
     * page it routes some other way). Asked a bounded number of times: past
     * that, the list is trusted.
     */
    protected function engineAnswers(Site $site, string $path, int &$confirms): bool
    {
        if ($confirms <= 0) {
            return false;
        }

        $confirms--;

        // A page that routes there and fails to compile is a broken page, not a broken link.
        return $site->routesTo($path);
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @param  (Closure(string, int, int): void)|null  $progress
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    protected function externalResults(Site $site, array $groups, ?Closure $progress): array
    {
        $limit = max(0, $this->limit('max_external', 200));
        $concurrency = max(1, $this->limit('external_concurrency', 10));
        $seconds = max(5, $this->limit('external_seconds', 120));

        ksort($groups);

        $checked = array_slice($groups, 0, $limit, true);
        $skipped = count($groups) - count($checked);
        $urls = array_values(array_unique(array_map(fn (array $group) => $group['target'], $checked)));
        $total = count($urls);

        $progress?->__invoke(self::PHASE_EXTERNAL, 0, $total);

        $verdicts = $site->net()->probe(
            $urls,
            $seconds,
            $concurrency,
            $progress ? fn (int $done) => $progress(self::PHASE_EXTERNAL, $done, $total) : null,
        );

        $results = [];

        foreach ($checked as $group) {
            $verdict = $verdicts[$group['target']] ?? null;

            if ($verdict === null || $verdict['state'] === Net::OK) {
                continue;
            }

            $results[] = $this->result(
                $group,
                $verdict['state'] === Net::BROKEN ? self::BROKEN : self::UNVERIFIED,
                $verdict['reason'],
                $verdict['status'],
                null,
            );
        }

        return [$results, $skipped];
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    protected function result(array $group, string $state, string $reason, ?int $status, ?string $suggestion): array
    {
        $raws = array_map('strval', array_keys($group['raws']));
        $pages = array_map('strval', array_keys($group['pages']));
        usort($pages, fn (string $a, string $b) => [$a !== '/', $a] <=> [$b !== '/', $b]);
        $target = $group['kind'] === self::KIND_ANCHOR ? $group['target'].'#'.$group['fragment'] : $group['target'];

        return [
            'id' => substr(hash('sha256', $group['kind'].'|'.$target), 0, 16),
            'kind' => $group['kind'],
            'state' => $state,
            'target' => $target,
            'raw' => $raws[0] ?? '',
            'raws' => $raws,
            'text' => $group['text'],
            'pages' => $pages,
            'reason' => $reason,
            'status' => $status,
            'sources' => [],
            'redirectable' => $group['kind'] === self::KIND_PAGE && $state === self::BROKEN && $group['target'] !== '/',
            'suggestion' => $suggestion,
        ];
    }

    /**
     * What a broken internal link most likely meant, when the site has
     * something close: a page whose address is a typo away or ends the same,
     * a section whose id nearly matches, a file of the same name elsewhere.
     *
     * @param  array<string, mixed>  $group
     * @param  array<string, true>  $routes
     * @param  array<string, true>  $files
     * @param  array<string, array<string, true>>  $anchors
     */
    protected function suggestion(array $group, array $routes, array $files, array $anchors): ?string
    {
        if (isset($group['media'])) {
            return null;
        }

        $target = (string) $group['target'];

        if ($group['kind'] === self::KIND_ANCHOR) {
            $fragment = (string) $group['fragment'];

            if (isset($anchors[$target])) {
                $id = $this->closest($fragment, array_map('strval', array_keys($anchors[$target])));
                // Written as the page wrote it: `#pricing` stays on the page, `/about#team` keeps its path.
                $local = array_filter(array_keys($group['raws']), fn ($raw) => str_starts_with((string) $raw, '#')) !== [];

                return $id === null ? null : ($local ? '' : $target).'#'.$id;
            }

            $page = $this->closest($target, array_keys($routes), true);

            return $page === null ? null : $page.'#'.$fragment;
        }

        $candidates = $group['kind'] === self::KIND_FILE ? array_keys($files) : array_values(array_filter(array_keys($routes), fn ($route) => $route !== '/404'));

        return $this->closest($target, array_map('strval', $candidates), true);
    }

    /**
     * The candidate nearest `$value`: a few letters off, or (for a path)
     * the only one whose last part is the same.
     *
     * @param  list<string>  $candidates
     */
    protected function closest(string $value, array $candidates, bool $path = false): ?string
    {
        $value = strtolower($value);
        $best = null;
        $distance = PHP_INT_MAX;

        foreach ($candidates as $candidate) {
            $candidateLower = strtolower($candidate);

            if ($candidateLower === $value) {
                continue;
            }

            $d = levenshtein($value, $candidateLower);

            if ($d < $distance) {
                [$best, $distance] = [$candidate, $d];
            }
        }

        if ($best !== null && $distance <= max(2, intdiv(strlen($value), 4))) {
            return $best;
        }

        if ($path) {
            $tail = strtolower(basename($value));
            $same = array_values(array_filter($candidates, fn ($candidate) => $tail !== '' && strtolower(basename($candidate)) === $tail));

            if (count($same) === 1) {
                return $same[0];
            }
        }

        return null;
    }

    /**
     * Each result with the source files that spell its link, so it can be
     * changed where it is written.
     *
     * @param  list<array<string, mixed>>  $results
     * @return list<array<string, mixed>>
     */
    protected function withSources(Site $site, array $results): array
    {
        if ($results === []) {
            return [];
        }

        foreach ($site->files() as $path) {
            if (! $this->isSource($path)) {
                continue;
            }

            $contents = (string) $site->read($path);

            foreach ($results as $index => $result) {
                foreach ($result['raws'] as $raw) {
                    if (SourceLinks::contains($contents, $raw)) {
                        $results[$index]['sources'][] = $path;

                        break;
                    }
                }
            }
        }

        foreach ($results as $index => $result) {
            sort($results[$index]['sources']);
        }

        return $results;
    }

    /** Whether a link can be written in this file: a text file of the site's own, never a hidden one. */
    public function isSource(string $path): bool
    {
        if (str_starts_with($path, '.') || Site::isBinary($path)) {
            return false;
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::SOURCE_EXTENSIONS, true);
    }

    /**
     * Every address a file in `public/` answers: `public/js/main.js` at
     * `/js/main.js`, and a folder's `index.html` at the folder.
     *
     * @return array<string, true>
     */
    protected function publicFiles(Site $site): array
    {
        $files = [];

        foreach ($site->files('public/') as $path) {
            $served = '/'.substr($path, strlen('public/'));
            $files[$served] = true;

            if (str_ends_with($served, '/index.html')) {
                $files[$this->normalizePath(substr($served, 0, -strlen('index.html')))] = true;
            }
        }

        return $files;
    }

    /** A relative address resolved against the page it is on, as a browser would. */
    protected function resolve(string $relative, string $route): string
    {
        if (str_starts_with($relative, '/')) {
            return $relative;
        }

        // A page's address is a folder to a browser only with a trailing
        // slash, which these never have: `team` on /about is /team.
        $directory = $route === '/' ? '/' : rtrim(dirname($route), '/').'/';
        $segments = [];

        foreach (explode('/', ltrim($directory.$relative, '/')) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }

    /** Leading slash on, trailing slash off (except the home page). */
    protected function normalizePath(string $path): string
    {
        return '/'.trim($path, '/');
    }

    /** A path whose last part has an extension other than a page's is a file. */
    protected function looksLikeFile(string $path): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $extension !== '' && ! in_array($extension, ['html', 'htm', 'php'], true);
    }

    protected function kindOrder(string $kind): int
    {
        return match ($kind) {
            self::KIND_PAGE => 0,
            self::KIND_FILE => 1,
            self::KIND_ANCHOR => 2,
            default => 3,
        };
    }
}
