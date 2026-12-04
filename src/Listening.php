<?php

namespace BlackAirplane\SkyLockReporter;

/**
 * The TCP ports this server listens on, and where each is bound: this
 * server only, a private address, a public one, or every address. Read from
 * the kernel's own table (/proc/net/tcp and tcp6), which any user can read.
 *
 * Only a port's number and one of four words leave the server: never an
 * address, and never what listens there, which the table doesn't say.
 * Listening isn't reachable: a firewall in front of the server decides
 * that, and nothing here can see one.
 */
final class Listening
{
    /** The kernel's tables, and how many hex digits an address is in each. */
    private const TABLES = ['/proc/net/tcp' => 8, '/proc/net/tcp6' => 32];

    /** A table lists the listening sockets first, a line of about 150 bytes each. */
    private const TABLE_BYTES = 1024 * 1024;

    /** The state the kernel gives a socket that's listening. */
    private const LISTEN = '0A';

    /** More than SkyLock keeps. */
    private const MOST = 256;

    /** The ports Linux hands out to programs that didn't ask for one, unless the server says otherwise. */
    private const HANDED_OUT = [32768, 60999];

    /**
     * Every port something listens on with where it's bound, lowest first.
     * A port bound two ways (on this server only, and on a private address)
     * is listed once for each. Null when the kernel's table can't be read,
     * or holds more than was read.
     *
     * A port in the range Linux hands out, bound on this server only, is
     * left out: those are programs talking to themselves on a port that's
     * different every time they start.
     *
     * @return list<array{port: int, scope: string}>|null
     */
    public static function ports(): ?array
    {
        $handedOut = self::handedOut();
        $ports = [];
        $read = false;

        foreach (self::TABLES as $table => $digits) {
            $contents = ServerFiles::read($table, self::TABLE_BYTES);
            if ($contents === null) {
                continue;
            }

            $read = true;
            $lines = explode("\n", $contents);
            $cut = strlen($contents) >= self::TABLE_BYTES;
            if ($cut) {
                // The last line may be part of one.
                array_pop($lines);
            }

            $listening = false;
            foreach ($lines as $line) {
                if (preg_match('/^\s*\d+:\s+([0-9A-F]{'.$digits.'}):([0-9A-F]{4})\s+[0-9A-F]+:[0-9A-F]{4}\s+([0-9A-F]{2})\s/i', $line, $socket) !== 1) {
                    continue;
                }

                $listening = strtoupper($socket[3]) === self::LISTEN;
                $port = (int) hexdec($socket[2]);
                $scope = $listening ? self::scope($socket[1]) : null;
                if ($scope === null || $port < 1 || ($scope === 'loopback' && $port >= $handedOut[0] && $port <= $handedOut[1])) {
                    continue;
                }

                $ports[sprintf('%05d|%s', $port, $scope)] = ['port' => $port, 'scope' => $scope];
            }

            // Cut off while still among the listening sockets: there are more than were read.
            if ($cut && $listening) {
                return null;
            }
        }

        if (! $read) {
            return null;
        }

        ksort($ports);

        return array_slice(array_values($ports), 0, self::MOST);
    }

    /**
     * Where an address is, as one of four words. The address itself goes no further than here.
     */
    private static function scope(string $hex): ?string
    {
        $address = self::address($hex);
        if ($address === null) {
            return null;
        }

        if (strlen($address) === 16) {
            if ($address === str_repeat("\0", 16)) {
                return 'any';
            }
            if ($address === str_repeat("\0", 15)."\x01") {
                return 'loopback';
            }
            if (! str_starts_with($address, str_repeat("\0", 10)."\xff\xff")) {
                $first = ord($address[0]);

                return match (true) {
                    // fc00::/7 is a private network's; fe80::/10 goes no further than the link.
                    ($first & 0xFE) === 0xFC, $first === 0xFE && (ord($address[1]) & 0xC0) === 0x80 => 'private',
                    default => 'public',
                };
            }

            // An IPv4 address written as an IPv6 one (::ffff:10.0.0.5).
            $address = substr($address, 12);
        }

        [$a, $b] = [ord($address[0]), ord($address[1])];

        return match (true) {
            $address === "\0\0\0\0" => 'any',
            $a === 127 => 'loopback',
            // 10/8, 172.16/12, 192.168/16, link-local, and the range carriers and private overlays (Tailscale) share.
            $a === 10, $a === 172 && $b >= 16 && $b <= 31, $a === 192 && $b === 168, $a === 169 && $b === 254, $a === 100 && $b >= 64 && $b <= 127 => 'private',
            default => 'public',
        };
    }

    /**
     * An address from the kernel's table as its bytes in order. The table
     * prints each four bytes as one number in the machine's own byte order,
     * which on every common server is backwards.
     */
    private static function address(string $hex): ?string
    {
        $bytes = strlen($hex) % 8 === 0 ? @hex2bin($hex) : false;
        if ($bytes === false) {
            return null;
        }

        return pack('S', 1) === "\x01\x00" ? implode('', array_map(strrev(...), str_split($bytes, 4))) : $bytes;
    }

    /**
     * @return array{int, int}
     */
    private static function handedOut(): array
    {
        $range = (string) ServerFiles::read('/proc/sys/net/ipv4/ip_local_port_range');

        return preg_match('/^\s*(\d{1,5})\s+(\d{1,5})\s*$/', $range, $ends) === 1 ? [(int) $ends[1], (int) $ends[2]] : self::HANDED_OUT;
    }
}
