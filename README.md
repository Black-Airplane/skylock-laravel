# SkyLock reporter for Laravel

Reports a Laravel app's health and scheduled tasks to [SkyLock](https://getskylock.com), Black Airplane's monitoring platform. SkyLock checks your site from outside; this tells it what's happening inside: whether the database, cache and queue work, whether the scheduler is running, and whether each scheduled task ran on time.

## Requirements

PHP 8.2 or later and Laravel 11, 12 or 13, with the scheduler running (`schedule:run` every minute, as Laravel's own docs set it up).

## Install

```bash
composer require blackairplane/skylock-laravel
```

It does nothing until it has a token, so it's safe to merge first. An Owner or Admin creates the token in SkyLock, on the application's **Settings** tab under **From inside the app**. Add it to production's `.env`:

```dotenv
SKYLOCK_REPORTER_URL=https://getskylock.com
SKYLOCK_REPORTER_TOKEN=slr_...
```

Then check it works:

```bash
php artisan skylock:test
```

That's all. The app's scheduler already runs `schedule:run` every minute, and the package adds its report to it.

## What it sends

Only these, and nothing else:

- **Every minute, at the app's own second:** your PHP, Laravel and package versions; whether debug mode is on and whether the app thinks it's running in production (two booleans, from `APP_DEBUG` and `APP_ENV`, never their values); whether an error monitor is configured (one boolean); when it last read what the app runs on; and a list of health checks, each a name, a status (pass, warn or fail) and sometimes a number with a unit:
  - Database: can it run `select 1`.
  - Cache: can it write and read a value.
  - Queue size, and the oldest waiting job (database queues).
  - Failed jobs in the last hour.
  - Disk used, as a percentage.
  - Results from [spatie/laravel-health](https://github.com/spatie/laravel-health), if it's installed: name and status only.
- **What the app runs on, when it changes** (read at most once an hour, again within a minute of a deploy, a change to the server's packages or a restart of nginx or another program on its list, and straight away when someone asks SkyLock to check again; SkyLock asks for it when it doesn't have the latest):
  - The operating system's ID and version (`ubuntu`, `22.04`) and whether it's a container.
  - On Debian and Ubuntu: how many security updates are waiting, whether a restart is needed to finish installing updates (since when, and whether it's for a new kernel: a yes or no, never package names), which kernel is running (Ubuntu: its build and flavour), whether security updates install themselves, and whether Ubuntu Pro's extended support is on.
  - How the waiting security updates are counted, on Ubuntu: installed packages with a newer version in the release's security pocket (`noble-security`), from the package manager's own list of what's installed (`/var/lib/dpkg/status`) and apt's saved lists of what Ubuntu's archive offers (`/var/lib/apt/lists`). Ubuntu's own count (update-notifier's, in the login message) also counts packages that aren't installed but that a full upgrade would add, which unattended upgrades never install, so it can stay above zero on a server missing no fix. Every package's entry is read on the server, and for this count only the count leaves it. (From 0.7 the packages a public source carries are named in the server's package list, below.) Where apt keeps its lists compressed, or they can't be read, Ubuntu's count is sent instead. Debian: the count update-notifier keeps, where it's installed.
  - Which nginx is installed and who packaged it, on Debian and Ubuntu: its version (`1.28.1`) and `nginx-org`, `ondrej`, `ubuntu`, `debian` or `other`. The scheduler reads it from the package manager's own list (`/var/lib/dpkg/status`), so it needs no visitor: a site nobody has opened in days still says. Before 0.7, only nginx's version and packager left the server, never another package's name or version. From 0.7, see [The server's packages](#the-servers-packages).
  - Whether that nginx is the one running, or still waits on a restart: a yes or no, from two file times (when nginx's process id file, `/run/nginx.pid`, and its program, `/usr/sbin/nginx`, were written). An upgraded nginx keeps running the old version until it's restarted; this is how SkyLock can tell, within a minute, without a visitor.
  - The PHP running the scheduler, and the PHP serving web requests: about one web request in 50 notes its PHP version and SAPI after the response has gone, with one write to the cache. Nothing of the request is read. Each server keeps its own note for a week, and a note from before the server's packages last changed isn't sent. Set `SKYLOCK_REPORTER_WEB_RUNTIME=false` to turn that off.
  - Laravel's version; the default database's product and version (`mysql`, `8.0.36`) and who built it when its version says (`pgdg`, `ubuntu` or `debian`); Redis or Valkey's version when the cache, queue or sessions use it.
  - Where the database and Redis live, as a name from a fixed list worked out from their host on the server: `local`, `private-network` (another server on a private network), or a provider (`aws-rds`, `aws-elasticache`, `neon`, `upstash`, `digitalocean`, `laravel-cloud`, `supabase`, `planetscale`, `redis-cloud`, `azure`), or `other`. The host itself never leaves the app. It tells SkyLock who patches them.
  - The deployed commit (`SKYLOCK_COMMIT`, a platform's own variable, or the git checkout).
  - The hosting, from a fixed list (`laravel-cloud`, `forge`, `vapor`, `render`…).
  - A server key: a hash of the machine id, the same for every app on the server, so SkyLock can tell which apps share one. The machine id itself never leaves the server.
  - Whether an error monitor (Sentry, Bugsnag, Flare, Honeybadger, Rollbar, Nightwatch) is configured: one boolean.
  - From 0.7, on a Debian or Ubuntu server (not in a container), what the server itself is doing. See [The server](#the-server).
  - From 0.7, wherever the app runs, what a deploy left in it that production doesn't need. See [The app's install](#the-apps-install).
  - From 0.8, what quietly stops a server patching itself, how much memory it has and how often it ran out (see [The server](#the-server)); and which of the app's workers are running and whether a deploy left any on old code, how many failed jobs it keeps, whether it signs in to its database as a superuser, and whether its checkout keeps a sign-in token (see [The app at work](#the-app-at-work)).
- **From 0.7, an Ubuntu server's packages, when they change:** the installed packages a public source carries, each with its version and the sources that have it or a newer one. A package no public source carries is counted and never named. See [The server's packages](#the-servers-packages).

  It reads plain files and asks PHP and the app's own connections; it never runs a command. From 0.8 it asks the app's database two more things, each one read-only select that's written out under [The app at work](#the-app-at-work). Anything it can't read is sent as nothing.
- **When your schedule changes:** each scheduled task's cron expression, time zone, a label and a key that's a hash of its full command. The label is the task's `->description()` if it has one. Otherwise it's a single name taken from the command and nothing else: the artisan command (`backup:run`) or the program's file name (`sync.sh`), never a variable set in front of it, a path, a URL or an argument; a command with no plain name is "Scheduled task". Tasks limited to other environments (`->environments('production')` on staging) are left out: they never run there.
- **When a scheduled task starts, finishes or fails:** its key, and how long it took, sent with the next minute report (see [Task events](#task-events)). A task that repeats within the minute (`everyFifteenSeconds()` and the like) is reported for its first run each minute, every failure, and the first success after one.
- **When the scheduler skips a task that was due:** its key, and why, as one of three words: `condition` (its own `when()`, `skip()`, `between()` or the like said not to run), `overlapping` (an earlier run still holds its `withoutOverlapping()` lock) or `paused` (`schedule:pause`). Laravel says only that it skipped the task, so the reporter asks what Laravel asked, in the same order. SkyLock counts only `condition` as on time; a held lock or a paused schedule still makes the task late, with that as the cause. A skip it can't explain (the cache can't be read) isn't sent, so the task goes late as it always did. A task that repeats within the minute has its skips sent once a minute, and again when the reason changes.
- **When the queued work a scheduled task started finishes or fails:** the same events, noted by the queue worker and sent with the next minute report. See [Queued jobs](#queued-jobs).

### The server

From 0.7 the reporter says more about the server than what the app itself uses. All of it is read from files any user can read. SkyLock holds some of it to a rule and shows the rest.

- **Whether automatic updates ran.** Being switched on doesn't say they did. Three days, from the stamp files apt keeps for itself in `/var/lib/apt/periodic`: when apt last refreshed its lists, when an automatic update last ran to its end, and when the daily job last finished without an error. Days, not times.
- **Whether automatic updates are switched on, from 0.8 as apt itself reads its settings:** every file in `/etc/apt/apt.conf.d` in the order of their names, then `/etc/apt/apt.conf`, the last one to set `APT::Periodic::Unattended-Upgrade` winning, written either way apt allows. Before 0.8 only `20auto-upgrades` was read, which is where Ubuntu switches them on and not always where a server switches them off. Only that one setting is looked for, and a yes or no leaves the server.
- **From 0.8, what stops them quietly.** A server can have automatic updates on, a fresh "refreshed" stamp, and still hear of nothing new:
  - *The day apt's refresh last ended with no error* (`update-stamp`). The stamp 0.7 reads is touched when any source answers.
  - *The sources apt left behind when it last refreshed the rest.* apt puts each source's release file beside its lists again on every refresh, changed or not, so one a day older than the newest is one it couldn't refresh: the source renamed itself, its key ran out, or it's gone. A source in the reporter's [fixed table](#the-servers-packages) is named, by its id and suite, with the day it was last refreshed. Any other is counted.
  - *How many packages dpkg left partway through installing* (unpacked and not set up, or to be installed again), from dpkg's own list. An upgrade that was cut short leaves these, and apt refuses every other install until someone finishes it. A count, never a name.
- **From 0.8, how much memory and swap the server has, and how many times its kernel has killed a process for want of memory since it started,** with the day that was (`/proc/meminfo`, `/proc/vmstat`). How much is free this minute isn't sent: one reading an hour says little.
- **How many installed packages are held back from updates** (`apt-mark hold`), from dpkg's own list. A count, never a name.
- **The TCP ports the server listens on, and where each is bound:** a port number and one of four words, `loopback` (this server only), `private`, `public` or `any` (every address). From the kernel's own table (`/proc/net/tcp` and `tcp6`). Never an address, and never what listens there, which the table doesn't say. A port in the range Linux hands out to programs that didn't ask for one, bound on this server only, is left out. Listening isn't reachable: a firewall in front of the server decides that, and the reporter can't see one.
- **Whether ufw is switched on,** from `/etc/ufw/ufw.conf`. Not installed is off. It says nothing of a firewall in front of the server.
- **Which of nine programs are running, since when, and when each one's program on disk was last replaced:** `nginx`, `php-fpm`, `mysqld`, `mariadbd`, `postgres`, `redis-server`, `valkey-server`, `memcached` and `sshd`, and nothing else. An upgrade replaces the program, and what's running stays the old one until it's restarted, so the two times together show a fix that's installed and not yet at work.
  - The main process of each, from what the kernel says about it (`/proc/<id>/stat`). The reporter never reads the command line of any of them, or of any process but the app's own workers (from 0.8, see [The app at work](#the-app-at-work)), and never reads any process's environment.
  - PHP-FPM and PostgreSQL also say which version (`8.4`, `17`), since a server can run several.
  - "Since when" is two times, `startedAt` and `startedAtLatest`: the earliest and the latest the process can have started running the program it runs now. They're the same whenever the reporter can tell exactly, which is nearly always.
  - PHP-FPM and sshd load a new program on reload without becoming a new process. One that keeps a process id file writes it again when it does, so it counts as running from the later of when its process started and when it last wrote that file.
  - Ondřej Surý's PHP packages, which a Laravel Forge server has, keep no process id file, and a reload leaves nothing else behind that says when it happened. For that PHP-FPM `startedAt` is when its process started, and `startedAtLatest` is when its oldest worker did: PHP-FPM ends every worker before it loads its program again, so it last loaded it no later than that. It's null when it has no workers, and for an sshd without the file. A reload of that PHP-FPM is read within the hour, not the minute, unless a deploy comes with it.
  - A process inside a container on the server isn't counted. Two of the same program count once, as the one that has run longest.
  - Null when it can't see other users' processes (a server that hides them, `hidepid`).
- **How many programs were installed by hand:** what's in `/usr/local/bin` and `/usr/local/sbin` that no package owns, by dpkg's lists of each package's files. Nothing installed that way is in the package manager's list, so nothing says when it needs an update. A count, never a name.

### The server's packages

From 0.7, on an Ubuntu server (not in a container), the reporter sends which packages are installed and where each comes from. SkyLock could already count the security updates waiting in Ubuntu's archive. It couldn't see an update waiting anywhere else: in PostgreSQL's own source, Redis's, nginx's, or a PPA. Nothing installs from those automatically, so that's where a server falls behind without anyone noticing.

One rule decides what leaves the server: **a name is sent only when it's already public.**

- **A source is public only when it's in the reporter's fixed table,** and only when where it is (its host and path) and what its own release file calls itself (`Origin`) both match:
  - Ubuntu's archive, on Canonical's own hosts (a cloud's regional copy included) and the mirrors DigitalOcean, Linode and kernel.org run;
  - Ubuntu Pro;
  - PostgreSQL's (`apt.postgresql.org`), Redis's (`packages.redis.io`), nginx's (`nginx.org`), MySQL's, MariaDB's, Docker's and NodeSource's own;
  - Ondřej Surý's PHP packages, at his own address (`packages.sury.org/php`) and in the PPA they moved from, on Launchpad or the mirror of it at `ppa.setup-php.com`. No other PPA, because a PPA's name can be a client's;
  - the two agents DigitalOcean puts on a droplet (`droplet-agent` and `do-agent`), each from DigitalOcean's own source.

  Each was checked against the source itself before it was added.

  Every other source is counted, never named, and its lists are never opened. A private mirror that says it's Ubuntu's isn't believed.
- **A package is named only when one of those sources carries a package of that name.** Any other installed package is counted, never named.
- **Its version is sent when a public source has exactly that version,** or when every word in it is one those sources use in a version of that package (`ubuntu`, `pgdg`, `dfsg`). A private rebuild of a public package (`1.24.0-1acme1`) is named, since the name is public, and its version is withheld.
- **The source package it's built from** (`glibc` for `libc6`, which is the name Ubuntu files its advisories under) is taken from the public source's entry, never from the server's.

For each named package: its name, version, architecture, the sources that carry exactly the installed version, the newest version in each source that has a newer one, and whether it's held. Each source is its id from the table, its suite and its component (`ubuntu`, `noble-security`, `main`). Nothing else from a package's entry is read: not its description, maintainer, dependencies or files.

- It's read from the two lists apt keeps itself: what's installed (`/var/lib/dpkg/status`) and what each source offers (`/var/lib/apt/lists`, saved by every `apt update`). From 0.8 it also reads the lists Ubuntu's own Pro client keeps of what Ubuntu Pro offers a server that doesn't have it (`/var/lib/ubuntu-advantage/apt-esm/var/lib/apt/lists`), and marks that source `unattached`: a fix there is one the server is missing and can't install. Only Ubuntu Pro's two sources are read from that folder. A few megabytes at a time: about a third of a second and 19 MB for Ubuntu 24.04's 150 MB of lists.
- It's read again only when one of those files changes or the app is deployed with another release of the reporter (which may know a source the last one didn't), after everything else in the minute report has been sent, and kept in a file only the app's user can read (`storage/framework/cache/skylock-reporter.json.packages`).
- The minute report carries the list's hash, and SkyLock says whether it has it. The list itself is sent only when it doesn't: after an install, an upgrade, or an `apt update` that found something newer for a package the server has. A SkyLock that doesn't ask for it never gets it, and it's never read.
- Nothing is sent where it can't tell: where apt keeps its lists compressed (as Docker's Ubuntu images do), or a list can't be read whole. Never part of a list.
- A server whose apt uses a mirror that isn't in the table has its packages counted, not named, until the mirror is added. So does one that reaches its archive through a list of mirrors in a file (apt's `mirror+file`, as GitHub's CI runners do), since apt then names its lists after the file and not a host.
- `php artisan skylock:test` shows how much of it there is, and `php artisan skylock:test --packages` shows every row.
- CI holds the whole list against apt's own account, on Ubuntu 22.04 and 24.04 with PostgreSQL's and Redis's sources added.

### The app's install

- **How many dev-only Composer packages are installed** (`require-dev`, which `composer install --no-dev` leaves out), from Composer's own record. Of those, the ones that are development tools on a fixed list are named: `debugbar`, `ignition`, `telescope`, `clockwork`, `web-tinker`, `ray`, `dusk`, `phpunit`, `sail` and `boost`. No other package is named.
- **Telescope, Horizon and Pulse, when the app has them.** For each: whether its pages are registered, whether it's at the address it ships with (a yes or no, never the address), and what its own permission check answers a visitor nobody has signed in as.
  - Each of the three decides who gets in with a check the app defines (`Telescope::auth()`, `Horizon::auth()`, the `viewPulse` gate). The reporter asks that check, inside the app, what a visitor's request would ask it: nobody signed in, from an address that isn't the server's. It requests nothing from outside and loads no page.
  - The answer is yes, no, or null. Null when the check fails without someone signed in, or when the app has put its own middleware on the dashboard, because then the check isn't what decides.
  - It isn't whether anyone can reach the dashboard. A login in front of it, a firewall or a proxy may still stop them.
  - CI asks the real Telescope, Horizon and Pulse on Laravel 11, 12 and 13, and holds each answer against what a visitor's request gets.
- **What's at the top of `public/`** besides the app's own files: whether there's an environment file (`.env`, `.env.backup`) or a `.git` folder, how many PHP files besides `index.php`, how many database dumps and archives (by how their names end: `.sql`, `.zip`, `.tar.gz` and the like), and which of four tools by the name each is usually left under: `adminer`, `phpinfo`, `phpmyadmin` and `tinyfilemanager`. Only the top of the folder is listed, no file is opened, and no file's name is sent.
  - On Laravel Cloud, the health check the platform puts there itself (`healthz-TGFyYXZlbCBDbG91ZCAK.php`, in every app it runs) isn't counted. Anywhere else a file by that name is.

### The app at work

From 0.8, four things about the app that nothing else says. SkyLock shows them and doesn't judge them yet.

- **Which of the app's workers are running, and whether a deploy left any on old code.** A queue worker, Horizon, Reverb or Octane loads the app once and keeps it, so a deploy that doesn't restart one leaves the old code at work: a fix that's deployed isn't running.
  - For each kind running: how many, how many are from before the deploy that's live, and when the oldest started. And when that deploy went live, as far as the server shows.
  - The kinds are a fixed list of ten artisan commands: `queue:work`, `queue:listen`, `horizon`, `reverb:start`, `octane:start`, `pulse:check`, `pulse:work`, `schedule:work`, `nightwatch:agent` and `inertia:start-ssr`.
  - **This is the one place the reporter reads a command line,** and it's the app's own. It looks only at processes running in the app's folder or an earlier deploy of it (`/proc/<id>/cwd`, which the kernel shows to that process's own user and nobody else), and of each one's command line (`/proc/<id>/cmdline`) it looks for `artisan` and the word after it. Only when that word is on the list does anything leave the server, and then only the word. Never an argument, a queue's name, a connection or a path. A command that isn't on the list is never sent, counted or kept.
  - Which deploy a worker belongs to: where every deploy has a folder of its own (`releases/…` beside a `current` link), the folder it runs in says, and the deploy went live when the link last moved. Where a deploy changes one folder in place, a worker is from before it when it started before the checkout last moved (`.git/logs/HEAD`). Where neither is there to read, the count of old ones is null.
  - On a Debian or Ubuntu server only, not in a container. Read with the rest, so at most an hour old, and again within a minute of a deploy.
- **How many failed jobs the app keeps, and the day of the oldest.** A queue that fails quietly shows nowhere else: the minute report counts the last hour's only. One read-only select, where failed jobs are kept in a database table:

  ```sql
  select count(*) as failed, min(failed_at) as oldest from failed_jobs
  ```

  A count and a day. It never reads a job: not its name, what it carried, or why it failed.
- **Whether the app signs in to its database as a superuser.** An account that can do anything on the database server turns one flaw in the app into every database there, and on PostgreSQL into the server's files and programs too. One read-only select about the app's own account, answered yes or no:

  ```sql
  -- PostgreSQL
  select case when rolsuper then 1 else 0 end as answer from pg_roles where rolname = current_user
  -- MySQL and MariaDB: may it reconfigure the server, or make accounts?
  select count(*) as answer from information_schema.user_privileges
    where replace(grantee, '''', '') = current_user() and privilege_type in ('SUPER', 'CREATE USER')
  ```

  The account's name never leaves the app. Null for any other database, or when it couldn't ask.
- **Whether the app's checkout keeps a sign-in token in its remote's address** (`https://name:token@github.com/…` in `.git/config`, where a deploy tool or a person put it), and whether every account on the server can read that file. A token there opens whatever its owner can open, to anyone who can read the file, for as long as it lasts.
  - What leaves is the kind of token and a yes or no. The kind is known by how the token starts, which is all of it that's ever looked at: `github-app`, `github-personal`, `github-oauth`, `github-app-user`, `gitlab-personal`, `other` for one it doesn't know, or `none`.
  - Never the token or any part of it, the address, the repository or who it signs in as.

Those two selects and the health checks' own (`select 1`, the oldest waiting job and the last hour's failed ones) are every query the reporter writes, and all of them only read. What it notes between reports goes through Laravel's cache, wherever the app keeps that.

### Task events

From 0.6 the scheduler doesn't wait on SkyLock. When a task starts, finishes, fails or is skipped, the reporter adds a line to a file on the server (`storage/framework/cache/skylock-reporter.json.noted`, readable by the app's own user alone) and the scheduler carries on. The minute report sends what's been noted, oldest first, in batches of up to 100, each event with a random id so SkyLock records it once if a batch has to be sent twice. So:

- A task's start and end cost the scheduler a line in a file, not a request to SkyLock. Before 0.6 each one waited for SkyLock's answer, up to three seconds when it was slow.
- An event that doesn't get through waits for the next minute report instead of being lost, for up to two days. Waiting, they're kept beside the noted file (`.kept`). A batch SkyLock reads and refuses (it can't read it) is dropped rather than sent every minute.
- SkyLock hears of a run within the minute. It judges a task late by when it next starts, five minutes after it was due, so that minute changes nothing it decides.

The minute report waits for the app's own second of the minute (between 5 and 39 seconds past it, worked out from the token) before it sends anything, so SkyLock hears from apps one at a time instead of all at the top of the minute. The scheduler runs it with `--spread`; run by hand, it sends straight away.

The reporter notes events only while SkyLock says it takes batches, in its answer to every minute report. Against a SkyLock that doesn't, or where the file can't be written, events are sent straight away from the scheduler as before 0.6.

### On Laravel Cloud

There, Laravel's scheduler runs each command as `command 2>&1 | tee output`, so all it sees is that `tee` ended well: a command that fails every night reads as finished every morning. From 0.7.1 the command says how it ended instead:

- As a command starts, the scheduler gives its process a random id, new for each run, in an environment variable (`SKYLOCK_TASK_RUN`), and opens an empty file named for it beside the reporter's others (`skylock-reporter.json.run-<id>`).
- The reporter in the command's process notes the exit code in that file, and nothing else. The scheduler reads it when the command is over, and removes it. A command that was killed, ran out of memory or never got as far as Laravel said nothing, and has failed.
- Only what SkyLock is told changes. The command runs as it did, and Laravel still takes the task to have ended well, so `onFailure()`, `emailOutputOnFailure()` and your error monitor don't hear of it there.
- A command that ends itself with `exit()`, a task run with `exec()` or `user()`, and a command line that joins several commands are still reported as the scheduler has them.

Everywhere else, and for background tasks, the scheduler sees the exit code itself and none of this happens.

### Queued jobs

`Schedule::job(new NightlySync)` finishes the moment the job is queued, and the real work happens later on a queue worker, where it can fail or be killed for running too long without the scheduler knowing. So every job queued while a scheduled task runs carries the task's key in its payload, and so does every job those jobs queue, however far the work fans out.

- A task whose run queued exactly one job (the `Schedule::job` shape) is reported finished when that job finishes, with the job's running time. A job released to wait (a rate limit, say) isn't finished until it really is.
- Any job carrying a task's key that fails for good, or is killed for running too long, reports the task failed. That's once per run, however many of its jobs fail.
- Other tasks are reported as before, and the jobs they queue still report failures.

Workers don't wait on SkyLock. A worker notes how the work went in the app's cache and takes its next job, and the next minute report sends what was noted, after what the scheduler noted, so it reaches SkyLock within a minute. SkyLock judges a task late by when it next starts, so that minute changes nothing it decides. While SkyLock can't be reached, the notes wait for the next report that gets through (for up to two days, the newest 500). A cache store without locks can't share them safely, so there each worker sends straight away instead.

The payload gains a `skylock` entry (the task key, a random run id, and how far out the job is). The scheduler and the workers note a run's progress in the app's cache for up to two days, so both need the same cache store, as Laravel's scheduler already does for its own locks.

It never sends error messages, exception text, hostnames, addresses, connection names, queries, environment variables (names or values), command arguments, a file's name or anything a user entered. It sends over https only (an `http://` address is refused outside the `local` and `testing` environments, so the token never crosses a network unencrypted) and never follows a redirect. The minute report gives SkyLock ten seconds to answer, and the reporter never throws. Where task events are still sent from inside the scheduler (see [Task events](#task-events)), one is given up on after three seconds, and after one doesn't get through, tasks that run again within two minutes skip SkyLock for a minute (their next run reports them): an unreachable SkyLock costs your scheduler about one timeout a minute, however many tasks it runs. Failures, and tasks that run less often, are always sent.

## When SkyLock stops accepting the token

When an application is retired in SkyLock, or its client is offboarded, SkyLock answers its reporter `410 Gone` with `"revoked": true`. From 0.4.3 the reporter then stops: no minute report (its health checks don't run), no task events, nothing kept for queued work. It logs a warning once and checks once a day whether it's been restored. A new token, or `php artisan skylock:test`, resumes it at once. Only that answer stops it: a `410` without `revoked`, a `401` or SkyLock being down never does. To leave SkyLock for good, `composer remove blackairplane/skylock-laravel`.

## Commands

- `php artisan skylock:test` shows exactly what would be sent, and sends one report, even when SkyLock has revoked the token (so it's also how to resume straight away once it's restored). The server's package list is shown as counts; add `--packages` for every row.
- `php artisan skylock:sync-schedule` sends the schedule now, e.g. from a deploy script. It also happens automatically.
- `php artisan skylock:report` is the minute report; the scheduler runs it for you, with `--spread` to wait for the app's own second of the minute.

## Configuration

The defaults suit most apps. To change when the queue or disk counts as a problem, or how long the reporter waits for SkyLock, publish the config:

```bash
php artisan vendor:publish --tag=skylock-reporter
```

| Setting | Default | Meaning |
| --- | --- | --- |
| `thresholds.queue_size` | 1000 | Warn above this many waiting jobs |
| `thresholds.oldest_job_seconds` | 900 | Warn when a job has waited longer than this |
| `thresholds.disk_used_warn` | 90 | Warn at this percentage of disk used |
| `thresholds.disk_used_fail` | 98 | Fail at this percentage of disk used |
| `timeout` | 3 | Seconds a task event sent from the scheduler waits for SkyLock before giving up (the minute report waits ten) |
| `nightwatch_sample_rate` | 0.01 | The share of minute reports Laravel Nightwatch records (`SKYLOCK_REPORTER_NIGHTWATCH_SAMPLE_RATE`) |

Between minutes the reporter keeps a few things on the server, in `storage/framework/cache/skylock-reporter.json`: the schedule's hash and what the app runs on (the same facts it sends), whether SkyLock takes task events in batches, and, once SkyLock has revoked the token, a fingerprint of that token (a hash made for this file alone, not the token or anything SkyLock holds) and when to check again. Task events waiting to be sent are beside it (`.noted`, and `.kept` for what didn't get through), and so, on Laravel Cloud, is how a scheduled command ended, while it runs (`.run-<id>`). The files are readable only by the user the app runs as. It uses the app's cache only to check the cache works, and to note the web PHP.

## With Laravel Nightwatch

Every minute's report is much like the last, and Nightwatch would record each one in full: the scheduled task, the report's own process, the request to SkyLock, its cache calls and its queries, about 16,000 events a day before anyone uses the app. So the reporter has Nightwatch record one report in a hundred (about 14 a day, enough to see how long they take). A report Nightwatch skips is skipped whole, and one that throws is always recorded. Set `SKYLOCK_REPORTER_NIGHTWATCH_SAMPLE_RATE` between 0 and 1 to change it.

Task events and the web PHP note are sent from inside your app's own tasks and requests, so Nightwatch doesn't record them there: your tasks' records show your work, not SkyLock's. Without Nightwatch none of this does anything.

Without `SKYLOCK_REPORTER_TOKEN` the package does nothing at all, so it's safe to install everywhere and set the token only in production.

## Not Laravel?

Use a heartbeat instead: add one to a service in SkyLock and have your job request its URL when it finishes (`curl -fsS <url>`), or `<url>/fail` when it fails.

## Development

```bash
composer install
composer test      # Pest, on Orchestra Testbench
composer lint      # Pint
composer analyse   # PHPStan (Larastan), level 8
```

CI holds what the reporter reads of a server against the server's own tools, on a test machine (`tests/RealServerTest.php`). For a real server, where those tests can't run, `tests/RealServer/server-says.sh` prints what its own tools say, to hold against what SkyLock shows for it. It changes nothing and needs no sudo:

```bash
ssh forge@<server> 'bash -s' < tests/RealServer/server-says.sh
```

Unlike the reporter it prints names (every package source's address, and the programs installed by hand), so read it before you share it.

`tests/RealServer/server-unasked.sh` asks a server about what SkyLock doesn't show yet: how SSH lets people in, ufw's rules, who the databases and caches answer, the certificates on disk, each site's nginx settings, PHP's settings for the web, each app's files and configuration, what runs outside the apps, automatic updates, old code still running, and backups. Every answer is marked with who could send it: the reporter from a plain file, the reporter by asking PHP or the app, a command, or root only. That says what the reporter can learn next, and what needs another way in.

```bash
ssh forge@<server> 'bash -s' < tests/RealServer/server-unasked.sh              # as the app's user
ssh -t forge@<server> "$(cat tests/RealServer/server-unasked.sh)"              # sudo asks for its password, and root's answers are added
```

It changes nothing. It does boot each Laravel app once and run a few selects, ask Composer for the deployed lockfile's advisories, request ten addresses from each site over loopback, and fetch each package source's release file. Where apt has stopped refreshing a source, it asks apt why: apt refreshes that one source in a folder of its own under `/tmp`, which is removed again. Asked as root, it asks root everything first and then gives root up, before Composer or the app runs; each question to root leaves a line in the server's own sudo log. It prints names (sites, units, programs, package sources) and never a secret, an address or a file's contents.

## Security

Report vulnerabilities privately; see [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
