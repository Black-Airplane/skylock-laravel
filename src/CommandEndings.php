<?php

namespace BlackAirplane\SkyLockReporter;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Events\Dispatcher;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Throwable;
use WeakMap;

/**
 * How a scheduled command ended, where the scheduler can't see it.
 *
 * On Laravel Cloud, Laravel runs each scheduled command as
 * `command 2>&1 | tee output`, and a pipe ends as its last program does. `tee`
 * always ends well, so every failed task read as finished.
 *
 * So the command says how it ended. The scheduler gives its process an id,
 * random and new for each run, in one environment variable; the reporter in
 * that process notes the exit code under that id (LocalState), and the
 * scheduler reads it once the command is over. The command itself runs exactly
 * as it did, and nothing the app sees changes: not the task's exit code, its
 * `onFailure()`, or what its error monitor is told. Only what SkyLock is told.
 *
 * A command that was killed, or stopped before Laravel could run it, never says,
 * and has failed. One that ended itself with `exit()` has a code PHP doesn't
 * tell anyone, so it's left as the scheduler has it. Where the scheduler sees
 * the exit code itself, none of this happens.
 */
final class CommandEndings
{
    /** Holds the id of the run a process is. The one environment variable the reporter sets. */
    public const VARIABLE = 'SKYLOCK_TASK_RUN';

    /** Noted by a command that has started, and by one that ended itself. */
    private const STARTED = '.';

    private const UNKNOWN = '?';

    /** @var WeakMap<Event, true> tasks that open a run each time they start */
    private WeakMap $followed;

    /** The run the scheduler is waiting for. */
    private ?string $run = null;

    public function __construct()
    {
        $this->followed = new WeakMap;
    }

    /**
     * In the scheduler, as a task starts. The run is opened by the last of the
     * task's own `before()` callbacks, so one that never gets to run (an
     * earlier run still holds its lock) has none to answer for.
     */
    public function follow(Event $task): void
    {
        if (isset($this->followed[$task]) || ! self::hidden($task)) {
            return;
        }

        $this->followed[$task] = true;
        $task->before(function (): void {
            $run = bin2hex(random_bytes(8));
            // Storage that can't be written couldn't be read back either.
            if (LocalState::openRun($run)) {
                $this->run = $run;
                $_ENV[self::VARIABLE] = $run;
            }
        });
    }

    /**
     * In the scheduler, once a task is over: whether its command failed without the scheduler knowing.
     */
    public function failed(): bool
    {
        if ($this->run === null) {
            return false;
        }

        $said = LocalState::closeRun($this->run);
        $this->run = null;
        unset($_ENV[self::VARIABLE]);

        return $said !== null && $said !== '0' && $said !== self::UNKNOWN;
    }

    /**
     * In the command's own process: says how it ends, if a scheduler is waiting to hear.
     */
    public static function tell(Dispatcher $events): void
    {
        $run = getenv(self::VARIABLE);
        // Taken once: a process started beside the command, or after it, isn't the command.
        if (! is_string($run) || preg_match('/^[a-f0-9]{16}$/', $run) !== 1 || LocalState::readRun($run) !== '') {
            return;
        }
        LocalState::noteRun($run, self::STARTED);
        // Nor is one the command starts itself.
        $_ENV[self::VARIABLE] = '';

        $running = false;
        $events->listen(CommandStarting::class, function (CommandStarting $event) use (&$running): void {
            $running = $running || self::isTheProcess($event->input);
        });
        $events->listen(CommandFinished::class, function (CommandFinished $event) use (&$running, $run): void {
            if (self::isTheProcess($event->input)) {
                $running = false;
                LocalState::noteRun($run, (string) $event->exitCode);
            }
        });
        // Reached by exit(), and by an error PHP can't go on from, but not by a process that's killed.
        register_shutdown_function(function () use (&$running, $run): void {
            $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;
            if ($running && ((error_get_last()['type'] ?? 0) & $fatal) === 0) {
                LocalState::noteRun($run, self::UNKNOWN);
            }
        });
    }

    /**
     * Whether the scheduler will run a task through a pipe that hides how it
     * ends, and the reporter in the command's process can say instead: an
     * artisan command, on its own, run as this user.
     */
    private static function hidden(Event $task): bool
    {
        if ($task instanceof CallbackEvent || $task->runInBackground || $task->user !== null) {
            return false;
        }

        try {
            $command = (string) $task->command;
            // What's in quotes is an argument, and `2>&1` sends output somewhere: neither runs anything else.
            $bare = (string) preg_replace('/"[^"]*"|\'[^\']*\'|\d*>&\d/', '', $command);

            return str_starts_with($command, Artisan::formatCommandString(''))
                && preg_match('/[|;&\n]/', $bare) === 0
                && str_contains(substr($task->buildCommand(), strlen($command)), '| tee ');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The command the process was started for, and not one it calls (`Artisan::call()`), whose input was never typed.
     */
    private static function isTheProcess(InputInterface $input): bool
    {
        return $input instanceof ArgvInput && ! $input instanceof StringInput;
    }
}
