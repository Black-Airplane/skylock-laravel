<?php

namespace BlackAirplane\SkyLockReporter;

use Composer\InstalledVersions;
use Throwable;

/**
 * The packages installed on this server and where each comes from, so
 * SkyLock can see an update that's waiting in a source nothing installs
 * from automatically: PostgreSQL's own, Redis's, a PPA.
 *
 * It's read from the two lists apt keeps itself, what's installed
 * (/var/lib/dpkg/status) and what each source offers (/var/lib/apt/lists),
 * a few megabytes at a time. Ubuntu only, and never in a container.
 *
 * What leaves the server is only what's public already:
 * - A package is named only when a public source (AptSources) carries a
 *   package of that name. Any other is counted, never named.
 * - Its version is sent when a public source carries exactly that version,
 *   or when every word in it (two letters or more) is one a public source
 *   uses in a version of that package. A private rebuild (`1.24.0-1acme1`)
 *   is named, since the name is public, and its version is withheld.
 * - The source package it was built from is taken from the public source's
 *   own entry, never from the server's.
 * - A source that isn't in the table is counted, never named, and its
 *   lists are never opened.
 */
final class Packages
{
    /** The package manager's own list of what's installed. */
    private const INSTALLED = '/var/lib/dpkg/status';

    /** A package's or a source package's name, as Debian allows them. */
    private const NAME = '/^[a-z0-9][a-z0-9+.-]{0,99}$/';

    private const VERSION = '/^[0-9A-Za-z.+~:-]{1,100}$/';

    private const ARCHITECTURE = '/^[a-z0-9-]{1,16}$/';

    /** SkyLock takes a list up to 512 KB: a server with several thousand packages. A bigger one isn't sent. */
    private const MOST_BYTES = 500_000;

    /** Tests say which release of the reporter this is. */
    public static ?string $release = null;

    /**
     * The list as it is now, with the hash SkyLock knows it by: built again
     * when the server's packages or apt's lists have changed, or the
     * reporter itself is another release, and otherwise what was kept from
     * the last time. Null when there's nothing to say:
     * not an Ubuntu server, or it couldn't tell.
     *
     * @return array{hash: string, list: array<string, mixed>}|null
     */
    public static function current(bool $fresh = false): ?array
    {
        try {
            $fingerprint = self::fingerprint();
            if ($fingerprint === null) {
                return null;
            }

            $kept = LocalState::get('packages');
            if (! $fresh && is_array($kept) && ($kept['fingerprint'] ?? null) === $fingerprint) {
                if (! is_string($kept['hash'] ?? null)) {
                    // It couldn't tell last time, and nothing has changed since.
                    return null;
                }

                $list = json_decode((string) LocalState::keptList(), true);
                if (is_array($list) && self::hashOf($list) === $kept['hash']) {
                    return ['hash' => $kept['hash'], 'list' => $list];
                }
            }

            $list = self::attempt(self::list(...));
            $json = $list === null ? '' : (string) json_encode($list);
            $built = $list === null || strlen($json) > self::MOST_BYTES ? null : ['hash' => sha1($json), 'list' => $list];

            // Kept with what it was built from, so it's read again only when that changes: also when it couldn't tell.
            LocalState::keepList($built === null ? null : $json);
            LocalState::put('packages', ['fingerprint' => $fingerprint, 'hash' => $built['hash'] ?? null]);

            return $built;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The hash of the list as it was last built, for the minute report to
     * ask SkyLock whether it has it. Null when none was.
     */
    public static function hash(): ?string
    {
        $kept = LocalState::get('packages');

        return is_array($kept) && is_string($kept['hash'] ?? null) ? $kept['hash'] : null;
    }

    /**
     * Whether the list with this hash is still the server's: nothing it was
     * built from has changed since. A few file times, and the list itself
     * isn't read.
     */
    public static function isCurrent(string $hash): bool
    {
        $kept = LocalState::get('packages');

        return is_array($kept) && ($kept['hash'] ?? null) === $hash && ($kept['fingerprint'] ?? null) === self::fingerprint();
    }

    /**
     * SkyLock read a list and won't take it: the same one isn't sent again.
     */
    public static function refused(string $hash): void
    {
        LocalState::put('packagesRefused', $hash);
    }

    public static function wasRefused(string $hash): bool
    {
        return LocalState::get('packagesRefused') === $hash;
    }

    /**
     * @param  array<string, mixed>  $list
     */
    public static function hashOf(array $list): string
    {
        // As the request's body is written, so SkyLock can hash what arrives without reading it.
        return sha1((string) json_encode($list));
    }

    /**
     * Changes when the server's packages do, or when apt refreshes what its
     * sources offer: a few file times, cheap enough for every minute. And
     * when the reporter itself is another release, which may read the same
     * server differently (a source added to its table): what an older one
     * built isn't kept. Null where there's no package list to read (not an
     * Ubuntu server).
     */
    public static function fingerprint(): ?string
    {
        if (Stack::serverSystem() !== 'ubuntu') {
            return null;
        }

        $installed = ServerFiles::changedAt(self::INSTALLED);
        if ($installed === null) {
            return null;
        }

        $lists = [];
        foreach ([...(ServerFiles::matching(AptSources::LISTS.'/*_Packages*') ?? []), ...(ServerFiles::matching(AptSources::PRO_LISTS.'/*_Packages*') ?? [])] as $path) {
            $file = substr($path, strlen(ServerFiles::$root));
            // By its whole path: Ubuntu Pro's lists have the names apt's own would.
            $lists[$file] = ServerFiles::changedAt($file);
        }

        return sha1((string) json_encode([self::release(), $installed, $lists]));
    }

    /**
     * Which release of the reporter this is, by its version and the commit Composer installed.
     */
    private static function release(): string
    {
        if (self::$release !== null) {
            return self::$release;
        }

        try {
            return InstalledVersions::getPrettyVersion('blackairplane/skylock-laravel').'@'.InstalledVersions::getReference('blackairplane/skylock-laravel');
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * Every installed package a public source carries, with the sources
     * that have exactly the installed version (`from`) and the ones that
     * have a newer one (`newer`); how many installed packages no public
     * source carries; and how many sources aren't public ones.
     *
     * Null when it can't tell: apt keeps its lists compressed (as Docker's
     * Ubuntu images do), there are none, or a list couldn't be read whole
     * or changed while it was read. Never part of a list.
     *
     * A source the server knows of and can't install from is marked
     * `unattached`: Ubuntu Pro's, on a server that doesn't have it
     * (AptSources::PRO_LISTS). What's newer there is a fix the server is
     * missing and can't get.
     *
     * @return array{schema: int, sources: list<array{id: string, suite: string, component: string, unattached?: true}>, packages: list<array<string, mixed>>, unlisted: int, unknownSources: int}|null
     */
    public static function list(): ?array
    {
        $files = ServerFiles::matching(AptSources::LISTS.'/*_Packages');
        if ($files === null || $files === [] || (ServerFiles::matching(AptSources::LISTS.'/*_Packages.*') ?? []) !== []) {
            return null;
        }

        /** @var array<string, list<array{architecture: string, version: string, held: bool}>> $installed */
        $installed = [];
        $whole = ServerFiles::eachEntry(ServerFiles::path(self::INSTALLED), function (array $entry) use (&$installed): void {
            if (in_array($entry['Status'] ?? '', ['install ok installed', 'hold ok installed'], true)) {
                $installed[$entry['Package']][] = ['architecture' => $entry['Architecture'], 'version' => $entry['Version'], 'held' => $entry['Status'] === 'hold ok installed'];
            }
        });
        if (! $whole || $installed === []) {
            return null;
        }

        /** @var array<string, array{id: string, suite: string, component: string, unattached?: true}> $sources by "id|suite|component" */
        $sources = [];
        /** @var array<string, true> $unknown the sources that aren't public ones, by where they are */
        $unknown = [];
        /** @var array<string, array<int, array<string, array{exact: bool, newest: string|null}>>> $carried by name, installed copy and source */
        $carried = [];
        /** @var array<string, array<string, true>> $words every word a public source uses in a version of the package */
        $words = [];
        /** @var array<string, array{version: string, source: string}> $builtFrom the source package of the newest public version */
        $builtFrom = [];
        /** @var array<string, string|null> $ids */
        $ids = [];

        $offered = self::proLists();

        foreach ([...$files, ...$offered] as $path) {
            $unattached = in_array($path, $offered, true);
            $named = AptSources::named(basename($path));
            // A list with no suite in its name is a private repository's flat one: counted by where it is.
            $at = $named['at'] ?? (string) preg_replace('/_Packages$/', '', basename($path));
            $id = match (true) {
                $named === null => null,
                $unattached => AptSources::id($at, $named['suite'], AptSources::PRO_LISTS),
                default => $ids[$at.'|'.$named['suite']] ??= AptSources::id($at, $named['suite']),
            };
            if ($unattached && ($named === null || ! in_array($id, AptSources::PRO, true) || isset($sources[$id.'|'.$named['suite'].'|'.$named['component']]))) {
                // Not Ubuntu Pro's after all, or the server has Pro and apt's own lists have said so already.
                continue;
            }
            if ($named === null || $id === null) {
                $unknown[$at] = true;

                continue;
            }

            $source = $id.'|'.$named['suite'].'|'.$named['component'];
            $sources[$source] = ['id' => $id, 'suite' => $named['suite'], 'component' => $named['component'], ...($unattached ? ['unattached' => true] : [])];

            $whole = ServerFiles::eachEntry($path, function (array $entry) use ($installed, $source, &$carried, &$words, &$builtFrom): void {
                $name = $entry['Package'];
                if (! isset($installed[$name])) {
                    return;
                }

                foreach (self::wordsIn($entry['Version']) as $word) {
                    $words[$name][$word] = true;
                }
                if (! isset($builtFrom[$name]) || DebianVersion::compare($entry['Version'], $builtFrom[$name]['version']) > 0) {
                    // "glibc (2.39-0ubuntu8)": the name, without the version it was built at.
                    $builtFrom[$name] = ['version' => $entry['Version'], 'source' => explode(' ', $entry['Source'] ?? $name)[0]];
                }

                foreach ($installed[$name] as $copy => $package) {
                    // A package built for every architecture is listed as `all`.
                    if ($entry['Architecture'] !== $package['architecture'] && $entry['Architecture'] !== 'all' && $package['architecture'] !== 'all') {
                        continue;
                    }

                    $order = DebianVersion::compare($entry['Version'], $package['version']);
                    $seen = $carried[$name][$copy][$source] ?? ['exact' => false, 'newest' => null];
                    $carried[$name][$copy][$source] = [
                        'exact' => $seen['exact'] || $order === 0,
                        'newest' => $order > 0 && ($seen['newest'] === null || DebianVersion::compare($entry['Version'], $seen['newest']) > 0) ? $entry['Version'] : $seen['newest'],
                    ];
                }
            });
            if (! $whole) {
                return null;
            }
        }

        ksort($sources);
        $index = array_flip(array_keys($sources));

        $packages = [];
        $unlisted = 0;
        ksort($installed);
        foreach ($installed as $name => $copies) {
            foreach ($copies as $copy => $package) {
                $found = $carried[$name][$copy] ?? [];
                if ($found === [] || preg_match(self::NAME, (string) $name) !== 1 || preg_match(self::ARCHITECTURE, $package['architecture']) !== 1) {
                    $unlisted++;

                    continue;
                }

                $from = $newer = [];
                foreach ($found as $source => $has) {
                    if ($has['exact']) {
                        $from[] = $index[$source];
                    }
                    if ($has['newest'] !== null && preg_match(self::VERSION, $has['newest']) === 1) {
                        $newer[] = ['from' => $index[$source], 'version' => $has['newest']];
                    }
                }
                sort($from);
                usort($newer, fn (array $a, array $b): int => $a['from'] <=> $b['from']);

                // Public when a public source has exactly this version, or it's made only of words those sources use for the package.
                $public = preg_match(self::VERSION, $package['version']) === 1
                    && ($from !== [] || array_diff(self::wordsIn($package['version']), array_keys($words[$name] ?? [])) === []);
                $builtFromName = $builtFrom[$name]['source'] ?? $name;

                $packages[] = [
                    'name' => (string) $name,
                    'version' => $public ? $package['version'] : null,
                    'arch' => $package['architecture'],
                    'from' => $from,
                    // Only what differs from the usual is sent, to keep a long list short.
                    ...($builtFromName !== $name && preg_match(self::NAME, $builtFromName) === 1 ? ['sourcePackage' => $builtFromName] : []),
                    ...($newer !== [] ? ['newer' => $newer] : []),
                    ...($package['held'] ? ['held' => true] : []),
                ];
            }
        }

        return [
            'schema' => 1,
            'sources' => array_values($sources),
            'packages' => $packages,
            'unlisted' => $unlisted,
            'unknownSources' => count($unknown),
        ];
    }

    /**
     * The lists Ubuntu's Pro client keeps of what Ubuntu Pro offers a
     * server that isn't attached to it, as paths on disk. None when there's
     * no such client, the server has Pro, or any of them can't be read as
     * the others are: what Pro offers is then left out whole, and the rest
     * of the list is sent as before.
     *
     * @return list<string>
     */
    private static function proLists(): array
    {
        $lists = ServerFiles::matching(AptSources::PRO_LISTS.'/*_Packages') ?? [];
        if ((ServerFiles::matching(AptSources::PRO_LISTS.'/*_Packages.*') ?? []) !== []) {
            return [];
        }
        foreach ($lists as $path) {
            if (! @is_readable($path)) {
                return [];
            }
        }

        return $lists;
    }

    /**
     * The words in a version: `ubuntu` and `pgdg` in `17.7-1.pgdg24.04+1ubuntu2`.
     * Numbers, punctuation and a letter on its own (tzdata's `2025a`,
     * OpenSSH's `9.6p1`) can't name anyone; a word can.
     *
     * @return list<string>
     */
    private static function wordsIn(string $version): array
    {
        preg_match_all('/[a-z]{2,}/', strtolower($version), $words);

        return array_values(array_unique($words[0]));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private static function attempt(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }
}
