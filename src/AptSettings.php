<?php

namespace BlackAirplane\SkyLockReporter;

/**
 * apt's settings as apt reads them: every file in /etc/apt/apt.conf.d in
 * the order of their names, then /etc/apt/apt.conf, the last one to set a
 * value winning. Until 0.8 the reporter read one file (20auto-upgrades),
 * which is where Ubuntu switches automatic updates on and not always where
 * a server switches them off.
 *
 * Only the one setting below is ever looked for, and only a yes or no
 * about it leaves the server. apt itself is never run.
 */
final class AptSettings
{
    private const PARTS = '/etc/apt/apt.conf.d';

    private const MAIN = '/etc/apt/apt.conf';

    /** How often, in days, the nightly job installs updates by itself. Not set, or 0, is never. */
    private const AUTOMATIC_UPDATES = 'apt::periodic::unattended-upgrade';

    /**
     * Whether automatic updates are switched on. Null when none of apt's
     * settings can be read.
     */
    public static function automaticUpdates(): ?bool
    {
        $files = self::files();
        if ($files === []) {
            return null;
        }

        $value = null;
        foreach ($files as $file) {
            $value = self::settings((string) ServerFiles::readPath($file, 1024 * 1024))[self::AUTOMATIC_UPDATES] ?? $value;
        }

        // The nightly job reads it as a number of days between runs, or "always".
        return $value !== null && (strtolower($value) === 'always' || (int) $value > 0);
    }

    /**
     * The files apt reads, in its order. In apt.conf.d it takes a name made
     * of letters, digits, `-`, `_` and `.`, with no ending or ending in
     * `.conf`: a copy a package upgrade left beside one
     * (20auto-upgrades.dpkg-old) is passed over, as apt passes over it.
     *
     * @return list<string>
     */
    private static function files(): array
    {
        $parts = array_values(array_filter(
            ServerFiles::matching(self::PARTS.'/*') ?? [],
            fn (string $path): bool => preg_match('/^[A-Za-z0-9_-]+(?:\.conf)?$|^[A-Za-z0-9_.-]+\.conf$/', basename($path)) === 1,
        ));
        sort($parts, SORT_STRING);

        return array_values(array_filter(
            [...$parts, ServerFiles::path(self::MAIN)],
            fn (string $path): bool => ServerFiles::readPath($path, 1) !== null,
        ));
    }

    /**
     * What a file sets, by each setting's full name in lower case. apt
     * writes one two ways, and both are read:
     *
     *     APT::Periodic::Unattended-Upgrade "1";
     *     APT::Periodic { Unattended-Upgrade "1"; };
     *
     * @return array<string, string>
     */
    private static function settings(string $text): array
    {
        // A quoted value first, so a `//` inside one (an address) isn't taken for a comment.
        preg_match_all('~"(?:[^"\\\\]|\\\\.)*"|//[^\n]*|/\*.*?\*/|^[ \t]*#[^\n]*|[{};]|[^\s{};"]+~ms', $text, $tokens);

        $settings = [];
        $scope = [];
        $words = [];
        foreach ($tokens[0] as $token) {
            if (str_starts_with($token, '//') || str_starts_with($token, '/*') || str_starts_with(ltrim($token), '#')) {
                continue;
            }

            if ($token === '{') {
                $scope[] = strtolower(trim($words[0] ?? '', '"'));
                $words = [];
            } elseif ($token === '}') {
                array_pop($scope);
                $words = [];
            } elseif ($token === ';') {
                // A name and its value. A value alone is one of a list, which nothing here asks about.
                if (count($words) === 2 && ! str_starts_with($words[0], '"')) {
                    $settings[implode('::', [...$scope, strtolower($words[0])])] = stripslashes(trim($words[1], '"'));
                }
                $words = [];
            } else {
                $words[] = $token;
            }
        }

        return $settings;
    }
}
