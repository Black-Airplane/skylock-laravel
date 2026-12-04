<?php

namespace BlackAirplane\SkyLockReporter\Commands;

use BlackAirplane\SkyLockReporter\HealthChecks;
use BlackAirplane\SkyLockReporter\Packages;
use BlackAirplane\SkyLockReporter\SkyLockClient;
use Illuminate\Console\Command;

class TestCommand extends Command
{
    protected $signature = 'skylock:test {--packages : Show every row of the server\'s package list, not only how many}';

    protected $description = 'Check the SkyLock reporter is set up, and show exactly what it sends';

    public function handle(SkyLockClient $client, HealthChecks $checks): int
    {
        if (! $client->configured()) {
            $this->components->error('Set SKYLOCK_REPORTER_URL and SKYLOCK_REPORTER_TOKEN in .env first. An Owner or Admin creates the token in SkyLock, on the application\'s Settings tab under "From inside the app".');

            return self::FAILURE;
        }

        if (! $client->secure()) {
            $this->components->error('SKYLOCK_REPORTER_URL must start with https://, so the token is never sent unencrypted. Nothing was sent.');

            return self::FAILURE;
        }

        $results = $checks->run();
        $this->table(['Check', 'Status', 'Value'], array_map(fn (array $result): array => [
            $result['name'],
            $result['status'],
            isset($result['value']) ? $result['value'].' '.($result['unit'] ?? '') : '',
        ], $results));

        $read = ReportCommand::stack(fresh: true);
        $stack = $read['stack'];
        $this->table(['What it runs on', 'Sent as'], array_map(
            fn (string $key, mixed $value): array => [$key, is_scalar($value) || $value === null ? var_export($value, true) : (string) json_encode($value)],
            array_keys($stack),
            $stack,
        ));

        $packages = Packages::current(fresh: true);
        $this->showPackages($packages['list'] ?? null);

        // Sent even when SkyLock revoked the token: this is how to find out it's been restored.
        $sent = $client->send('POST', 'health', [
            ...ReportCommand::payload($results),
            'stackHash' => ReportCommand::hash($stack),
            'stackCollectedAt' => $read['collectedAt'],
            ...($packages === null ? [] : ['packagesHash' => $packages['hash']]),
        ], force: true);
        if ($sent !== null && array_key_exists('stackKnown', $sent)) {
            $client->send('PUT', 'stack', ReportCommand::stackPayload($read));
        }
        if ($sent !== null && $packages !== null && ($sent['packagesKnown'] ?? true) === false) {
            $client->send('PUT', 'packages', $packages['list'], timeout: ReportCommand::TIMEOUT);
        }

        if ($sent === null && $client->revoked()) {
            $this->components->error('SkyLock no longer accepts this token: its application was retired or its client was offboarded. Remove the package, or ask an Owner or Admin for a new token.');

            return self::FAILURE;
        }

        if ($sent === null) {
            $this->components->error('SkyLock didn\'t accept the report. Check SKYLOCK_REPORTER_URL and SKYLOCK_REPORTER_TOKEN, and the log.');

            return self::FAILURE;
        }

        $this->components->info('Connected. SkyLock received this report; it will arrive every minute from the scheduler.');

        return self::SUCCESS;
    }

    /**
     * The server's package list: how much of it there is, and every row
     * with --packages. It's sent only when it changes.
     *
     * @param  array<string, mixed>|null  $list
     */
    private function showPackages(?array $list): void
    {
        if ($list === null) {
            $this->components->twoColumnDetail('The server\'s packages', 'none sent: not an Ubuntu server of its own, or apt\'s lists couldn\'t be read');

            return;
        }

        /** @var list<array{id: string, suite: string, component: string}> $sources */
        $sources = $list['sources'];
        /** @var list<array{name: string, version: string|null, arch: string, from: list<int>, sourcePackage?: string, newer?: list<array{from: int, version: string}>, held?: bool}> $packages */
        $packages = $list['packages'];
        $count = fn (callable $where): int => count(array_filter($packages, $where));

        $this->table(['The server\'s packages', 'Sent as'], [
            ['Public sources', implode(', ', array_unique(array_column($sources, 'id'))).' ('.count($sources).' lists)'],
            ['Packages named, each one a public source carries', count($packages)],
            ['with a newer version waiting in a source', $count(fn (array $package): bool => isset($package['newer']))],
            ['with the version withheld (not a public one)', $count(fn (array $package): bool => $package['version'] === null)],
            ['held back from updates', $count(fn (array $package): bool => $package['held'] ?? false)],
            ['Packages counted, never named (no public source has them)', $list['unlisted']],
            ['Sources counted, never named or opened', $list['unknownSources']],
        ]);

        if ($this->option('packages')) {
            $source = fn (int $index): string => $sources[$index]['id'].' '.$sources[$index]['suite'].'/'.$sources[$index]['component'];
            $this->table(['Package', 'Version', 'Built for', 'From', 'Newer in'], array_map(fn (array $package): array => [
                $package['name'].(isset($package['sourcePackage']) ? " ({$package['sourcePackage']})" : ''),
                ($package['version'] ?? 'withheld').(($package['held'] ?? false) ? ' (held)' : ''),
                $package['arch'],
                implode(', ', array_map($source, $package['from'])),
                implode(', ', array_map(fn (array $newer): string => $newer['version'].' in '.$source($newer['from']), $package['newer'] ?? [])),
            ], $packages));
        }
    }
}
