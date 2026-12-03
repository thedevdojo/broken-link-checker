<?php

namespace DevDojo\BrokenLinks;

use DevDojo\Plugin\Hooks;
use DevDojo\Plugin\PluginException;
use DevDojo\Plugin\Registrar;
use DevDojo\Plugin\Site;
use Illuminate\Http\Request;
use Throwable;

/**
 * The Broken Link Checker's server side:
 *
 *   GET  links           the list, or how far the queued check has got (`?fresh=1` checks again)
 *   POST links/fix       {id, to}: change a link where it is written
 *   POST links/redirect  {id, to}: forward a page that is gone
 *
 * The check runs on the queue (the `check` task) and is kept under the
 * fingerprint of the draft ({@see ScanState}): a GET that finds no list for
 * the site as it is now starts one, and Studio polls until it is there.
 */
class Plugin extends \DevDojo\Plugin\Plugin
{
    /** How much one check reads, unless DevDojo's config says otherwise. */
    public const LIMITS = [
        'max_pages' => 150,
        'max_external' => 200,
        'external_seconds' => 120,
        'external_concurrency' => 10,
        'max_results' => 300,
    ];

    public function register(Registrar $plugin): void
    {
        $scanner = fn () => new LinkScanner((array) $plugin->config('limits', []) + self::LIMITS);
        $state = fn (Site $site) => new ScanState($site->cache());

        $plugin->get('links', function (Site $site, Request $request) use ($scanner, $state) {
            self::refuseAppMode($site);

            $records = $state($site);
            $fingerprint = $scanner()->fingerprint($site);
            $finished = $request->boolean('fresh') ? null : $records->finished($fingerprint);

            if ($finished === null && $records->active() === null) {
                if ($token = $records->start($fingerprint)) {
                    $site->dispatch('check', ['token' => $token]);
                }

                // On a synchronous queue the check has run already.
                $finished = $records->finished($fingerprint);
            }

            if ($finished === null) {
                return ['scan' => $records->payload()];
            }

            $results = array_values($finished['results'] ?? []);

            return [
                'scan' => ['status' => ScanState::DONE, 'phase' => LinkScanner::PHASE_EXTERNAL, 'done' => 0, 'total' => 0, 'message' => null],
                'checked_at' => $finished['checked_at'] ?? null,
                'summary' => [
                    'pages' => (int) ($finished['pages'] ?? 0),
                    'broken' => count(array_filter($results, fn ($r) => $r['state'] === LinkScanner::BROKEN)),
                    'unverified' => count(array_filter($results, fn ($r) => $r['state'] === LinkScanner::UNVERIFIED)),
                    'truncated' => (bool) ($finished['truncated'] ?? false),
                    'skipped_external' => (int) ($finished['skipped_external'] ?? 0),
                ],
                'results' => $results,
            ];
        });

        $plugin->post('links/fix', function (Site $site, Request $request) use ($scanner, $state) {
            self::refuseAppMode($site);
            [$id, $to] = self::input($request);

            return ['fixed' => $id, 'files' => (new LinkFixer($scanner(), $state($site)))->fix($site, $id, $to)];
        });

        $plugin->post('links/redirect', function (Site $site, Request $request) use ($scanner, $state) {
            self::refuseAppMode($site);
            [$id, $to] = self::input($request);

            return ['fixed' => $id, 'redirect' => (new LinkFixer($scanner(), $state($site)))->redirect($site, $id, $to)];
        });

        // The check itself, away from the request that asked: every link to
        // another website is a request to a host DevDojo does not control.
        $plugin->task('check', function (Site $site, array $args) use ($scanner, $state) {
            $records = $state($site);
            $token = (string) ($args['token'] ?? '');

            if (! $records->claim($token)) {
                return;
            }

            try {
                // Stamped before the read: an edit that lands while the check
                // runs makes this list one for the site as it was.
                $fingerprint = $scanner()->fingerprint($site);
                $scan = $scanner()->scan($site, fn (string $phase, int $done, int $total) => $records->progress($token, $phase, $done, $total));
                $records->complete($token, $fingerprint, $scan);
            } catch (Throwable $e) {
                report($e);
                $records->fail($token);
            }
        });

        // A publish is a good moment to look again: the next time the
        // checker opens, the list is already there.
        $plugin->on(Hooks::PUBLISHED, function (Site $site) use ($scanner, $state) {
            $records = $state($site);

            if (! $site->isAppMode() && $records->active() === null && $token = $records->start($scanner()->fingerprint($site))) {
                $site->dispatch('check', ['token' => $token]);
            }
        });
    }

    /** @return array{0: string, 1: string} */
    protected static function input(Request $request): array
    {
        $id = $request->input('id');
        $to = $request->input('to');

        if (! is_string($id) || $id === '' || strlen($id) > 64) {
            throw PluginException::invalid('Name the link to fix.');
        }

        if (! is_string($to) || strlen($to) > 2000) {
            throw PluginException::invalid('Type where the link should go.');
        }

        return [$id, $to];
    }

    protected static function refuseAppMode(Site $site): void
    {
        if ($site->isAppMode()) {
            throw new PluginException('App Mode sites keep their pages in a Laravel workspace — they are edited in the builder, not through this API yet.', 'app-mode', 409);
        }
    }
}
