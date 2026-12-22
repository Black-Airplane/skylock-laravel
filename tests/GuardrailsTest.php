<?php

/*
 * Promises the package makes about itself, held against every file in src/
 * rather than against one code path: it never runs a command, talks to
 * SkyLock from one class and to nothing else, writes one file, and never
 * reads an exception's text to send it anywhere.
 *
 * A new file or a new call that breaks one fails here, so doing it has to be
 * a decision someone made and reviewed, not something that slipped in.
 */

/**
 * @return array<string, list<PhpToken>> every source file's tokens, by path from src/
 */
function sourceTokens(): array
{
    $files = [];
    $src = dirname(__DIR__).'/src';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
            $files[substr($file->getPathname(), strlen($src) + 1)] = array_values(array_filter($tokens, fn (PhpToken $token): bool => ! $token->isIgnorable()));
        }
    }
    ksort($files);

    return $files;
}

/**
 * Which files call a function (`exec(`) or a method (`->getMessage(`), by name.
 *
 * @param  list<string>  $names
 * @return array<string, list<string>> the names found, by file
 */
function filesCalling(array $names, bool $methods = false): array
{
    $found = [];
    foreach (sourceTokens() as $path => $tokens) {
        foreach ($tokens as $i => $token) {
            if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) || ($tokens[$i + 1] ?? null)?->text !== '(') {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;
            $isMethod = $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) ?? false;
            $name = strtolower(ltrim($token->text, '\\'));
            if ($isMethod === $methods && ! $previous?->is([T_FUNCTION, T_NEW]) && in_array($name, array_map(strtolower(...), $names), true)) {
                $found[$path][] = $name;
            }
        }
    }

    return array_map(fn (array $names): array => array_values(array_unique($names)), $found);
}

/**
 * Which files name a class or namespace (in a `use`, or in full).
 *
 * @return list<string>
 */
function filesNaming(string ...$fragments): array
{
    $found = [];
    foreach (sourceTokens() as $path => $tokens) {
        foreach ($tokens as $token) {
            if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && str_contains($token->text, '\\') && array_filter($fragments, fn (string $fragment): bool => str_contains($token->text, $fragment)) !== []) {
                $found[] = $path;
            }
        }
    }

    return array_values(array_unique($found));
}

it('reads every file in src', function () {
    expect(array_keys(sourceTokens()))->toContain('SkyLockClient.php', 'Stack.php', 'ServerFiles.php', 'Commands/ReportCommand.php')
        // The scan itself works: these are really there.
        ->and(filesCalling(['file_put_contents']))->toHaveKey('LocalState.php')
        ->and(filesCalling(['getMessage'], methods: true))->toHaveKey('HealthChecks.php');
});

it('never runs a command or evaluates code, anywhere', function () {
    expect(filesCalling(['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'unserialize', 'create_function', 'assert', 'call_user_func', 'call_user_func_array', 'extract', 'putenv', 'mail']))->toBe([])
        ->and(filesNaming('Facades\\Process', 'Symfony\\Component\\Process', 'Illuminate\\Process'))->toBe([]);

    foreach (sourceTokens() as $path => $tokens) {
        foreach ($tokens as $token) {
            expect($token->is([T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE]) || $token->text === '`')->toBeFalse("{$path} line {$token->line}: {$token->text}");
        }
    }
});

it('talks to SkyLock from one class, and to nothing else', function () {
    expect(filesNaming('Facades\\Http', 'Http\\Client', 'GuzzleHttp', 'Psr\\Http'))->toBe(['SkyLockClient.php'])
        ->and(filesCalling(['curl_init', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create', 'fopen', 'gethostbyname', 'gethostbyaddr', 'gethostname', 'dns_get_record', 'php_uname']))->toBe([]);
});

it('reads files in two places and writes one file', function () {
    // Its own notes, and the server's files: nothing else opens or lists one.
    expect(array_keys(filesCalling(['file_get_contents', 'file', 'readfile', 'parse_ini_file', 'scandir', 'glob', 'opendir', 'readlink'])))->toBe(['LocalState.php', 'ServerFiles.php'])
        ->and(array_keys(filesCalling(['file_put_contents', 'fwrite', 'rename', 'unlink', 'mkdir', 'touch', 'chmod', 'copy', 'symlink', 'tempnam'])))->toBe(['LocalState.php']);
});

it('reads nothing of a web request, anywhere', function () {
    expect(filesCalling(['request']))->toBe([])
        // A request's server values, headers, body, cookies and address stay where they are.
        ->and(filesCalling(['server', 'header', 'headers', 'input', 'query', 'cookie', 'cookies', 'ip', 'ips', 'getContent', 'fullUrl', 'userAgent', 'bearerToken', 'session'], methods: true))->toBe([]);
});

it('reads the environment only to recognise a platform, a deploy or its own run of a task, and config only through config()', function () {
    expect(array_keys(filesCalling(['getenv'])))->toBe(['CommandEndings.php', 'Stack.php'])
        ->and(filesCalling(['env']))->toBe([]);

    foreach (sourceTokens() as $path => $tokens) {
        foreach ($tokens as $i => $token) {
            // One variable is the reporter's own to set: which run of a task a process is (see CommandEndings).
            if ($path === 'CommandEndings.php' && $token->text === '$_ENV') {
                expect(implode('', array_map(fn (PhpToken $next): string => $next->text, array_slice($tokens, $i + 1, 5))))->toBe('[self::VARIABLE]');

                continue;
            }
            expect($token->is(T_VARIABLE) && in_array($token->text, ['$_ENV', '$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_REQUEST', '$_FILES', '$GLOBALS'], true))->toBeFalse("{$path} line {$token->line}: {$token->text}");
        }
    }
});

it('never takes an exception’s text or trace, except to tell a missing table apart', function () {
    expect(filesCalling(['getMessage', 'getTrace', 'getTraceAsString', 'getPrevious', '__toString', 'getFile', 'getLine', 'getSql', 'getRawSql', 'getBindings'], methods: true))
        ->toBe(['HealthChecks.php' => ['getmessage']]);
});

it('reads what the kernel says of a process and nothing a process holds: no environment or open file, and a command line only of the app’s own workers', function () {
    $named = [];
    foreach (sourceTokens() as $path => $tokens) {
        foreach ($tokens as $token) {
            if (! $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                continue;
            }

            expect(preg_match('#environ|/(maps|smaps|exe|fd|mem|root|io)\b#', $token->text) === 1)->toBeFalse("{$path} line {$token->line}: {$token->text}");
            if (preg_match('#cmdline|/cwd\b#', $token->text) === 1) {
                $named[$path][] = trim($token->text, '\'"');
            }
        }
    }

    // From 0.8, one class: which folder a process runs in says whether it's this app's, and only then is its
    // command line read, for `artisan` and the word after it. Nothing else of it is kept or sent (see Workers).
    expect($named)->toBe(['Workers.php' => ['/cwd', '/cmdline']]);
});

it('builds a request in one place, to ask a dashboard’s own check as a visitor, and signs nobody in', function () {
    expect(filesNaming('Http\\Request'))->toBe(['Dashboards.php'])
        ->and(array_keys(filesCalling(['check', 'allows', 'forUser'], methods: true)))->toBe(['Dashboards.php'])
        ->and(filesCalling(['actingAs', 'login', 'loginUsingId', 'onceUsingId', 'setUser', 'authenticate'], methods: true))->toBe([]);
});

it('writes out nothing shaped like a key, in the package, its tests or its docs', function () {
    // A made-up token written out in a test reads as a leaked key to whatever scans the repository,
    // SkyLock included: on 2026-12-05 one in SkyLock's own tests opened a finding there within a minute.
    $shapes = [
        'a GitHub token' => '/\\bgh[pousr]_[A-Za-z0-9]{36}\\b/',
        'a fine-grained GitHub token' => '/\\bgithub_pat_[A-Za-z0-9_]{16,}/',
        'a GitLab token' => '/\\bglpat-[A-Za-z0-9_-]{16,}/',
        'an AWS access key id' => '/\\b(?:AKIA|ASIA)[A-Z2-7]{16}\\b/',
        'a private key' => '/-----BEGIN (?:[A-Z]+ )?PRIVATE KEY-----/',
    ];

    $root = dirname(__DIR__);
    $files = [...(glob($root.'/*.md') ?: []), ...(glob($root.'/.github/workflows/*') ?: [])];
    foreach (['src', 'tests', 'config'] as $folder) {
        if (! is_dir($root.'/'.$folder)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
    }

    $found = [];
    foreach ($files as $file) {
        foreach ($shapes as $kind => $shape) {
            if (preg_match($shape, (string) file_get_contents($file)) === 1) {
                $found[] = substr($file, strlen($root) + 1).': '.$kind;
            }
        }
    }

    expect(count($files))->toBeGreaterThan(40)
        ->and($found)->toBe([]);
});
