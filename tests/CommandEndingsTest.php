<?php

use BlackAirplane\SkyLockReporter\LocalState;
use Symfony\Component\Process\Process;

/*
 * On Laravel Cloud the scheduler pipes each command into `tee`, whose exit
 * code is all it sees: a task that failed every night read as finished every
 * morning. Each case here is Laravel's own `schedule:run`, in a process of its
 * own, running a command in another (tests/Stubs/cloud/artisan).
 */

/**
 * @param  array<string, string>  $env
 * @return array{events: list<string>, output: string} what SkyLock would be told, and what the scheduler printed
 */
function ranOnLaravelCloud(array $env, bool $cloud = true): array
{
    LocalState::put('taskEventBatches', true);

    $scheduler = new Process([PHP_BINARY, __DIR__.'/Stubs/cloud/artisan', 'schedule:run'], env: [
        'APP_ENV' => 'production',
        'CACHE_STORE' => 'array',
        'SKYLOCK_REPORTER_URL' => 'https://skylock.example',
        'SKYLOCK_REPORTER_TOKEN' => TOKEN,
        'STATE' => LocalState::path(),
        'LARAVEL_CLOUD' => $cloud ? '1' : false,
        ...$env,
    ]);
    $scheduler->run();

    // Whatever happened, nothing is left lying about.
    expect(glob(LocalState::path().'.run-*'))->toBe([]);

    return [
        'events' => array_column(LocalState::takeNoted(), 'event'),
        'output' => $scheduler->getOutput().$scheduler->getErrorOutput(),
    ];
}

it('says a command failed on Laravel Cloud, however it failed', function (array $env) {
    expect(ranOnLaravelCloud($env)['events'])->toBe(['starting', 'failed']);
})->with([
    'an exit code' => [['TASK' => 'fails']],
    'an exception' => [['TASK' => 'throws']],
    'killed, after starting a process that ended well' => [['TASK' => 'killed']],
    'out of memory' => [['TASK' => 'runs-out-of-memory']],
    'no such command' => [['TASK' => 'no-such-command']],
    'broken before Laravel starts' => [['TASK' => 'works', 'BREAK_COMMANDS' => '1']],
    'after a command it called ended well' => [['TASK' => 'fails-after-a-success']],
    'and what the app does next ended well' => [['TASK' => 'fails', 'AFTER' => 'works']],
    'with its output sent somewhere' => [['TASK' => 'fails > /dev/null 2>&1']],
    'with a pipe in an argument' => [['TASK' => 'fails --env="a|b"']],
]);

it('says a command finished when it did, whatever failed around it', function (array $env) {
    expect(ranOnLaravelCloud($env)['events'])->toBe(['starting', 'finished']);
})->with([
    'it worked' => [['TASK' => 'works']],
    'commands it called failed' => [['TASK' => 'works-around-a-failure']],
    'what the app does next failed' => [['TASK' => 'works', 'AFTER' => 'fails']],
]);

it('leaves what it can’t know as the scheduler has it', function (array $env) {
    expect(ranOnLaravelCloud($env)['events'])->toBe(['starting', 'finished']);
})->with([
    'a command that ended itself with exit()' => [['TASK' => 'exits']],
    'a program that isn’t artisan' => [['EXEC' => 'false']],
    'a command whose failure the schedule forgives' => [['TASK' => 'fails || true']],
    'a run an earlier one’s lock kept from starting' => [['TASK' => 'fails', 'LOCKED' => '1']],
]);

it('changes nothing the app sees: its own callbacks and the scheduler’s answer are as they were', function () {
    $ran = ranOnLaravelCloud(['TASK' => 'fails']);

    expect($ran['output'])->toContain('app: success')->not->toContain('app: failure');
});

it('stays out of the way where the scheduler sees the exit code itself', function () {
    $failed = ranOnLaravelCloud(['TASK' => 'fails'], cloud: false);

    // From Laravel 12 it's said twice there: that the task finished, badly, and then that it failed.
    expect(array_values(array_unique($failed['events'])))->toBe(['starting', 'failed'])
        ->and($failed['output'])->toContain('app: failure')
        ->and(ranOnLaravelCloud(['TASK' => 'works'], cloud: false)['events'])->toBe(['starting', 'finished']);
});
