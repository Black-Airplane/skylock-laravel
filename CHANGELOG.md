# Changelog

## 0.8.0 (beta)

What quietly stops a server patching itself, and four things about the app at work that nothing else says. SkyLock shows all of it and judges none of it yet.

- **Whether automatic updates are switched on is read as apt reads it:** every file in `/etc/apt/apt.conf.d` in order, then `/etc/apt/apt.conf`, the last to set it winning, written either way apt allows. Before, only `20auto-upgrades` was read, so a server that switched them off in another file was sent as having them on.
- **The day apt's refresh last ended with no error,** beside the day any source last answered, which is all 0.7 could say.
- **The sources apt left behind when it last refreshed the rest:** a source that renamed itself, whose key ran out, or that's gone. One in the fixed table is named with the day it was last refreshed; any other is counted. The first server surveyed had run for months on a PHP source that had stopped answering, with automatic updates on and every stamp fresh.
- **How many packages dpkg left half installed.** apt refuses every other install until someone finishes them.
- **The fixes only Ubuntu Pro has for the server's packages, on a server that doesn't have Pro.** Ubuntu's own Pro client keeps apt's lists for Pro's sources in a folder of its own (`/var/lib/ubuntu-advantage/apt-esm`), which is where the sign-in message gets "22 additional security updates can be applied with ESM Apps". The package list reads them as it reads apt's others, and marks the source `unattached`: the server knows what's there and can't install it. Only Ubuntu Pro's two sources are read from that folder, by the same test as any source (where it is, and what its release file calls it). Where the folder isn't there or can't be read, the list is sent as before.
- **How much memory and swap the server has, and how many times its kernel has killed a process for want of memory** since it started.
- **Which of the app's workers are running, and how many a deploy left on old code:** queue workers, Horizon, Reverb, Octane and six more, from a fixed list of artisan commands.
  - **This changes a promise.** Until now the reporter never read a process's command line. It now reads the command line of processes running in the app's own folder (or an earlier deploy of it), looks for `artisan` and the word after it, and sends that word only when it's on the list. Never an argument, a queue's name or a path, and never another app's process: the kernel shows which folder a process runs in to that process's own user only. The tests hold it to one class (`Workers`), and to sending nothing a command line carried but the word.
- **How many failed jobs the app keeps, and the day of the oldest.** One read-only select of a count and a date. It never reads a job.
- **Whether the app signs in to its database as a superuser** (PostgreSQL's `rolsuper`; on MySQL and MariaDB, `SUPER` or `CREATE USER` on the whole server). One read-only select about the app's own account. A yes or no; the account's name stays in the app.
- **Whether the app's checkout keeps a sign-in token in its remote's address, and whether every account on the server can read the file it's in.** The kind of token from a fixed list, by how it starts. Never the token, the address or the repository.
- Both selects are written out in the README, with every other query the reporter runs.
- Read with the rest of what the app runs on: at most once an hour, and within a minute of a deploy. None of it is in the minute report.
- CI holds what Ubuntu Pro offers against the Pro client's own account (`pro security-status`), package by package, on a real Ubuntu 22.04 and 24.04 with ImageMagick installed.
- CI holds the new facts against a real Ubuntu 22.04 and 24.04: apt's settings against `apt-config`, written each way apt allows; half-installed packages against `dpkg-query`, with one left unpacked; that apt puts every source's release file there again on a refresh; memory against the kernel's own files; real workers started, one from before a deploy, with arguments that must not leave; and the superuser select against a real PostgreSQL and MySQL, each with a superuser and an account of an app's own.
- `tests/RealServer/server-unasked.sh` now says why apt couldn't refresh a source when the only line that says so is apt's "Failed to fetch". It threw that line away, so a source apt couldn't reach read as refreshed without complaint.
- Has 0.7.1's fix for scheduled commands on Laravel Cloud, from the second beta.
- Needs a SkyLock that knows the new keys to be shown. An older one takes the report and ignores them.

## 0.7.1

On Laravel Cloud, a scheduled command that failed is reported as failed. Until now every one read as finished.

- **Why it was hidden:** on Laravel Cloud, Laravel's scheduler runs each command as `command 2>&1 | tee output`, and a pipe ends as its last program does. `tee` always ends well, so the scheduler, and the reporter with it, never saw a command's exit code. It's so on Laravel 11, 12 and 13.
- **The command now says how it ended.** The scheduler gives its process a random id, new for each run, in one environment variable (`SKYLOCK_TASK_RUN`), and the reporter in that process notes the exit code under it in a file beside the reporter's others, gone as soon as it's read. A command that was killed, ran out of memory or never got as far as Laravel has failed too.
- **Nothing else about the app changes.** The command runs exactly as it did, and Laravel still sees what it saw: `onFailure()`, `emailOutputOnFailure()` and your error monitor don't hear of these failures on Laravel Cloud. SkyLock does.
- **What still can't be seen there:** a command that ends itself with `exit()`, a task run with `exec()` or as another user (`user()`), and a command line that joins several commands. Those are reported as the scheduler has them, as before.
- **Expect to hear of tasks that were already failing.** The first run after updating is the first that can say so.
- Anywhere but Laravel Cloud nothing changes: the scheduler sees the exit code itself.
- Tested with Laravel's own scheduler running real processes, on each version of Laravel and PHP the reporter supports.

## 0.7.0

The reporter says what the server itself is doing, not only what the app uses, and what a deploy left in the app that production doesn't need. SkyLock shows all of it and judges none of it yet.

- **Whether automatic updates ran,** which being switched on doesn't say: the days apt last refreshed its lists, an automatic update last ran to its end, and the daily job last finished without an error. And how many installed packages are held back from updates.
- **The TCP ports the server listens on, and where each is bound:** this server only, a private address, a public one, or every address. Never an address. Listening isn't reachable, which only a look from outside can say.
- **Whether ufw is switched on.**
- **Which of nine programs are running, since when, and when each one's program was last replaced:** nginx, PHP-FPM, MySQL, MariaDB, PostgreSQL, Redis, Valkey, memcached and sshd. A restart of any of them is read within a minute, as an nginx restart already was.
  - "Since when" is the earliest and the latest it can have started running the program it runs now (`startedAt`, `startedAtLatest`), the same time whenever the reporter can tell exactly. Ondřej Surý's PHP packages, which a Forge server has, keep no process id file, so nothing on the server says when that PHP-FPM last reloaded. For it the reporter says what it can: no later than its oldest worker started.
- **How many programs in `/usr/local/bin` and `/usr/local/sbin` no package owns.**
- **An Ubuntu server's packages, and where each comes from,** so SkyLock can see an update waiting in a source nothing installs from automatically: PostgreSQL's own, Redis's, nginx's, a PPA.
  - A name is sent only when it's already public. A package is named only when a source in the reporter's fixed table carries it, and a source is in the table only when its host, its path and its own `Origin` all match. Everything else is counted and never named, and a source that isn't public is never opened.
  - A private rebuild of a public package is named, and its version is withheld.
  - Ondřej Surý's PHP packages are known in three places: at `packages.sury.org/php`, in his PPA (which says it's frozen and that they've moved there), and on the mirror of that PPA at `ppa.setup-php.com`, which the first real server used.
  - The two agents DigitalOcean puts on a droplet are known too, each from DigitalOcean's own source.
  - Sent only when it changes: the minute report carries its hash, and SkyLock says whether it has it. Read again only when dpkg's list or apt's lists change, or the reporter itself is another release, after everything else has been sent. About a third of a second and 19 MB for Ubuntu 24.04's 150 MB of lists.
  - `skylock:test` shows how much of it there is, and `skylock:test --packages` every row.
- **How many dev-only Composer packages are installed,** and which of them are tools on a fixed list (Debugbar, Ignition, Telescope and seven more).
- **What Telescope, Horizon and Pulse's own permission checks answer a visitor nobody has signed in as,** asked inside the app. Nothing is requested from outside.
- **What's at the top of `public/`** that the app didn't put there: an environment file, a `.git` folder, PHP files besides `index.php`, database dumps and archives, and four known tools. Counts and kinds, never a file's name.
  - On Laravel Cloud, the health check the platform puts in every app it runs isn't counted.
- Still plain files only, and still no command run. The server facts are for Debian and Ubuntu servers (the package list for Ubuntu only) and are left out in a container. The rest works wherever the app runs.
- The time the minute report has for sending now starts after it has read the server, which takes a moment after a deploy or an upgrade.
- CI holds each server fact against the server's own tools on Ubuntu 22.04 and 24.04 (`ss`, systemd and `ps`, `apt-mark`, `ufw`, `dpkg`, and apt's own account of every installed package), and asks the real Telescope, Horizon and Pulse on Laravel 11, 12 and 13. It runs PHP-FPM both ways: Ubuntu's own, and Ondřej Surý's from his own source, as a Forge server has it.
- Tried first as four betas on a Forge server on DigitalOcean and two apps on Laravel Cloud, and held against the server's own tools there. `tests/RealServer/server-says.sh` asks them on a server where the tests can't run.
- Needs a SkyLock from December 4, 2026 to be shown. An older one takes the report and ignores what's new, and isn't sent the package list.

## 0.6.3

Laravel 11 is supported again, so an app still on it can be watched while it's upgraded.

- **Laravel 11, 12 and 13.** 0.1.0 left Laravel 11 out. Its security support ended on March 12, 2026, every 11.x release has open security advisories with no fix in 11.x, and Composer won't choose one for a fresh install. But an app already on Laravel 11 can still add the reporter, because Composer keeps the Laravel version the app has already locked. Those apps are the ones SkyLock most needs to see, and it flags Laravel 11 as past its security support. The reporter needed no code changes for 11: it already checks that Laravel has `schedule:pause` before it reads it, and Laravel 11 doesn't.
- CI tests Laravel 11 on PHP 8.2 to 8.4, the versions Laravel 11 supports, with Composer's advisory block turned off for that job only.

## 0.6.2

The security updates a server is waiting for are only ones for packages it has installed.

- **Counted from apt's own lists, not Ubuntu's login message.** Ubuntu's count imagines `apt full-upgrade` and counts every package it would take from the security pocket, new packages included. A library that an upgrade from `-updates` newly needs, and that's also in the security pocket, is a "security update" though nothing installed is missing a fix. Unattended upgrades only upgrade what's installed, so they never clear it. In November 2026 that kept a P2 open on one of our own servers for five days: Ubuntu said 2, and both were libraries nothing had installed. The reporter now counts installed packages with a newer version in the release's security pocket, from `/var/lib/dpkg/status` and `/var/lib/apt/lists`. A package that's held back, or comes from another source, still counts while Ubuntu has a newer security version of it.
- **Versions are ordered as dpkg orders them.** CI holds the order and the count against apt itself on Ubuntu 22.04 and 24.04, over every package the archive has more than one version of.
- **Still only a number leaves the server.** The lists are read a few megabytes at a time, at most once an hour (and after a deploy or a change to the server's packages): under a tenth of a second and about 17 MB on Ubuntu 24.04. Where apt keeps its lists compressed, as Docker's Ubuntu images do, or they can't be read whole, Ubuntu's count is sent, as before. Debian is unchanged.

## 0.6.1

A minute report killed part-way, by a deploy or a restart, no longer stops the next four. Update from 0.6.0 before anything else.

- **The scheduler's lock on the minute report lasts a minute, not five.** A report a deploy or restart kills never gives its lock back. Before 0.6 a report took a second or two, so that was rare; from 0.6.0 it waits up to 39 seconds for the app's own second of the minute, so a deploy would often catch one waiting. The next four reports were then skipped, and SkyLock calls an app that has been silent for three minutes down. Now a killed report costs one minute's report. The five minutes were there so a report stuck on a check that never answers (a database that hangs) couldn't start another every minute; that can now happen once a minute instead of once every five, until the check answers.
- **The minute report is done by 54 seconds past the minute.** Each request after the health report waits only for the time left of the 15 seconds the report has from its second (10 at most), so one report never runs into the next.

## 0.6.0

The scheduler no longer waits on SkyLock, and a task event that doesn't get through is sent the next minute instead of being lost.

- **Task events are noted, then sent with the minute report.** A task's start, finish, failure or skip was a request to SkyLock from inside `schedule:run`, before and after every task, waited on: about a second each when SkyLock was busy, up to the three-second timeout, and lost when it didn't get through. That's how a quick restart of SkyLock could make a client's task look late. The reporter now adds a line to a file on the server (beside the one it already keeps, readable by the app's own user alone) and the scheduler carries on. The minute report sends what was noted, oldest first, in batches of up to 100, and what doesn't get through waits for the next report, for up to two days. Each event carries a random id so SkyLock records it once if a batch comes twice. What queued work did goes in the same batches, after the scheduler's.
- **Each app reports at its own second of the minute.** Every app's scheduler starts the minute report at the top of the minute, so SkyLock heard from all of them within the same few seconds, and on November 23, 2026 some reports didn't get through. The report now waits for a second between 5 and 39 past the minute, worked out from the token, before it sends anything. The scheduler runs it with `--spread`; `php artisan skylock:report` by hand sends straight away.
- **The minute report gives SkyLock ten seconds to answer.** Nothing waits on it. Task events still sent from the scheduler (see below) keep the three-second `timeout`.
- **Only while SkyLock takes batches.** SkyLock says so in its answer to every minute report; until it has, and if it ever stops, task events are sent from the scheduler as before. So is anything when the file can't be written.
- SkyLock takes batches from November 23, 2026.

## 0.5.3

Setting a token can no longer stop an app's artisan commands.

- **Booting opens no queue connection.** The reporter added its job-payload hook through the `Queue` facade. On Laravel 12, and on 13 before 13.30, the queue manager has no `createPayloadUsing()` of its own, so the call went on to the app's default connection and opened it while providers were still booting. Packages boot before the app's own providers, so on an app whose connection driver is registered in one of those providers' `boot()`, every artisan command failed with "No connector for [...]" once a token was set: `schedule:run`, `queue:work` and a deploy's `migrate` included. Seen on Laravel 13.4 with a custom `sqs-bulk` driver. The hook is now set on the queue base class directly, as Laravel 13.30 does itself, which needs no connection. Jobs carry the same tag as before.

## 0.5.2

Whether nginx was restarted, from the scheduler; and nothing is read from a web request any more.

- **Is the installed nginx the one running?** An upgraded nginx keeps running the old version until it's restarted (a reload doesn't load it), so "1.31.9 is installed" didn't tell SkyLock a server was safe, and it waited a day before closing a finding. The scheduler now says, from two file times: nginx writes its process id file (`/run/nginx.pid`) when it starts, and an upgrade puts a new program at `/usr/sbin/nginx`. Started since: it's the installed one. Started before: it still waits on its restart. One yes or no (`installed.nginx.running`), no file read, no command, no visitor. Measured on a real upgrade from Ubuntu's 1.24.0 to nginx.org's 1.31.9: right after the upgrade, after a reload, and after a restart.
- **A restart is reported within a minute.** What the app runs on is read again when nginx's process id file changes, as it already is after a deploy or a change to the server's packages. That's one more file time looked at each minute.
- **Nothing is read from a web request.** 0.5.0 read which web server handed PHP the request (`SERVER_SOFTWARE`), the only thing the package ever read from one. The scheduler now knows more, sooner, so that's gone, with the `webServer` it sent. The web note is back to what it was before 0.5.0: the PHP version and SAPI. A test holds that no request value is read anywhere in the package.
- **A note of which PHP served a request isn't sent once the server's packages have changed since.** After an upgrade it described the PHP from before, and kept a fixed PHP looking unfixed until the next sampled request.
- SkyLock reads `running` from November 19, 2026; an older SkyLock ignores it.

## 0.5.1

Which nginx is installed no longer waits for a visitor.

- **The installed nginx, from the scheduler.** 0.5.0 learned which nginx a server runs from web requests alone, one in 500, so a site with a few visitors a week could take days to say, and the first report after a deploy never could. The scheduler now reads it from the package manager's own list (`/var/lib/dpkg/status`, on Debian and Ubuntu): nginx's version and who packaged it (`nginx-org`, `ondrej`, `ubuntu`, `debian` or `other`). No visitor needed, and nothing added to any web request. Only nginx's entry is looked at, and only when it's fully installed; no other package's name or version leaves the server, and a test with a client's own package in the list holds that.
- **Read again when the server's packages change.** What the app runs on was read at most hourly and after a deploy. It's now also read straight after the package list changes, so an upgrade (and the security updates it clears) reaches SkyLock within a minute instead of within the hour.
- **Who packaged it decides how it's judged.** Ubuntu's and Debian's own nginx carry fixes their version number doesn't show; nginx.org's and Ondřej Surý's are the upstream release. SkyLock guessed this from the version; now it's told.
- **The web note says which nginx is serving, and only when it can.** It's what tells an upgraded nginx from one still waiting on its restart. About one web request in 50 writes it now (it was 500), still after the response, still one cache write and nothing read. A note written before the server's packages last changed isn't sent: it can't say what's serving since.
- SkyLock reads `installed` from November 19, 2026; an older SkyLock ignores it.

## 0.5.0

What serves the app, and where its data lives, so SkyLock can tell when the web server, the database or Redis is missing security fixes. Forge's "Nginx to Root" advisory (November 18, 2026) found servers on nginx 1.28.1 while SkyLock, which never heard about nginx, called them healthy.

- **The web server.** The reporter notes the web server that hands PHP its requests, alongside the web PHP it already noted: `nginx`, `apache`, `caddy`, `litespeed` or `openresty`, its version, and `ubuntu` or `debian` when the distribution built it. It comes from what the web server tells PHP about itself (`SERVER_SOFTWARE`), which nginx fills in with its real version even when `server_tokens off` hides it from visitors, and behind Cloudflare. Nothing else from that value is kept, and nothing else is read from the request: a test holds that `request()->server()` is read in one place, and a request's headers, body, cookies and address nowhere.
- **Each server keeps its own note.** Servers behind one load balancer that share a cache used to overwrite each other's note of the web PHP, so SkyLock could hear a different version every hour. Notes are now kept per server (by the server key the reporter already sends) and last a week instead of a day, so a quiet app keeps its note between samples.
- **Where the database and Redis live.** A name from a fixed list, worked out on the server from their host: `local`, `private-network`, a provider (`aws-rds`, `neon`, `upstash`, `laravel-cloud`…) or `other`. The host never leaves the app. A managed database's version looks like any other while its provider patches it, so this is what tells SkyLock whose it is to update.
- **Who built the database.** PostgreSQL's version says who packaged it ("17.6 (Ubuntu 17.6-1.pgdg24.04+1)"); the reporter sends `pgdg`, `ubuntu` or `debian`, or nothing. A distribution's build carries fixes its version number doesn't show.
- SkyLock reads all of this from November 2026; an older SkyLock ignores it.

## 0.4.4

Security hardening. Upgrade to it.

- A scheduled task's label could carry part of its command. Without a `->description()`, the label was the command's first word, so `Schedule::exec('API_KEY=... ./bin/sync.sh')` sent `API_KEY=...`, a command with "artisan" anywhere in it (a URL, say) sent whatever followed that word, and a program run by its full path sent the path. Now the only thing taken from a command is one name: the artisan command (`backup:run`) or the program's file name (`sync.sh`), past any variables set in front of it, and only if it's made of letters, numbers and `. _ : -`. A command with no such name is labelled "Scheduled task". Descriptions are sent as before.
- If your schedule has a `Schedule::exec()` task with no description, check what its label was in SkyLock, and rotate anything it showed. Artisan commands, jobs and closures weren't affected. SkyLock stops keeping such labels at its end too, whatever version sends them.
- A task's key hasn't changed, so SkyLock keeps each task's history. Where a label changes, the schedule is sent once more.
- The reporter sends over https only. With `SKYLOCK_REPORTER_URL` set to an `http://` address, the token crossed the network unencrypted every minute; now nothing is sent, the log says why (once every ten minutes), and `skylock:test` says so. An app in the `local` or `testing` environment may still use `http://`, for a SkyLock on a developer's machine.
- It never follows a redirect. A report goes to the address it was given or nowhere.
- `storage/framework/cache/skylock-reporter.json` is written readable by the app's own user alone (mode 0600), and the note it keeps of a revoked token is no longer the token's plain SHA-256, which is how SkyLock knows the token. Neither let anyone report as the app; the file says what the server runs on, which is nobody else's to read on a shared machine. If the scheduler and the queue workers run as different users, a worker can no longer read that the token was revoked, and keeps its notes in the cache until they expire, as it does when SkyLock is unreachable.
- Results from spatie/laravel-health are sent only with one of its five statuses; a result with any other is left out. The web PHP's version and SAPI, which pass through the app's cache, are checked before they're sent. SkyLock already refused anything else; now it doesn't leave the app.
- Tests hold the package's promises against every file in it: no command run and no code evaluated anywhere, one class that talks to SkyLock and nothing that talks to anything else, one file written, no exception text read. And every field of every payload is on a list a test checks, so sending something new is a deliberate change.

## 0.4.3

- Skipped tasks are reported, with why. Laravel's scheduler skips a task that's due when its own condition says not to run (`when()`, `skip()`, `between()` and the like), when an earlier run still holds its `withoutOverlapping()` lock (which Laravel checks as a `skip()`), or when the schedule is paused, and says only that it skipped it, the same way for all three. SkyLock heard nothing, so a task meant for the first Sunday of each month (a weekly cron and a `when()`) looked late on every other Sunday. Now the reporter asks what Laravel asked, in the same order, and sends `condition`, `overlapping` or `paused`.
- SkyLock counts only `condition` as on time. A held lock or a paused schedule still makes the task late, as before, and the outage now says which.
- A skip the reporter can't explain (the cache can't be read) isn't sent, so the task goes late as it always did. A task that repeats within the minute has its skips sent once a minute, and again when the reason changes. The reporter's own report is never reported.
- Tasks limited to other environments (`->environments('production')`) are left out of the schedule a reporter sends: they never run in its environment, so SkyLock expected them there forever.
- The reporter stops when SkyLock revokes its token. When an application is retired in SkyLock, or its client offboarded, SkyLock answers `410 Gone` with `"revoked": true`; the reporter then sends nothing (its health checks don't run, task events and queued work aren't sent or kept), logs a warning once, and checks once a day whether it's been restored. A new token, or `skylock:test`, resumes it at once. A `410` without `revoked`, a `401` or an outage changes nothing. Before, it tried again every minute, forever.
- SkyLock takes skips from November 8, 2026, and answers revoked tokens `410` from November 10, 2026.

## 0.4.2

- A pending restart now says since when and what it's for. On Debian and Ubuntu, the reporter sends when the restart flag was last written (each install that needs a restart writes it again, so it's "at least since") and whether a new kernel is among the packages waiting on it: one boolean, never the package names. SkyLock dates the restart from the server instead of from when it first heard, and says when it's a kernel update.
- When the reporter can't look for the restart flag (open_basedir hides `/var/run`), it sends null, not "no restart needed", so it can never close a finding it couldn't check.
- On Ubuntu, the running kernel's build and flavour (`5.15.0-125.135`, `generic`), from `/proc/version_signature`, the line Ubuntu writes for exactly this. SkyLock looks up what that build is missing compared with the newest one Ubuntu has published, and ranks it like any package's vulnerabilities. A custom kernel, or one it can't read, is sent as null.
- Still never runs a command: all of it comes from plain files (`/var/run/reboot-required`, `/var/run/reboot-required.pkgs`, `/proc/version_signature`).

## 0.4.1

- Queue workers no longer wait on SkyLock. In 0.4.0 the worker that ran a scheduled task's job told SkyLock how it went before taking its next job, so every run of a frequent task gained a few hundred milliseconds, counted as the job's own time in Nightwatch and the like, and up to the three-second timeout when SkyLock was slow. Now the worker notes it in the app's cache and the next minute report sends it, within a minute. SkyLock judges a task late by when it next starts, which the scheduler still sends as it happens, so nothing it decides changes.
- While SkyLock can't be reached, those notes wait for the next report that gets through, for up to two days (the newest 500).
- A cache store without locks can't share the notes safely, so there the worker still sends straight away.
- The minute report reads the cache once more, to look for what the workers noted.
- Nothing changes for SkyLock: it receives the same events.

## 0.4.0

- Queued jobs report how a scheduled task's work really went. Before, a task like `Schedule::job(new NightlySync)` was reported finished as soon as its job was queued, so a job that failed or was killed on the queue worker every night still looked fine in SkyLock. Now every job queued while a scheduled task runs carries the task's key, and so does every job those jobs queue in turn. A task whose run queued exactly one job is reported finished when that job finishes, with its running time. Any job in the task's work that fails for good, or is killed for running too long, reports the task failed, once per run.
- Other tasks are reported as before. Jobs queued outside a scheduled task carry nothing.
- The scheduler and the queue workers note each run's progress in the app's cache, so they need the same cache store.
- Nothing changes for SkyLock: it receives the same three events.

## 0.3.4

- `skylock:test` and the README send people to the application's Settings tab for the token (it moved there from the Status tab), and say an Owner or Admin creates it.

## 0.3.3

- Quiet in Laravel Nightwatch. Nightwatch recorded every minute's report in full (the scheduled task, its own process, the request to SkyLock, five cache calls and three to eleven queries), 11 to 19 events a minute, or 475,000 to 820,000 a month for an app nobody uses. Now it records one report in a hundred, in `schedule:run` and in the report's own process; a report it skips is skipped whole, and one that throws is always recorded. `SKYLOCK_REPORTER_NIGHTWATCH_SAMPLE_RATE` changes the share.
- Task events and the web PHP note are kept off the app's own tasks and requests in Nightwatch.
- Each report does less: the schedule's hash and what the app runs on are kept in a file in `storage/framework/cache` instead of the app's cache (two fewer cache reads a minute, and two fewer queries where the cache is the database); the cache check writes a value only that run knows and reads it back, without deleting it; and failed jobs are counted without first asking whether their table exists.
- What the app runs on is read again on a server's first report after upgrading, and the schedule sent once, since neither is in the file yet.
- Nothing changes for SkyLock: it receives the same reports.

## 0.3.2

- Whether an error monitor is configured is sent with every minute report, not only with what the app runs on, so a deploy that adds Nightwatch, Sentry or the like shows in SkyLock within a minute instead of up to an hour.
- What the app runs on is read again after every deploy (a new commit, deploy id, dependencies or cached config), not only once an hour.
- The minute report says when what the app runs on was last read, so SkyLock can say how fresh it is.
- When someone asks SkyLock to check again, SkyLock asks in its reply to the next minute report, and the reporter reads what the app runs on afresh and sends it. Older SkyLocks never ask.

## 0.3.1

- A task that repeats within the minute (`everyFifteenSeconds()` and the like) is reported for its first run each minute, every failure, and the first success after one, instead of every run. SkyLock judges lateness by the minute, so the other runs told it nothing; a 15-second task sent 11,520 requests a day and now sends about 2,880.
- Task events are sent from inside the scheduler, before and after each task, and each could wait three seconds for an unreachable SkyLock. Now, after one doesn't get through, tasks that run again within two minutes skip SkyLock for a minute; their next run reports them, well inside SkyLock's five minutes' grace. Failures, and tasks that run less often, are always sent, because missing them would leave SkyLock wrong until their next run.
- Nothing changes for SkyLock: it receives the same events, fewer of them.

## 0.3.0

- What the app runs on, sent when it changes: the operating system and, on Debian and Ubuntu, waiting security updates, a pending restart, automatic updates and Ubuntu Pro; the PHP running the scheduler and the PHP serving web requests; Laravel, the default database and Redis or Valkey; the deployed commit; the hosting; a server key (a hash, never the machine id); and whether an error monitor is configured. SkyLock uses it for BA-RUN-001, BA-RUN-002 and BA-MON-001. Older SkyLocks never ask for it.
- About one web request in 500 notes which PHP served it, after the response has gone, with one cache write. `SKYLOCK_REPORTER_WEB_RUNTIME=false` turns it off. It never runs commands.
- `skylock:test` shows the stack it would send, and sends it.

## 0.2.0

- The minute report also says whether debug mode is on and whether the app thinks it's running in production: two booleans from `APP_DEBUG` and `APP_ENV`, never their values. SkyLock uses them for BA-SUR-003 (debug mode is off in production). SkyLock 0.1 reporters keep working; their apps show this as not measured.

## 0.1.0

The first release.

- A health report every minute: database, cache, queue size, oldest waiting job (database queues), failed jobs in the last hour, disk used, and spatie/laravel-health results when it's installed.
- Scheduled tasks are read from the app's schedule and sent when they change. Each start, finish and failure is reported with its duration.
- `skylock:test`, `skylock:sync-schedule` and `skylock:report` commands.
- Laravel 12 and 13 on PHP 8.2 and later. Laravel 11 is end of life and every release has open security advisories, so it isn't supported.
