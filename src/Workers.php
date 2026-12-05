<?php

namespace BlackAirplane\SkyLockReporter;

/**
 * This app's long-running commands (queue workers, Horizon, Reverb, Octane
 * and the like), and whether any is still running the code from before the
 * last deploy. A worker loads the app once and keeps it: a deploy that
 * doesn't restart it leaves the old code at work, and a fix that's deployed
 * isn't running until it does.
 *
 * It looks only at processes that run in this app's own folder, or in an
 * earlier deploy of it. The kernel shows which folder a process runs in to
 * that process's own user only, so these are the app's own. Of each one's
 * command line it looks for `artisan` and the word after it, and only when
 * that word is on the list below does anything leave the server: the word,
 * how many, when the oldest started and how many are from before the
 * deploy. Never an argument, a queue's name or a path.
 *
 * Which deploy a worker belongs to:
 * - where every deploy gets a folder of its own (releases/…, with a
 *   `current` link a deploy moves), the folder it runs in says;
 * - where a deploy changes the one folder in place, whether it started
 *   before the checkout last moved does.
 */
final class Workers
{
    /** The only commands looked for: the word after `artisan`. */
    private const KINDS = [
        'queue:work', 'queue:listen', 'horizon', 'reverb:start', 'octane:start',
        'pulse:check', 'pulse:work', 'schedule:work', 'nightwatch:agent', 'inertia:start-ssr',
    ];

    /** A worker's command line is a few hundred bytes. */
    private const COMMAND_BYTES = 8192;

    private const STAT_BYTES = 4096;

    /** Tests say where the app is; otherwise it's where Laravel says. */
    public static ?string $app = null;

    /**
     * When the deploy that's live went live, as far as the server shows,
     * and each kind of worker running for this app. Null when the kernel's
     * files can't be read.
     *
     * `stale` is how many of a kind are from before that deploy, or null
     * when nothing on the server says when it was.
     *
     * @return array{deployedAt: string|null, running: list<array{kind: string, count: int, stale: int|null, oldestStartedAt: string}>}|null
     */
    public static function running(): ?array
    {
        $booted = Processes::bootedAt();
        $processes = ServerFiles::matching('/proc/[0-9]*');
        $app = realpath(self::$app ?? base_path());
        if ($booted === null || $processes === null || $app === false) {
            return null;
        }

        // Each deploy in a folder of its own, beside a link to the live one.
        $site = basename(dirname($app)) === 'releases' ? dirname($app, 2) : null;
        $releases = $site !== null && ServerFiles::linkTarget($site.'/current') !== null ? dirname($app) : null;
        $deployed = $releases !== null ? ServerFiles::linkChangedAt($site.'/current') : ServerFiles::changedAtPath($app.'/.git/logs/HEAD');

        /** @var array<string, array{count: int, stale: int|null, oldest: int}> $kinds */
        $kinds = [];
        foreach ($processes as $process) {
            $in = ServerFiles::linkTarget($process.'/cwd');
            if ($in === null) {
                continue;
            }
            // The kernel says so when the folder is gone: an old deploy that was cleared away with a worker still in it.
            $in = (string) preg_replace('/ \(deleted\)$/', '', $in);
            $live = $in === $app || str_starts_with($in, $app.'/');
            $earlier = ! $live && $releases !== null && str_starts_with($in, $releases.'/');
            if (! $live && ! $earlier) {
                continue;
            }

            $kind = self::kind((string) ServerFiles::readPath($process.'/cmdline', self::COMMAND_BYTES));
            $started = Processes::startedAt((string) ServerFiles::readPath($process.'/stat', self::STAT_BYTES), $booted);
            if ($kind === null || $started === null) {
                continue;
            }

            $stale = match (true) {
                $earlier => true,
                $releases !== null => false,
                default => $deployed === null ? null : $started < $deployed,
            };
            $kinds[$kind] ??= ['count' => 0, 'stale' => 0, 'oldest' => $started];
            $kinds[$kind]['count']++;
            $kinds[$kind]['stale'] = $stale === null || $kinds[$kind]['stale'] === null ? null : $kinds[$kind]['stale'] + (int) $stale;
            $kinds[$kind]['oldest'] = min($kinds[$kind]['oldest'], $started);
        }

        $running = [];
        foreach (self::KINDS as $kind) {
            if (isset($kinds[$kind])) {
                $running[] = ['kind' => $kind, 'count' => $kinds[$kind]['count'], 'stale' => $kinds[$kind]['stale'], 'oldestStartedAt' => gmdate('Y-m-d\TH:i:s\Z', $kinds[$kind]['oldest'])];
            }
        }

        return ['deployedAt' => $deployed === null ? null : gmdate('Y-m-d\TH:i:s\Z', $deployed), 'running' => $running];
    }

    /**
     * The word after `artisan` in a command line, when it's on the list.
     * The kernel keeps the words apart with a zero byte.
     */
    private static function kind(string $command): ?string
    {
        $words = explode("\0", $command);
        foreach ($words as $i => $word) {
            if (basename($word) === 'artisan') {
                return in_array($words[$i + 1] ?? '', self::KINDS, true) ? $words[$i + 1] : null;
            }
        }

        return null;
    }
}
