<?php

namespace DevDojo\BrokenLinks;

use DevDojo\Plugin\PluginCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * A site's latest link check, kept in the cache: the list a client shows
 * and, while the queued check is still reading, how far it has got.
 *
 * One record per site, stamped with the fingerprint of the draft it
 * describes ({@see LinkScanner::fingerprint()}), so a request that finds a
 * record for the site as it is now is answered without reading anything. The
 * token names the queued job a record belongs to, so a job that turns up
 * late finds it is not its turn.
 */
final class ScanState
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const FAILURE = 'The links could not be checked. Try again in a moment.';

    /** How long a finished list is kept. */
    protected const TTL_MINUTES = 120;

    /**
     * Past this without a word, a queued or running record is a job that
     * died without saying so. The job reports after every page and every
     * batch of outside links, and none takes as long as this.
     */
    protected const STALE_MINUTES = 5;

    /** The plugin's cache for one site: the record lives there. */
    public function __construct(protected PluginCache $cache) {}

    /**
     * Claim the site for a new check, or refuse because one is already
     * reading.
     *
     * @return string|null the token the job carries
     */
    public function start(string $fingerprint): ?string
    {
        $claim = $this->cache->lock('claim', 10);

        if (! $claim->get()) {
            return null;
        }

        try {
            if ($this->active() !== null) {
                return null;
            }

            $token = Str::random(32);

            $this->put([
                'status' => self::QUEUED,
                'token' => $token,
                'fingerprint' => $fingerprint,
                'phase' => LinkScanner::PHASE_PAGES,
                'done' => 0,
                'total' => 0,
                'results' => [],
                'pages' => 0,
                'truncated' => false,
                'skipped_external' => 0,
                'message' => null,
            ]);

            return $token;
        } finally {
            $claim->release();
        }
    }

    /** The job takes its record from queued to running, or learns it is not its turn. */
    public function claim(string $token): bool
    {
        $state = $this->get();

        if ($state === null || ($state['token'] ?? null) !== $token || ($state['status'] ?? null) !== self::QUEUED || ! $this->fresh($state)) {
            return false;
        }

        $this->put(['status' => self::RUNNING] + $state);

        return true;
    }

    public function progress(string $token, string $phase, int $done, int $total): void
    {
        $state = $this->get();

        if ($state === null || ($state['token'] ?? null) !== $token || ($state['status'] ?? null) !== self::RUNNING) {
            return;
        }

        $this->put(['phase' => $phase, 'done' => $done, 'total' => max($total, $done)] + $state);
    }

    /** @param  array{results: list<array<string, mixed>>, pages: int, truncated: bool, skipped_external: int}  $scan */
    public function complete(string $token, string $fingerprint, array $scan): void
    {
        $state = $this->get();

        // A job whose record was replaced by a newer check has nothing to say.
        if ($state === null || ($state['token'] ?? null) !== $token) {
            return;
        }

        $this->put([
            'status' => self::DONE,
            'token' => $token,
            'fingerprint' => $fingerprint,
            'phase' => LinkScanner::PHASE_EXTERNAL,
            'done' => 0,
            'total' => 0,
            'results' => $scan['results'],
            'pages' => $scan['pages'],
            'truncated' => $scan['truncated'],
            'skipped_external' => $scan['skipped_external'],
            'checked_at' => now()->toIso8601String(),
            'message' => null,
        ]);
    }

    public function fail(string $token, string $message = self::FAILURE): void
    {
        $state = $this->get();

        if ($state === null || ($state['token'] ?? null) !== $token || ($state['status'] ?? null) === self::DONE) {
            return;
        }

        $this->put(['status' => self::FAILED, 'results' => [], 'message' => $message] + $state);
    }

    /** @return array<string, mixed>|null the record while a check is still reading */
    public function active(): ?array
    {
        $state = $this->get();

        return $state !== null && in_array($state['status'] ?? null, [self::QUEUED, self::RUNNING], true) && $this->fresh($state) ? $state : null;
    }

    /** @return array<string, mixed>|null the finished record, for the site as `$fingerprint` describes it or (null) as it was */
    public function finished(?string $fingerprint = null): ?array
    {
        $state = $this->get();

        if ($state === null || ($state['status'] ?? null) !== self::DONE) {
            return null;
        }

        return $fingerprint === null || ($state['fingerprint'] ?? null) === $fingerprint ? $state : null;
    }

    /**
     * One result of the finished list a client is showing, by its id. A fix
     * works from the list the person saw, never from the request's own idea
     * of where a link is written.
     *
     * @return array<string, mixed>|null
     */
    public function listed(string $id): ?array
    {
        foreach ($this->finished()['results'] ?? [] as $result) {
            if (is_array($result) && ($result['id'] ?? null) === $id) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Drop one result from the finished list (it was fixed or redirected),
     * and say the list now stands for the site as it is after that change,
     * so the rest of it stays usable without checking every link again.
     */
    public function remove(string $id, ?string $fingerprint = null): void
    {
        $state = $this->finished();

        if ($state === null) {
            return;
        }

        $results = array_values(array_filter($state['results'] ?? [], fn ($result) => is_array($result) && ($result['id'] ?? null) !== $id));

        $this->put(['results' => $results, 'fingerprint' => $fingerprint ?? $state['fingerprint']] + $state);
    }

    /**
     * What a client reads about the check itself, with one that died
     * silently reported as the failure it is.
     *
     * @return array{status: string, phase: string, done: int, total: int, message: string|null}
     */
    public function payload(): array
    {
        $state = $this->get();

        if ($state === null) {
            return ['status' => self::FAILED, 'phase' => LinkScanner::PHASE_PAGES, 'done' => 0, 'total' => 0, 'message' => self::FAILURE];
        }

        $status = (string) ($state['status'] ?? self::FAILED);
        $message = is_string($state['message'] ?? null) ? $state['message'] : null;

        if (in_array($status, [self::QUEUED, self::RUNNING], true) && ! $this->fresh($state)) {
            [$status, $message] = [self::FAILED, 'The check stopped before it finished. Try again.'];
        }

        return [
            'status' => $status,
            'phase' => (string) ($state['phase'] ?? LinkScanner::PHASE_PAGES),
            'done' => (int) ($state['done'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
            'message' => $message,
        ];
    }

    /** @return array<string, mixed>|null */
    public function get(): ?array
    {
        $state = $this->cache->get('state');

        return is_array($state) ? $state : null;
    }

    /** @param  array<string, mixed>  $state */
    protected function fresh(array $state): bool
    {
        try {
            return is_string($state['updated_at'] ?? null) && Carbon::parse($state['updated_at'])->greaterThan(now()->subMinutes(self::STALE_MINUTES));
        } catch (Throwable) {
            return false;
        }
    }

    /** @param  array<string, mixed>  $state */
    protected function put(array $state): void
    {
        $this->cache->put('state', ['updated_at' => now()->toIso8601String()] + $state, self::TTL_MINUTES * 60);
    }
}
