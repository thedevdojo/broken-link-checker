<?php

namespace DevDojo\BrokenLinks;

use DevDojo\Plugin\PluginException;
use DevDojo\Plugin\Site;

/**
 * Puts right one link from the list a person is looking at, with no AI turn:
 *
 *  - `fix` changes the link where it is written, in every source file the
 *    check found spelling it, so every page that carried it changes. Each
 *    write keeps an undo point, and runs under the same guard as every other
 *    edit: never while the Assistant is mid-turn, all or nothing, and
 *    refused if the site would no longer compile.
 *  - `redirect` forwards a page that is gone to one that is there, through
 *    the site's redirects, under the same rules and limit as Settings.
 *
 * Either way the result leaves the kept list, which then stands for the site
 * as it is after the change, so the rest of the list stays usable at once.
 */
final class LinkFixer
{
    public function __construct(protected LinkScanner $scanner, protected ScanState $state) {}

    /**
     * @return list<string> the files that changed
     *
     * @throws PluginException
     */
    public function fix(Site $site, string $id, string $to): array
    {
        $result = $this->listed($id);
        $to = self::destination($to);
        $sources = array_values(array_filter((array) ($result['sources'] ?? []), 'is_string'));
        $raws = array_values(array_filter((array) ($result['raws'] ?? []), 'is_string'));

        if ($sources === [] || $raws === []) {
            throw PluginException::invalid('This link is not written in a file of the site (a section or setting works it out). Ask the agent to change it.');
        }

        if (in_array($to, $raws, true)) {
            throw PluginException::invalid('That is where the link points already.');
        }

        $changed = $site->edit(function () use ($site, $sources, $raws, $to) {
            $changed = [];

            foreach ($sources as $path) {
                if (! $this->scanner->isSource($path) || ! $site->exists($path)) {
                    continue;
                }

                $rewritten = SourceLinks::rewrite((string) $site->read($path), $raws, $to);

                if ($rewritten['count'] > 0 && $site->write($path, $rewritten['contents'])) {
                    $changed[] = $path;
                }
            }

            return $changed;
        }, lint: true);

        if ($changed === []) {
            $this->state->remove($id);

            throw PluginException::invalid('That link has changed since the check. Check again to see where it stands.');
        }

        $this->state->remove($id, $this->scanner->fingerprint($site));

        return $changed;
    }

    /**
     * @return array{from: string, to: string}
     *
     * @throws PluginException
     */
    public function redirect(Site $site, string $id, string $to): array
    {
        $result = $this->listed($id);

        if (($result['redirectable'] ?? false) !== true || ! is_string($result['target'] ?? null)) {
            throw PluginException::invalid('Only a link to a page of this site that is not there can be redirected.');
        }

        $from = '/'.trim(trim($result['target']), '/');
        $rows = array_values(array_filter($site->redirects(), fn (array $row) => $row['from'] !== $from));
        $rows[] = ['from' => $from, 'to' => trim($to)];

        // The same rules, limit and refusals as Settings › Redirects.
        $saved = $site->saveRedirects($rows);
        $row = collect($saved)->firstWhere('from', $from);

        $this->state->remove($id, $this->scanner->fingerprint($site));

        return ['from' => $from, 'to' => (string) ($row['to'] ?? $to)];
    }

    /** @return array<string, mixed> */
    protected function listed(string $id): array
    {
        return $this->state->listed($id)
            ?? throw PluginException::notFound('That link is not on the list any more. Check again to see where it stands.');
    }

    /**
     * A new address as it may be written into a page: a path, a `#section`,
     * or a web, email or phone link, with nothing that could break out of the
     * attribute it is written in.
     *
     * @throws PluginException
     */
    public static function destination(string $to): string
    {
        $to = trim($to);

        if ($to === '') {
            throw PluginException::invalid('Type where the link should go.');
        }

        if (strlen($to) > 2000 || preg_match('/[\s"\'<>`\\\\{}]/', $to)) {
            throw PluginException::invalid('A link is one address, with no spaces, quotes or brackets in it.');
        }

        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $to, $scheme) && ! in_array(strtolower($scheme[1]), ['http', 'https', 'mailto', 'tel'], true)) {
            throw PluginException::invalid('A link starts with /, #, https://, mailto: or tel:.');
        }

        return $to;
    }
}
