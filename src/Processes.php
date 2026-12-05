<?php

namespace BlackAirplane\SkyLockReporter;

/**
 * Which of a fixed list of server programs are running, since when, and
 * when each one's program on disk was last replaced. An upgrade replaces
 * the program, and what's running stays the old one until it's restarted:
 * the two times together show a fix that's installed and not yet at work.
 *
 * "Since when" is two times, the earliest and the latest the process can
 * have started running the program it runs now. They're the same whenever
 * the reporter can tell exactly, which is nearly always. PHP-FPM and sshd
 * load their program again on a reload without becoming a new process, and
 * a PHP-FPM that keeps no process id file leaves nothing behind that says
 * when: only that it was before its oldest worker started.
 *
 * Read from what the kernel says about each process (/proc/<id>/stat, which
 * any user can read) and from file times. It never reads a process's
 * command line or environment, and only names from the list below leave
 * the server, with a version number for the two that run several side by
 * side (PHP-FPM 8.4, PostgreSQL 17).
 */
final class Processes
{
    /**
     * The only programs looked for, by the name each runs under: where its
     * package puts the program, and where it writes its process id when it
     * starts. `%s` is which of several it is.
     */
    private const PROGRAMS = [
        'nginx' => ['program' => '/usr/sbin/nginx', 'ids' => ['/run/nginx.pid']],
        'php-fpm' => ['program' => '/usr/sbin/php-fpm%s', 'ids' => ['/run/php/php*-fpm.pid']],
        'mysqld' => ['program' => '/usr/sbin/mysqld', 'ids' => ['/run/mysqld/*.pid']],
        'mariadbd' => ['program' => '/usr/sbin/mariadbd', 'ids' => ['/run/mysqld/*.pid', '/run/mariadb/*.pid']],
        'postgres' => ['program' => '/usr/lib/postgresql/%s/bin/postgres', 'ids' => ['/run/postgresql/*.pid']],
        'redis-server' => ['program' => '/usr/bin/redis-server', 'ids' => ['/run/redis/*.pid']],
        'valkey-server' => ['program' => '/usr/bin/valkey-server', 'ids' => ['/run/valkey/*.pid']],
        'memcached' => ['program' => '/usr/bin/memcached', 'ids' => ['/run/memcached/*.pid']],
        'sshd' => ['program' => '/usr/sbin/sshd', 'ids' => ['/run/sshd.pid']],
    ];

    /** The programs that load their program again on a reload, in the same process. */
    private const RELOAD_IN_PLACE = ['php-fpm', 'sshd'];

    /** What the kernel says about one process is a line of a few hundred bytes. */
    private const STAT_BYTES = 4096;

    /** /proc/stat lists every interrupt before it says when the server booted. */
    private const BOOT_BYTES = 1024 * 1024;

    /** The kernel counts a process's start in hundredths of a second since boot, on every Linux a server runs. */
    private const TICKS_A_SECOND = 100;

    /** A process inside a container on this server is the container's, not the server's. */
    private const CONTAINED = '/docker|kubepods|containerd|libpod|lxc/';

    /**
     * The main process of each program on the list that's running, in the
     * list's order. Null when it can't tell: other users' processes are
     * hidden from this one, or the kernel's files can't be read.
     *
     * `startedAt` and `startedAtLatest` are the earliest and the latest it
     * can have started running the program it runs now. The latest is null
     * when there's no saying.
     *
     * @return list<array{name: string, variant: string|null, startedAt: string, startedAtLatest: string|null, programChangedAt: string|null}>|null
     */
    public static function running(): ?array
    {
        $booted = self::bootedAt();
        $files = ServerFiles::matching('/proc/[0-9]*/stat');
        // The first process is root's: when it can't be seen, neither can nginx or the database.
        if ($booted === null || $files === null || ServerFiles::read('/proc/1/stat', self::STAT_BYTES) === null) {
            return null;
        }

        $processes = [];
        foreach ($files as $file) {
            $process = self::process((string) ServerFiles::readPath($file, self::STAT_BYTES));
            if ($process !== null) {
                $processes[$process['id']] = $process;
            }
        }

        $running = [];
        foreach ($processes as $id => $process) {
            $program = self::program($process['name']);
            $parent = $processes[$process['parent']] ?? null;
            // Workers run under the same name as the process that started them: the main one is the one whose parent isn't.
            if ($program === null || ($parent !== null && (self::program($parent['name'])['name'] ?? null) === $program['name']) || self::contained($id)) {
                continue;
            }

            $idFile = self::idFile($program['name'], $id);
            // PostgreSQL names its file after the version and cluster (17-main.pid).
            $variant = $program['variant'] ?? ($program['name'] === 'postgres' && $idFile !== null && preg_match('/^(\d{1,3})-/', basename($idFile), $version) === 1 ? $version[1] : null);
            $began = $booted + intdiv($process['ticks'], self::TICKS_A_SECOND);
            // PHP-FPM and sshd load a new program on reload without becoming a new process, and write their id again when they do.
            $started = max($began, $idFile === null ? 0 : (int) ServerFiles::changedAt($idFile));
            $latest = $started;
            if ($idFile === null && in_array($program['name'], self::RELOAD_IN_PLACE, true)) {
                // Nothing says when it last reloaded. PHP-FPM ends every worker before it loads its program again, so it was before the oldest one started.
                $oldest = $program['name'] === 'php-fpm' ? self::oldestWorker($processes, $id, $booted) : null;
                $latest = $oldest === null ? null : max($started, $oldest);
            }
            // PostgreSQL's program is in a folder named for its version: without one there's no saying which it is.
            $changed = $program['name'] === 'postgres' && $variant === null ? null : ServerFiles::placedAt(sprintf(self::PROGRAMS[$program['name']]['program'], (string) $variant));

            $key = $program['name'].'|'.$variant;
            // Two of the same (a second Redis): the one that has run longest.
            if (! isset($running[$key]) || $started < $running[$key]['started']) {
                $running[$key] = ['name' => $program['name'], 'variant' => $variant, 'started' => $started, 'latest' => $latest, 'changed' => $changed];
            }
        }

        $order = array_flip(array_keys(self::PROGRAMS));
        usort($running, fn (array $a, array $b): int => $order[$a['name']] <=> $order[$b['name']] ?: version_compare((string) $a['variant'], (string) $b['variant']));

        return array_map(fn (array $process): array => [
            'name' => $process['name'],
            'variant' => $process['variant'],
            'startedAt' => gmdate('Y-m-d\TH:i:s\Z', $process['started']),
            'startedAtLatest' => $process['latest'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', $process['latest']),
            'programChangedAt' => $process['changed'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', $process['changed']),
        ], $running);
    }

    /**
     * When the oldest of a process's workers started: the processes it
     * started that run under its own name. Null when it has none now (a
     * PHP-FPM that starts workers only as requests come in).
     *
     * @param  array<int, array{id: int, name: string, parent: int, ticks: int}>  $processes
     */
    private static function oldestWorker(array $processes, int $id, int $booted): ?int
    {
        $name = self::program($processes[$id]['name'])['name'] ?? null;
        $ticks = [];
        foreach ($processes as $process) {
            if ($process['parent'] === $id && (self::program($process['name'])['name'] ?? null) === $name) {
                $ticks[] = $process['ticks'];
            }
        }

        return $ticks === [] ? null : $booted + intdiv(min($ticks), self::TICKS_A_SECOND);
    }

    /**
     * When each program on the list last wrote its process id, which it
     * does as it starts: a few file times, cheap enough for every minute.
     * It only ever tells the reporter to read the server again.
     *
     * @return list<int|null>
     */
    public static function starts(): array
    {
        $starts = [];
        foreach (self::PROGRAMS as $program) {
            foreach ($program['ids'] as $pattern) {
                foreach (ServerFiles::matching($pattern) ?? [] as $file) {
                    $starts[] = ServerFiles::changedAt(substr($file, strlen(ServerFiles::$root)));
                }
            }
        }

        return $starts;
    }

    /**
     * A process's id, the name it runs under, its parent, and when it
     * started in the kernel's count since boot.
     *
     * @return array{id: int, name: string, parent: int, ticks: int}|null
     */
    private static function process(string $stat): ?array
    {
        // "2197 (nginx) S 1 2197 …": the name is in brackets and can hold anything, brackets included.
        $open = strpos($stat, '(');
        $close = strrpos($stat, ')');
        if ($open === false || $close === false || $close < $open) {
            return null;
        }

        $id = trim(substr($stat, 0, $open));
        $fields = explode(' ', trim(substr($stat, $close + 1)));
        // After the name: state, parent, … and the start time, the kernel's 22nd field.
        if (! ctype_digit($id) || ! ctype_digit($fields[1] ?? '') || ! ctype_digit($fields[19] ?? '')) {
            return null;
        }

        return ['id' => (int) $id, 'name' => substr($stat, $open + 1, $close - $open - 1), 'parent' => (int) $fields[1], 'ticks' => (int) $fields[19]];
    }

    /**
     * Which program on the list runs under a name, and for PHP-FPM which version (`php-fpm8.4`).
     *
     * @return array{name: string, variant: string|null}|null
     */
    private static function program(string $name): ?array
    {
        if (preg_match('/^php-fpm(\d{1,2}\.\d{1,2})?$/', $name, $version) === 1) {
            return ['name' => 'php-fpm', 'variant' => $version[1] ?? null];
        }

        return isset(self::PROGRAMS[$name]) && $name !== 'php-fpm' ? ['name' => $name, 'variant' => null] : null;
    }

    /**
     * The file a program wrote this process's id to when it started, by its path on the server.
     */
    private static function idFile(string $name, int $id): ?string
    {
        foreach (self::PROGRAMS[$name]['ids'] as $pattern) {
            foreach (ServerFiles::matching($pattern) ?? [] as $file) {
                if (trim((string) ServerFiles::readPath($file, 32)) === (string) $id) {
                    return substr($file, strlen(ServerFiles::$root));
                }
            }
        }

        return null;
    }

    private static function contained(int $id): bool
    {
        return preg_match(self::CONTAINED, (string) ServerFiles::read("/proc/{$id}/cgroup", self::STAT_BYTES)) === 1;
    }

    /**
     * When a process started, from what the kernel says about it
     * (/proc/<id>/stat) and when the server booted. Null for a line that
     * isn't one.
     */
    public static function startedAt(string $stat, int $booted): ?int
    {
        $process = self::process($stat);

        return $process === null ? null : $booted + intdiv($process['ticks'], self::TICKS_A_SECOND);
    }

    public static function bootedAt(): ?int
    {
        return preg_match('/^btime (\d+)$/m', (string) ServerFiles::read('/proc/stat', self::BOOT_BYTES), $boot) === 1 ? (int) $boot[1] : null;
    }
}
