#!/usr/bin/env bash
# What SkyLock doesn't ask a server yet. server-says.sh holds what SkyLock
# shows against the server's own tools; this asks about the rest, to find what
# the reporter should learn next.
#
# As the app's user, which is as much as the reporter can ever see:
#   ssh forge@<server> 'bash -s' < tests/RealServer/server-unasked.sh
# With the answers only root has (sudo asks for its password once):
#   ssh -t forge@<server> "$(cat tests/RealServer/server-unasked.sh)"
#
# Every answer ends with how it was got, which says who could send it:
#   [file]  a plain file the app's user can read: the reporter could
#   [app]   PHP, or a connection the app already has: the reporter could ask
#   [tool]  a command, run as the app's user: the reporter never runs one
#   [root]  only root can say
#
# It changes nothing. Besides reading, it:
#   - boots each Laravel app once, as artisan would, and runs a few selects;
#   - asks Composer for the advisories against each deployed lockfile;
#   - requests ten addresses from each site, over loopback;
#   - asks sshd, Redis and memcached one question each, over loopback;
#   - fetches each package source's release file;
#   - asks apt why, for a source apt has stopped refreshing: apt refreshes that
#     one source in a folder of its own under /tmp, which is removed again.
# Asked as root, it puts every question for root first and then gives root up,
# before Composer or the app runs: neither should run where sudo still answers.
# (Composer forgets sudo's password itself each time it runs.) Each question to
# root leaves a line in the server's own sudo log.
#
# It prints names (sites, units, programs, package sources) and never a
# secret, an address, a person's name or a file's contents. Read it before
# you share it.
set -u
export LC_ALL=C

me="$(id -un)"
if [ "$(id -u)" = 0 ]; then echo "Run this as the app's user, not as root: it boots each app, and root would leave files behind that the app can't write."; exit 1; fi
now="$(date +%s)"
say() { printf '%s\n' "$*"; }
fact() { printf '  %s: %s  [%s]\n' "$2" "$3" "$1"; }
hidden() { printf '  %s: only root can say\n' "$1"; }
yn() { if "$@" >/dev/null 2>&1; then echo yes; else echo no; fi; }
day() { date -u -d "@$1" '+%Y-%m-%d' 2>/dev/null || echo unknown; }
ago() { local s=$(( now - $1 )); if [ "$s" -ge 172800 ]; then echo "$(( s / 86400 )) days"; elif [ "$s" -ge 7200 ]; then echo "$(( s / 3600 )) hours"; else echo "$(( s / 60 )) minutes"; fi; }
changed() { stat -L -c %Y "$1" 2>/dev/null; }
field() { awk -F': ' -v key="$1" '$1 == key { print $2; exit }' | tr -d '\r'; }
join() { if [ "${1:-,}" = ' ' ]; then paste -sd' ' -; else paste -sd"${1:-,}" - | sed "s/${1:-,}/${1:-,} /g"; fi; }
some() { grep . || echo "${1:-none}"; }

ROOT=no
# What only root can read is read once, first (ask_root, below), and kept here: a file's text, or how many of its
# lines match. Nothing asks sudo after that.
declare -A R_HAS R_TEXT R_COUNT
R_SSHD=""; R_ROOTKEYS=""; R_NOPASSWD=""; R_JAILS=""; R_BANNED=""; R_LISTENERS=""; R_ROOTCRON=""; R_SUPERVISOR=""; R_KILLED=""; R_LIBS=""; R_NEEDRESTART=""; R_DOCKER=""
root_reads() {  # a file this user can't read: its text, or only what a sed leaves of it
  [ -r "$1" ] && return 0
  sudo -n test -e "$1" 2>/dev/null || return 0
  if [ -n "${2:-}" ]; then R_TEXT[$1]="$(sudo -n sed -E "$2" "$1" 2>/dev/null)"; else R_TEXT[$1]="$(sudo -n cat "$1" 2>/dev/null)"; fi
  R_HAS[$1]=1
}
root_counts() {  # a log this user can't read: how many of its lines match
  [ -r "$1" ] && return 0
  sudo -n test -e "$1" 2>/dev/null || return 0
  R_COUNT[$1]="$(sudo -n grep -cE "$2" "$1" 2>/dev/null)"; R_HAS[$1]=1
}
# Who can read a file (file, root or none), its contents from whoever could, and how many of its lines match.
how_of() { if [ -r "$1" ]; then echo file; elif [ -n "${R_HAS[$1]:-}" ]; then echo root; else echo none; fi; }
slurp() { local file; for file in "$@"; do if [ -r "$file" ]; then cat "$file"; elif [ -n "${R_HAS[$file]:-}" ]; then printf '%s\n' "${R_TEXT[$file]:-}"; fi; done; }
count_in() { if [ -r "$1" ]; then grep -cE "$2" "$1"; else echo "${R_COUNT[$1]:-0}"; fi; }
AUTH_LOG=/var/log/auth.log; AUTH_FAILS='Failed password|Invalid user|Connection closed by (authenticating|invalid) user'
UPGRADES_LOG=/var/log/unattended-upgrades/unattended-upgrades.log; UPGRADES_TROUBLE=' (ERROR|WARNING) '
FPM_FULL='reached pm\.max_children'
keys() { grep -cvE '^[[:space:]]*(#|$)'; }
oom_kills() { awk '$1 == "oom_kill" { print $2; found = 1 } END { if (!found) print "unknown" }' /proc/vmstat 2>/dev/null; }
# Who can read a file, by its mode: never the owner's name.
readers() { case "$(stat -L -c %a "$1" 2>/dev/null)" in '') echo "can't be seen" ;; *[4567]) echo 'every user on the server' ;; *[4567]?) echo 'its owner and group' ;; *) echo 'its owner only' ;; esac; }

# Addresses in, words out: any, loopback, private or public. Never the address.
AWK_SCOPE='function scope(at) { sub(/%.*/, "", at); gsub(/[][]/, "", at); sub(/^::ffff:/, "", at); sub(/^-/, "", at)
  if (at == "*" || at == "0.0.0.0" || at == "::" || at == "") return "any"
  if (at ~ /^127\./ || at == "::1" || at == "localhost") return "loopback"
  if (at ~ /^10\./ || at ~ /^192\.168\./ || at ~ /^169\.254\./ || at ~ /^172\.(1[6-9]|2[0-9]|3[01])\./ || at ~ /^100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\./ || at ~ /^f[cd]/ || at ~ /^fe[89ab]/) return "private"
  return "public" }'
scopes() { tr ", '\"" '\n\n\n\n' | awk "$AWK_SCOPE"' NF { print scope($1) }' | sort -u | join; }
listening() { ss -H -"$1"ln 2>/dev/null | awk "$AWK_SCOPE"' { at = $4; port = at; sub(/.*:/, "", port); sub(/:[0-9*]+$/, "", at); print port, scope(at) }' | sort -u | sort -k1,1n -k2,2; }
# One question to a port on this server, and the first lines of its answer.
ask_port() (
  port="$1"; lines="${3:-1}"
  { exec 9<>"/dev/tcp/127.0.0.1/$port"; } 2>/dev/null || exit 1
  printf '%b' "$2" >&9
  while [ "$lines" -gt 0 ] && IFS= read -r -t 2 reply <&9; do printf '%s\n' "${reply%$'\r'}"; lines=$(( lines - 1 )); done
)

# One search over the maps of every process that isn't the kernel's own; "$@" is who asks (nobody, or sudo).
old_libraries() {
  local maps=() dir seen
  for dir in /proc/[0-9]*; do [ -n "$(tr -d '\0' < "$dir/cmdline" 2>/dev/null | head -c 1)" ] && maps+=("$dir/maps"); done
  seen="$("$@" grep -c '' "${maps[@]}" 2>/dev/null | wc -l)"
  "$@" grep -HE '\.so[^ ]* \(deleted\)$' "${maps[@]}" 2>/dev/null | awk '
    { id = $1; sub(/^\/proc\//, "", id); sub(/\/.*/, "", id); lib = $(NF - 1); sub(/.*\//, "", lib)
      if (!((id, lib) in had)) { had[id, lib] = 1; libs[id] = libs[id] (libs[id] ? "," : "") lib } }
    END { for (id in libs) print id, libs[id] }' | while read -r id libs; do
    echo "$(cat "/proc/$id/comm" 2>/dev/null || echo 'a program that has gone') still has $libs"
  done | sort | uniq -c | awk '{ count = $1; $1 = ""; print count " x" $0 }'
  echo "looked into $seen of ${#maps[@]} processes"
}

# What a booted app answers: "how|question|answer" lines. Yes, no, a count, or a word from a fixed list; never a value.
read -r -d '' ASK_APP <<'PHP'
error_reporting(0);
$dir = $argv[1];
$say = function (string $label, $value, string $how = 'app'): void {
    echo $how, '|', $label, '|', is_bool($value) ? ($value ? 'yes' : 'no') : ($value ?? 'unknown'), "\n";
};
$word = fn ($value, array $known) => in_array($value, $known, true) ? $value : ($value === null || $value === '' ? 'unset' : 'other');
$kind = fn (Throwable $e) => (new ReflectionClass($e))->getShortName();
try {
    require $dir.'/vendor/autoload.php';
    $app = require $dir.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
} catch (Throwable $e) {
    $say("the app wouldn't boot", $kind($e));
    exit(0);
}
$c = fn (string $key) => config($key);
$say('its address is https', str_starts_with((string) $c('app.url'), 'https://'));
$say('session cookie marked secure', $c('session.secure') === null ? 'unset (it follows each request)' : (bool) $c('session.secure'));
$say('session cookie same-site', $word($c('session.same_site'), ['lax', 'strict', 'none']));
$say('sessions last (minutes)', (int) $c('session.lifetime'));
$say('mail goes out by', $word($c('mail.default'), ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun', 'sendmail', 'log', 'array', 'failover', 'roundrobin']));
$channel = (string) $c('logging.default');
$say('logs go to', $word($channel, ['stack', 'single', 'daily', 'stderr', 'syslog', 'errorlog', 'papertrail', 'slack', 'null', 'nightwatch']).', from level '.$word($c("logging.channels.$channel.level") ?? $c('logging.channels.single.level'), ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency']));
$say('files are kept on', $word($c('filesystems.default'), ['local', 'public', 's3', 'r2', 'spaces', 'gcs', 'ftp', 'sftp']));
$say('passwords hashed with', $word($c('hashing.driver'), ['bcrypt', 'argon', 'argon2id']).($c('hashing.driver') === 'bcrypt' ? ', '.(int) $c('hashing.bcrypt.rounds').' rounds' : ''));

$uses = array_filter([$c('cache.stores.'.$c('cache.default').'.driver'), $c('session.driver'), $c('queue.connections.'.$c('queue.default').'.driver'), $c('broadcasting.default')], fn ($driver) => $driver === 'redis');
if ($uses !== []) {
    $redis = (array) $c('database.redis.default');
    $say('the app gives Redis a password', (string) ($redis['password'] ?? '') !== '');
    $say('the app talks to Redis over TLS', in_array($redis['scheme'] ?? 'tcp', ['tls', 'rediss'], true) || str_starts_with((string) ($redis['url'] ?? ''), 'rediss://'));
}

$name = (string) $c('database.default');
$connection = (array) $c("database.connections.$name");
$say('database account is', $word($connection['username'] ?? null, ['root', 'postgres', 'forge', 'admin', 'sa']).' (the word, when it is a usual one)');
$say('database password is empty', (string) ($connection['password'] ?? '') === '');
try {
    $db = Illuminate\Support\Facades\DB::connection();
    $one = fn (string $sql) => array_values((array) $db->selectOne($sql))[0] ?? null;
    $where = fn ($at) => match (true) {
        in_array($at, ['*', '0.0.0.0', '::'], true) => 'every address',
        in_array($at, ['localhost', '127.0.0.1', '::1', ''], true) => 'this server only',
        default => 'named addresses',
    };
    $driver = $db->getDriverName();
    if ($driver === 'pgsql') {
        $role = $db->selectOne('select rolsuper, rolcreatedb, rolcreaterole from pg_roles where rolname = current_user');
        $say("the app's database role is a superuser", (bool) $role->rolsuper);
        $say("the app's database role can create databases or roles", $role->rolcreatedb || $role->rolcreaterole);
        $say('roles that can sign in to PostgreSQL', (int) $one('select count(*) from pg_roles where rolcanlogin').', superusers among them '.(int) $one('select count(*) from pg_roles where rolcanlogin and rolsuper'));
        $say("the app's database connection is encrypted", (bool) $one('select ssl from pg_stat_ssl where pid = pg_backend_pid()'));
        $say('PostgreSQL keeps passwords as', $word($one('show password_encryption'), ['scram-sha-256', 'md5']));
        $say('PostgreSQL listens on (its own answer)', $where((string) $one('show listen_addresses')));
        $say('databases on it', (int) $one('select count(*) from pg_database where not datistemplate'));
        $say("the app's database, in MB", (int) round($one('select pg_database_size(current_database())') / 1048576));
        $say('PostgreSQL keeps its write-ahead log for recovery to a point in time (archive_mode)', $word($one('show archive_mode'), ['on', 'off', 'always']));
    } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
        $rights = array_map(fn ($row) => array_values((array) $row)[0], $db->select("select PRIVILEGE_TYPE from information_schema.user_privileges where replace(GRANTEE, '''', '') = current_user()"));
        $say("the app's database account has rights over the whole server", array_diff($rights, ['USAGE']) !== []);
        $say('among them SUPER, FILE, CREATE USER or SHUTDOWN', array_intersect($rights, ['SUPER', 'FILE', 'CREATE USER', 'SHUTDOWN']) !== []);
        $say("the app's database connection is encrypted", (string) (array_values((array) $db->selectOne("show session status like 'Ssl_cipher'"))[1] ?? '') !== '');
        $say('MySQL listens on (its own answer)', $where((string) $one('select @@bind_address')));
        $say('MySQL keeps a binary log for recovery to a point in time', (bool) $one('select @@log_bin'));
        $say('MySQL lets a client load local files (local_infile)', (bool) $one('select @@local_infile'));
        $say('databases the app can see', (int) $one('select count(*) from information_schema.schemata'));
        $say("the app's database, in MB", (int) round($one('select coalesce(sum(data_length + index_length), 0) from information_schema.tables where table_schema = database()') / 1048576));
    } else {
        $say('database', $word($driver, ['sqlite', 'sqlsrv']));
    }
    $schema = $db->getSchemaBuilder();
    $failed = (string) ($c('queue.failed.table') ?: 'failed_jobs');
    if ($schema->hasTable($failed)) {
        $oldest = $db->table($failed)->min('failed_at');
        $say('failed jobs kept', $db->table($failed)->count().($oldest ? ', the oldest from '.substr((string) $oldest, 0, 10) : ''));
    }
    $migrator = app('migrator');
    $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));
    $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
    $say('migrations not yet run', count(array_diff(array_keys($files), $ran)));
} catch (Throwable $e) {
    $say("couldn't ask the database", $kind($e));
}
try {
    $backup = class_exists(Spatie\Backup\BackupServiceProvider::class);
    $say('spatie/laravel-backup installed', $backup);
    if ($backup) {
        $disks = array_map(fn ($disk) => $word($c("filesystems.disks.$disk.driver"), ['local', 's3', 'sftp', 'ftp', 'gcs', 'dropbox']), (array) $c('backup.backup.destination.disks'));
        $say('its backups go to', $disks === [] ? 'nowhere' : implode(', ', $disks));
    }
    $tasks = array_map(fn ($event) => (string) $event->command, app(Illuminate\Console\Scheduling\Schedule::class)->events());
    $say('a backup is on the schedule (a task with "backup" in its command)', array_filter($tasks, fn ($task) => stripos($task, 'backup') !== false) !== []);
} catch (Throwable $e) {
    $say("couldn't ask about backups", $kind($e));
}
PHP

main() {
say "== 0. Who's asking"
say "  $(. /etc/os-release 2>/dev/null; echo "${PRETTY_NAME:-unknown}"), up since $(uptime -s 2>/dev/null || echo unknown) by its own clock"
say "  as $me, in the groups: $(id -Gn | tr ' ' '\n' | grep -xE 'sudo|adm|docker|www-data|systemd-journal' | join ' ')"
say "  asking as root too: $ROOT$([ "$ROOT" = yes ] && echo ' (root was asked first, then given up before anything of the app ran)')"
fact file "whose machine it is" "$(cat /sys/class/dmi/id/sys_vendor 2>/dev/null || echo unknown)"
fact file "other users' processes are hidden from this one" "$(yn grep -qE 'hidepid=(1|2|invisible|noaccess)' /proc/mounts)"

say
say "== 1. Signing in over SSH (SkyLock today: blind)"
SSHD_FILES=(); unreadable=0
while IFS= read -r file; do
  if [ -r "$file" ]; then SSHD_FILES+=("$file"); else unreadable=$(( unreadable + 1 )); fi
done < <({
  # The order sshd reads them when its Include comes first, as Ubuntu ships it. The first answer wins.
  grep -iE '^[[:space:]]*include[[:space:]]' /etc/ssh/sshd_config 2>/dev/null | while read -r _ globs; do
    for glob in $globs; do case "$glob" in (/*) ls -1 $glob 2>/dev/null ;; (*) ls -1 /etc/ssh/$glob 2>/dev/null ;; esac; done
  done
  echo /etc/ssh/sshd_config
})
sshd_reads() {
  local file value
  for file in "${SSHD_FILES[@]}"; do
    value="$(awk -v key="$1" 'tolower($1) == "match" { exit } tolower($1) == key { print tolower($2); exit }' "$file")"
    if [ -n "$value" ]; then echo "$value"; return; fi
  done
  echo "$2"
}
blind="$([ "${#SSHD_FILES[@]}" -eq 0 ] && echo "can't tell: this user can read none of them")"
fact file "PasswordAuthentication, as far as its config files say" "${blind:-$(sshd_reads passwordauthentication "not set (sshd's own default is yes)")}"
fact file "PermitRootLogin, as far as its config files say" "${blind:-$(sshd_reads permitrootlogin 'not set (the default is keys only)')}"
fact file "sshd config files this user can't read" "$unreadable of $(( ${#SSHD_FILES[@]} + unreadable ))$([ "$unreadable" -gt 0 ] && [ -z "$blind" ] && echo ', so the two answers above may be wrong')"
offered="$(timeout 10 ssh -n -o BatchMode=yes -o PreferredAuthentications=none -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR -o ConnectTimeout=5 -p "$(sshd_reads port 22)" "$me@127.0.0.1" true 2>&1 | sed -n 's/.*Permission denied (\([a-z,-]*\)).*/\1/p' | head -1)"
fact tool "ways of signing in sshd offers $me (asked over loopback, as a check from outside could)" "${offered:-couldn\'t ask}"
if [ "$ROOT" = yes ]; then
  effective="$R_SSHD"
  for key in passwordauthentication permitrootlogin kbdinteractiveauthentication maxauthtries; do
    fact root "sshd's own answer for $key" "$(awk -v key="$key" '$1 == key { print $2; exit }' <<<"$effective")"
  done
  fact root "sshd limits who may sign in (AllowUsers or AllowGroups)" "$(yn grep -qE '^(allowusers|allowgroups) ' <<<"$effective")"
else
  hidden "sshd's own answer (sshd -T) on passwords and root"
fi
if [ -r "$HOME/.ssh/authorized_keys" ]; then
  fact file "keys that can sign in as $me" "$(keys < "$HOME/.ssh/authorized_keys"), by kind: $(grep -vE '^[[:space:]]*(#|$)' "$HOME/.ssh/authorized_keys" | grep -oE '(^|[[:space:]])(ssh-[a-z0-9]+|ecdsa-[a-z0-9-]+|sk-[a-z0-9@.-]+)[[:space:]]' | tr -d ' \t' | sort | uniq -c | awk '{ printf "%s%s x%s", sep, $2, $1; sep = ", " }' | some)"
fi
if [ "$ROOT" = yes ]; then fact root "keys that can sign in as root" "$R_ROOTKEYS"; else hidden "keys that can sign in as root"; fi
fact file "accounts with a shell" "$(awk -F: '$7 !~ /(nologin|false|sync|shutdown|halt)$/ { all++; if ($3 >= 1000 && $3 < 65000) people++ } END { print all + 0 ", besides the system'"'"'s own " people + 0 }' /etc/passwd)"
fact file "accounts in the sudo group" "$(awk -F: '$1 == "sudo" { print ($4 == "" ? 0 : split($4, members, ",")) }' /etc/group)"
if [ "$ROOT" = yes ]; then fact root "sudo rules that ask for no password" "$R_NOPASSWD"; else hidden "sudo rules that ask for no password"; fi
if [ -d /etc/fail2ban ]; then
  fact file "fail2ban" "installed, $(pgrep -x fail2ban-server >/dev/null 2>&1 && echo running || echo 'not running'); set to start with the server: $(yn test -e /etc/systemd/system/multi-user.target.wants/fail2ban.service)"
  if [ "$ROOT" = yes ]; then
    fact root "fail2ban's jails" "${R_JAILS:-none}"
    fact root "addresses fail2ban shuts out now" "${R_BANNED:-0}"
  else
    hidden "fail2ban's jails, and how many addresses it shuts out"
  fi
else
  fact file "fail2ban" "not installed"
fi
fact tool "sign-ins in the last 30 days (wtmp)" "$(last -w -s -30days 2>/dev/null | awk 'NF >= 3 && $1 != "reboot" && $1 != "wtmp" && $1 != "wtmpdb" { n++; who[$1] = 1; from[$3] = 1 } END { for (w in who) users++; for (f in from) places++; print n + 0 ", by " users + 0 " account(s), from " places + 0 " place(s)" }')"
if [ -e "$AUTH_LOG" ]; then
  how="$(how_of "$AUTH_LOG")"
  if [ "$how" = none ]; then hidden "failed sign-in attempts (auth.log)"; else fact "$how" "failed sign-in attempts in auth.log since it was last rotated" "$(count_in "$AUTH_LOG" "$AUTH_FAILS")"; fi
fi

say
say "== 2. What can reach it (SkyLock today: listening TCP ports, ufw on or off; blind to ufw's rules, UDP and a firewall in front)"
ufw="$(grep -m1 -o '^ENABLED=[a-z]*' /etc/ufw/ufw.conf 2>/dev/null | cut -d= -f2)"
fact file "ufw switched on" "${ufw:-not installed}"
fact file "ufw, when no rule matches, lets a newcomer in" "$(grep -m1 '^DEFAULT_INPUT_POLICY=' /etc/default/ufw 2>/dev/null | grep -q ACCEPT && echo yes || echo no)"
rules_how="$(how_of /etc/ufw/user.rules)"
RULES="$({ slurp /etc/ufw/user.rules; slurp /etc/ufw/user6.rules; } | awk '$1 == "###" && $2 == "tuple" { print $4, $5, $6, ($9 == "0.0.0.0/0" || $9 == "::/0" ? "anyone" : "named-addresses") }' | sort -u)"
if [ "$rules_how" = none ]; then
  hidden "ufw's rules (/etc/ufw/user.rules)"
else
  fact "$rules_how" "ufw's rules (what, protocol, port, from)" "$(say "$RULES" | sed -E 's/ (anyone|named-addresses)$/ from \1/; s/named-addresses/named addresses/' | join ';' | some)"
fi
beyond="$(listening t | awk '$2 == "any" || $2 == "public" { print $1 }' | sort -un)"
if [ "$ufw" = yes ] && [ "$rules_how" = none ]; then
  say "  TCP ports listening beyond this server: $(say "$beyond" | join | some); which of them ufw lets anyone reach: can't tell without its rules"
else
  for port in $beyond; do
    if [ "$ufw" != yes ]; then verdict="yes, ufw is off"
    else verdict="$(say "$RULES" | awk -v port="$port" '
      ($1 == "allow" || $1 == "limit") && ($2 == "tcp" || $2 == "any") {
        hit = ($3 == "any"); count = split($3, parts, ",")
        for (i = 1; i <= count; i++) { if (parts[i] == port) hit = 1; if (split(parts[i], ends, ":") == 2 && port + 0 >= ends[1] + 0 && port + 0 <= ends[2] + 0) hit = 1 }
        if (hit && $4 == "anyone") anyone = 1; else if (hit) named = 1
      }
      END { print (anyone ? "yes" : (named ? "only named addresses" : "no")) }')"
    fi
    fact "$([ "$rules_how" = root ] && echo root || echo file)" "TCP $port listens beyond this server; ufw lets anyone reach it" "$verdict"
  done
fi
fact file "UDP ports it listens on (port and where bound)" "$(listening u | join ';' | some)"
if [ "$ROOT" = yes ]; then
  fact root "which program listens on each TCP port" "$(say "$R_LISTENERS" | awk '{ port = $4; sub(/.*:/, "", port); name = "?"; if ($0 ~ /users:\(\("/) { name = $0; sub(/.*users:\(\("/, "", name); sub(/".*/, "", name) } print port, name }' | sort -u | sort -k1,1n | join ';')"
else
  hidden "which program listens on each port"
fi
say "  a firewall in front of the server (the provider's own): can't be seen from here, only from outside or from the provider"

say
say "== 3. Databases and caches on the server (SkyLock today: product, version, where they live; blind to who they let in)"
if listening t | grep -q '^6379 '; then
  case "$(ask_port 6379 'PING\r\n')" in +PONG*) open=yes ;; -NOAUTH*|-ERR*) open=no ;; *) open="couldn't ask" ;; esac
  fact app "Redis answers anyone on this server without a password" "$open"
  if [ "$open" = yes ]; then
    fact app "Redis protected mode (it turns other machines away while it has no password)" "$(ask_port 6379 'CONFIG GET protected-mode\r\n' 5 | sed -n 5p | grep -xE 'yes|no' || echo "couldn't ask")"
  fi
fi
for conf in /etc/redis/redis.conf /etc/valkey/valkey.conf; do
  how="$(how_of "$conf")"
  if [ "$how" = none ]; then [ "$ROOT" = no ] && [ -d "${conf%/*}" ] && hidden "Redis's own settings in $conf (where it listens, its password)"; continue; fi
  fact "$how" "Redis is told to listen on" "$(slurp "$conf" | awk '$1 == "bind" { $1 = ""; print }' | scopes)"
  fact "$how" "Redis has a password, or users of its own" "$(slurp "$conf" | grep -qE '^(requirepass|user|aclfile)[[:space:]]+[^[:space:]]' && echo yes || echo no)"
done
if [ -r /etc/memcached.conf ]; then
  fact file "memcached is told to listen on" "$(awk '$1 == "-l" { print $2; found = 1 } END { if (!found) print "*" }' /etc/memcached.conf | scopes)"
  fact file "memcached over UDP" "$(awk '$1 == "-U" { print ($2 == 0 ? "off" : "on"); found = 1 } END { if (!found) print "not set (off, since 1.5.6)" }' /etc/memcached.conf)"
  fact file "memcached asks who's there (SASL)" "$(yn grep -qE '^-S|^--enable-sasl' /etc/memcached.conf)"
  if listening t | grep -q '^11211 '; then fact app "memcached answers anyone on this server" "$(ask_port 11211 'version\r\n' | grep -q '^VERSION' && echo yes || echo no)"; fi
fi
for conf in /etc/postgresql/*/*/postgresql.conf; do
  [ -e "$conf" ] || continue
  cluster="${conf#/etc/postgresql/}"; cluster="${cluster%/postgresql.conf}"
  how="$(how_of "$conf")"
  if [ "$how" = none ]; then hidden "PostgreSQL $cluster's settings"; else
    setting() { slurp "$conf" "${conf%postgresql.conf}"conf.d/*.conf | sed -nE "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*'?([^'#]*)'?.*/\1/p" | tail -1 | sed 's/[[:space:]]*$//'; }
    listens="$(setting listen_addresses)"
    fact "$how" "PostgreSQL $cluster is told to listen on" "$([ -n "$listens" ] && scopes <<<"$listens" || echo 'loopback (not set)')"
    fact "$how" "PostgreSQL $cluster: ssl" "$(setting ssl | grep . || echo 'not set (off)')"
  fi
  hba="${conf%postgresql.conf}pg_hba.conf"; how="$(how_of "$hba")"
  if [ "$how" = none ]; then hidden "PostgreSQL $cluster: who pg_hba.conf lets try a sign-in"; else
    fact "$how" "PostgreSQL $cluster: rules that let any address try a sign-in" "$(slurp "$hba" | awk '$1 ~ /^host/ && ($4 == "all" || $4 == "0.0.0.0/0" || $4 == "::/0") { n++; by[$NF] = 1 } END { for (b in by) list = list (list ? ", " : "") b; print n + 0 (n ? ", by " list : "") }')"
    fact "$how" "PostgreSQL $cluster: rules over the network that ask for no password (trust)" "$(slurp "$hba" | awk '$1 ~ /^host/ && $NF == "trust" { n++ } END { print n + 0 }')"
  fi
done
if [ -x /usr/sbin/mysqld ] || [ -x /usr/sbin/mariadbd ]; then
  cnf="$(cat /etc/mysql/my.cnf /etc/mysql/conf.d/*.cnf /etc/mysql/mysql.conf.d/*.cnf /etc/mysql/mariadb.conf.d/*.cnf 2>/dev/null)"
  my() { sed -nE "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" <<<"$cnf" | tail -1; }
  listens="$(my 'bind[-_]address')"
  fact file "MySQL is told to listen on" "$([ -n "$listens" ] && scopes <<<"$listens" || echo 'any (not set)')"
  fact file "MySQL turns away connections that aren't encrypted" "$(my 'require[-_]secure[-_]transport' | grep . || echo 'not set (no)')"
fi

say
say "== 4. Certificates on the server (SkyLock today: only those on the addresses it checks from outside)"
# nginx's settings as it reads them: a file and every file that includes, four deep. Forge keeps a site's rules in several.
nginx_reads() {
  local file="$1" depth="${2:-0}" glob included
  cat "$file" 2>/dev/null
  [ "$depth" -lt 4 ] || return 0
  grep -oE '^[[:space:]]*include[[:space:]]+[^;]+' "$file" 2>/dev/null | awk '{ print $2 }' | while read -r glob; do
    case "$glob" in (/*) ;; (*) glob="/etc/nginx/$glob" ;; esac
    for included in $glob; do [ -f "$included" ] && nginx_reads "$included" $(( depth + 1 )); done
  done
}
NGINX_ALL="$(nginx_reads /etc/nginx/nginx.conf)"
nginx_says() { grep -oE "^[[:space:]]*$1[[:space:]]+[^;]+" <<<"$NGINX_ALL" | awk '{ print $2 }' | sort -u; }
while read -r certificate; do
  [ -n "$certificate" ] || continue
  if [ ! -r "$certificate" ]; then say "  a certificate this user can't read"; continue; fi
  ends="$(openssl x509 -in "$certificate" -noout -enddate 2>/dev/null | cut -d= -f2)"
  names="$(openssl x509 -in "$certificate" -noout -ext subjectAltName 2>/dev/null | grep -o 'DNS:[^,]*' | cut -d: -f2 | join ' ')"
  issuer="$(openssl x509 -in "$certificate" -noout -issuer 2>/dev/null | sed -nE 's/.*O ?= ?"?([^,"]+).*/\1/p')"
  fact file "certificate for ${names:-a name it doesn\'t say}" "$(( ($(date -d "$ends" +%s 2>/dev/null || echo "$now") - now) / 86400 )) days left, from ${issuer:-itself}"
done < <(nginx_says ssl_certificate)
total=0; everyone=0; mine=0
while read -r key; do
  [ -n "$key" ] || continue
  total=$(( total + 1 ))
  [ "$(readers "$key")" = 'every user on the server' ] && everyone=$(( everyone + 1 ))
  [ -r "$key" ] && mine=$(( mine + 1 ))
done < <(nginx_says ssl_certificate_key)
fact file "private keys nginx uses" "$total; every user on the server can read $everyone; this user can read $mine"

say
say "== 5. nginx and each site (SkyLock today: nginx's version; headers and HTTPS as a browser sees them)"
fact file "server_tokens (off hides nginx's version)" "$(grep -oE '^[[:space:]]*server_tokens[[:space:]]+[a-z]+' <<<"$NGINX_ALL" | awk '{ print $2 }' | sort -u | join | some 'not set (on)')"
tls_versions() { grep -oE '^[[:space:]]*ssl_protocols[^;]+' | awk '{ $1 = ""; print }' | tr ' ' '\n' | grep . | sort -u | join ' '; }
fact file "TLS versions nginx accepts where a site doesn't say" "$(cat /etc/nginx/nginx.conf /etc/nginx/conf.d/*.conf 2>/dev/null | tls_versions | some 'not set (1.2 and 1.3)')"
SITES=()
for conf in /etc/nginx/sites-enabled/*; do
  [ -r "$conf" ] || continue
  text="$(nginx_reads "$conf")"
  name="$(awk '$1 == "server_name" { for (i = 2; i <= NF; i++) { n = $i; sub(/;$/, "", n); if (n != "" && n != "_" && n !~ /^[*~]/) { print n; exit } } }' <<<"$text")"
  root="$(awk '$1 == "root" { r = $2; sub(/;$/, "", r); print r; exit }' <<<"$text")"
  if [ -n "$name" ] && [ -n "$root" ]; then SITES+=("$name|$root|$conf"); fi
done
say "  sites: ${#SITES[@]}$([ "${#SITES[@]}" -gt 15 ] && echo ' (the first 15 are asked)')"
# The same answer as a made-up address gets is the app's own page, not the file: same status, same kind, about the same size.
alike() { local a=($1) b=($2); [ "${a[0]:-}" = "${b[0]:-}" ] && [ "${a[*]:2}" = "${b[*]:2}" ] && [ $(( ${a[1]:-0} - ${b[1]:-0} )) -lt 100 ] && [ $(( ${b[1]:-0} - ${a[1]:-0} )) -lt 100 ]; }
for site in "${SITES[@]:0:15}"; do
  IFS='|' read -r name root conf <<<"$site"
  text="$(nginx_reads "$conf")"
  say "  -- $name"
  fact file "hides dot files (.env, .git) from visitors" "$(yn grep -qE 'location[[:space:]]+~\*?[[:space:]]+/\\\.' <<<"$text")"
  fact file "TLS versions it accepts" "$(tls_versions <<<"$text" | some "nginx's own, above")"
  fact file "sends Strict-Transport-Security from nginx" "$(yn grep -qiE 'add_header[[:space:]]+Strict-Transport-Security' <<<"$text")"
  if grep -qE 'listen[^;]*443' <<<"$text"; then scheme=https; port=443; else scheme=http; port=80; fi
  get() { curl -sk -o /dev/null -w '%{http_code} %{size_download} %{content_type}' --max-time 6 --resolve "$name:$port:127.0.0.1" "$scheme://$name$1" 2>/dev/null; true; }
  madeup="$(get "/unasked-$RANDOM$RANDOM")"; own=""; same=""
  for asked in /.env /.git/HEAD /composer.json /storage/logs/laravel.log /vendor/composer/installed.json /phpinfo.php /telescope /horizon /pulse; do
    answer="$(get "$asked")"
    if alike "$answer" "$madeup"; then same+="$asked, "; else own+="$asked ${answer%% *}, "; fi
  done
  fact tool "what a request over loopback gets" "an answer of its own: ${own:-none, }the same as a made-up address (${madeup%% *}): ${same:-none, }" | sed 's/, \(the same as\)/; \1/; s/,   \[tool\]$/  [tool]/'
done

say
say "== 6. PHP as it serves the web, beside PHP as the scheduler runs it (SkyLock today: the two versions)"
say "  The reporter runs in the scheduler, the second answer. The first it could only note during a web request, as it does PHP's version."
for program in /usr/sbin/php-fpm[0-9]*; do
  [ -x "$program" ] || continue
  version="${program##*/php-fpm}"
  web="$("$program" -i 2>/dev/null)"; cli="$("php$version" -i 2>/dev/null)"
  say "  -- PHP $version (serving now: $(yn pgrep -f "php-fpm: master process .*/$version/"); sites that use it: $(for site in "${SITES[@]:0:15}"; do nginx_reads "${site##*|}" | grep -q "php$version-fpm\.sock" && echo x; done | wc -l))"
  ini() { awk -F ' => ' -v key="$2" '$1 == key { print $2; exit }' <<<"$1" | case "$2" in
    disable_functions) awk '{ print ($0 == "no value" || $0 == "" ? "none" : split($0, list, ",") " functions") }' ;;
    open_basedir|error_log) awk '{ print ($0 == "no value" || $0 == "" ? "not set" : "set") }' ;;
    *) cat ;; esac; }
  for key in expose_php display_errors allow_url_include allow_url_fopen memory_limit max_execution_time upload_max_filesize post_max_size disable_functions open_basedir session.cookie_secure session.use_strict_mode opcache.enable opcache.validate_timestamps error_log; do
    fact app "$key" "web $(ini "$web" "$key" | grep . || echo '?') | scheduler $(ini "$cli" "$key" | grep . || echo '?')"
  done
  pools=0
  for pool in /etc/php/"$version"/fpm/pool.d/*.conf; do
    [ -r "$pool" ] || continue
    pools=$(( pools + 1 ))
    pool_says() { sed -nE "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$pool" | tail -1; }
    fact file "pool $pools" "runs as $([ "$(pool_says user)" = "$me" ] && echo "$me" || echo 'another account'), $(pool_says pm), at most $(pool_says 'pm\.max_children') at once; settings it fixes for the web: $(grep -oE '^[[:space:]]*php_(admin_)?(value|flag)\[[^]]+' "$pool" | sed 's/.*\[//' | sort -u | join | grep . || echo none)"
  done
  log="/var/log/php$version-fpm.log"
  if [ -e "$log" ]; then
    how="$(how_of "$log")"
    if [ "$how" = none ]; then hidden "how often PHP $version ran out of workers (its log)"; else fact "$how" "times PHP $version ran out of workers, in its log" "$(count_in "$log" "$FPM_FULL")"; fi
  fi
done

say
say "== 7. Each Laravel app, asked on the server (SkyLock today: versions, debug, the checks in the minute report, the deployed commit)"
mine="$(ps -u "$me" -o pid=,etimes=,args= 2>/dev/null)"; listed="$(date +%s)"
# Two sites can serve one app (Forge gives a site an address of its own beside the real one): it's asked once.
APPS=()
for site in "${SITES[@]:0:15}"; do
  IFS='|' read -r name root conf <<<"$site"
  [ "${root##*/}" = public ] || continue
  shown="${root%/public}"; dir="$(readlink -f "$shown" 2>/dev/null)"
  [ -e "$dir/artisan" ] || continue
  known=no
  for i in "${!APPS[@]}"; do
    if [ "${APPS[$i]%%|*}" = "$dir" ]; then APPS[$i]="${APPS[$i]}, $name"; known=yes; fi
  done
  [ "$known" = no ] && APPS+=("$dir|$shown|$conf|$name")
done
RUNNERS='queue:work|queue:listen|horizon|reverb:start|octane:start|pulse:check|pulse:work|schedule:work|nightwatch:agent|inertia:start-ssr'
for app in "${APPS[@]}"; do
  IFS='|' read -r dir shown conf names <<<"$app"
  base="${shown%/current}"   # where each deploy gets a folder of its own, the site's folder holds them all
  say "  -- $names"
  if [ ! -r "$dir/artisan" ]; then say "     can't be read as $me (a site with a user of its own?)"; continue; fi
  php="$(nginx_reads "$conf" | grep -oE 'php[0-9.]+-fpm\.sock' | head -1 | sed 's/-fpm\.sock//')"; php="$(command -v "${php:-php}" || command -v php)"
  fact file "its .env can be read by" "$(readers "$dir/.env")"
  fact file "other environment files beside it (.env.backup and the like)" "$(find "$dir" -maxdepth 1 -name '.env*' ! -name .env ! -name .env.example 2>/dev/null | wc -l)"
  [ -e "$dir/auth.json" ] && fact file "Composer sign-in file (auth.json) can be read by" "$(readers "$dir/auth.json")"
  if [ -e "$dir/bootstrap/cache/config.php" ]; then
    fact file "config is cached" "yes; .env changed after it was, so the app isn't running what .env says: $([ "$dir/.env" -nt "$dir/bootstrap/cache/config.php" ] && echo yes || echo no)"
  else
    fact file "config is cached" no
  fi
  fact file "routes cached, events cached" "$(yn test -e "$dir"/bootstrap/cache/routes-v7.php), $(yn test -e "$dir/bootstrap/cache/events.php")"
  fact file "in maintenance mode" "$(yn test -e "$dir/storage/framework/down")"
  fact file "public/storage link" "$(yn test -L "$dir/public/storage")"
  fact file "node_modules left on the server" "$(yn test -d "$dir/node_modules")"
  if [ -e "$dir/composer.lock" ] && [ -e "$dir/vendor/composer/installed.json" ]; then
    fact file "packages last installed" "$(day "$(changed "$dir/vendor/composer/installed.json")"); the lockfile changed after that: $([ "$(changed "$dir/composer.lock")" -gt $(( $(changed "$dir/vendor/composer/installed.json") + 300 )) ] && echo yes || echo no)"
  fi
  if GIT_OPTIONAL_LOCKS=0 git -C "$dir" rev-parse --git-dir >/dev/null 2>&1; then
    url="$(git -C "$dir" config --get remote.origin.url 2>/dev/null)"
    if [[ "$url" =~ ^https?://([^/@]+)@ ]]; then
      secret="${BASH_REMATCH[1]##*:}"
      case "$secret" in
        ghs_*) kind="a GitHub App's token, which lasts an hour" ;;
        ghp_*|github_pat_*) kind="a personal GitHub token, which lasts until it's revoked" ;;
        gho_*) kind="a GitHub sign-in token, which lasts until it's revoked and usually opens every repository its owner can" ;;
        ghu_*) kind="a GitHub App's token for one person, which lasts eight hours" ;;
        glpat-*) kind="a GitLab personal token" ;;
        *) kind="of a kind this doesn't know" ;;
      esac
      fact file "its git remote carries a sign-in in the address" "yes, $kind; .git/config can be read by $(readers "$(git -C "$dir" rev-parse --absolute-git-dir 2>/dev/null)/config")"
    else
      fact file "its git remote carries a sign-in in the address" no
    fi
    status="$(GIT_OPTIONAL_LOCKS=0 timeout 40 git -C "$dir" status --porcelain 2>/dev/null)"
    numstat="$(GIT_OPTIONAL_LOCKS=0 timeout 40 git -C "$dir" diff HEAD --numstat 2>/dev/null)"
    shared=""
    if [ -L "$dir/storage" ]; then shared="; storage is left out: it's a link to a folder every deploy shares"; status="$(say "$status" | grep -vE '^.. storage(/|$)')"; numstat="$(say "$numstat" | awk -F'\t' '$3 !~ /^storage\//')"; fi
    fact tool "files changed on the server since the deploy (git)" "$(say "$status" | grep -cE '^.?[MADRC]'): their contents $(say "$numstat" | awk -F'\t' 'NF && !($1 == 0 && $2 == 0)' | wc -l), only who may read or run them $(say "$numstat" | awk -F'\t' 'NF && $1 == 0 && $2 == 0' | wc -l); by top folder: $(say "$numstat" | awk -F'\t' 'NF { top = $3; if (top ~ /\//) sub(/\/.*/, "/", top); else top = "(the top)"; n[top]++ } END { for (t in n) printf "%s%s x%s", (i++ ? ", " : ""), t, n[t] }' | some); files git doesn't know $(say "$status" | grep -c '^??')$shared"
  else
    fact file "a git checkout" no
  fi
  fact file "storage/logs" "$(du -sm "$dir/storage/logs" 2>/dev/null | cut -f1) MB in $(find "$dir/storage/logs" -type f 2>/dev/null | wc -l) file(s), the newest written $(ago "$(find "$dir/storage/logs" -type f -printf '%T@\n' 2>/dev/null | sort -n | tail -1 | cut -d. -f1 | grep . || echo "$now")") ago"
  fact file "in storage and bootstrap/cache, not owned by $me (the app can't write them)" "$(find "$dir/storage" "$dir/bootstrap/cache" ! -user "$me" 2>/dev/null | wc -l)"
  fact file "writable by every user on the server (outside vendor and node_modules)" "$(timeout 40 find "$dir" -xdev \( -name node_modules -o -name vendor -o -name .git \) -prune -o \( -perm -0002 ! -type l \) -print 2>/dev/null | wc -l)"
  audit="$(cd "$dir" && timeout 60 "$php" "$(command -v composer)" audit --locked --no-dev --no-interaction --format=json 2>/dev/null)"
  fact tool "advisories against what's deployed (composer audit, the lockfile on the server)" "$(printf '%s' "$audit" | "$php" -r '$d = json_decode(stream_get_contents(STDIN), true); if (! is_array($d)) { echo "couldn\x27t ask"; exit; } $n = 0; foreach (($d["advisories"] ?? []) as $a) { $n += count($a); } echo $n, " in ", count($d["advisories"] ?? []), " package(s); abandoned packages ", count($d["abandoned"] ?? []);' 2>/dev/null || echo "couldn't ask")"
  (cd "$dir" && timeout 60 "$php" -r "$ASK_APP" -- "$dir" 2>/dev/null) | while IFS='|' read -r how label value; do
    case "$how" in app|file|tool) fact "$how" "$label" "$value" ;; esac
  done
  found=""
  crontab -l 2>/dev/null | grep -v '^[[:space:]]*#' | grep -F "$base" | grep -q 'schedule:run' && found+="$me's crontab, "
  cat /etc/crontab /etc/cron.d/* 2>/dev/null | grep -v '^[[:space:]]*#' | grep -F "$base" | grep -q 'schedule:run' && found+="/etc/crontab or /etc/cron.d, "
  say "$R_ROOTCRON" | grep -F "$base" | grep -q 'schedule:run' && found+="root's crontab, "
  [ -n "$(grep -lF "$base" /etc/supervisor/conf.d/*.conf 2>/dev/null | xargs -r grep -l 'schedule:work' 2>/dev/null)" ] && found+="supervisor, "
  if [ -n "$found" ]; then fact tool "what runs its scheduler" "${found%, }"; else fact tool "what runs its scheduler" "nothing this user can see$([ "$ROOT" = yes ] || echo " (root's crontab is where it hasn't looked)")"; fi
  # Workers: this user's long-running artisan commands whose working folder is this app, or an older deploy of it. A word from a fixed list, never the command.
  # Where each deploy has a folder of its own, the folder a worker runs in says which deploy it is. Elsewhere, when it started does.
  deployed="$(changed "$dir/.git/logs/HEAD" || echo 0)"
  workers="$(say "$mine" | awk -v runners="$RUNNERS" '$0 ~ ("artisan[[:space:]]+(" runners ")") { kind = $0; sub(/.*artisan[[:space:]]+/, "", kind); sub(/[[:space:]].*/, "", kind); print $1, $2, kind }' | while read -r id up kind; do
    at="$(readlink "/proc/$id/cwd" 2>/dev/null)"; gone=here; case "$at" in (*' (deleted)') gone=gone; at="${at% (deleted)}" ;; esac
    case "$at" in
      ("$dir"|"$dir"/*) say "$kind $up $([ "$base" = "$shown" ] && [ "$deployed" -gt 0 ] && [ $(( listed - up )) -lt "$deployed" ] && echo old || echo new) $gone" ;;
      ("$base"|"$base"/*) say "$kind $up $([ "$base" != "$shown" ] && echo old || echo new) $gone" ;;
    esac
  done)"
  fact app "workers running (each could say when it started)" "$(say "$workers" | awk '
    NF { n[$1]++; if (!($1 in least) || $2 < least[$1]) least[$1] = $2; if ($3 == "old") { old[$1]++; if ($4 == "gone") gone++ } }
    END {
      for (k in n) out = out (out ? ", " : "") k " x" n[k] " (the youngest up " int(least[k] / 60) " min)"
      for (k in old) stale = stale (stale ? ", " : "") k " x" old[k]
      print (out ? out : "none") "; still running code from before the last deploy: " (stale ? stale : "none") (gone ? "; of them, in a folder that has since been deleted: " gone : "")
    }')"
  fact file "programs supervisor keeps running for it" "$(grep -lF "$base" /etc/supervisor/conf.d/*.conf 2>/dev/null | while read -r program; do
    kind="$(sed -nE "s/^command[[:space:]]*=.*artisan[[:space:]]+($RUNNERS).*/\1/p" "$program" | head -1)"
    say "${kind:-something else} x$(sed -nE 's/^numprocs[[:space:]]*=[[:space:]]*([0-9]+).*/\1/p' "$program" | head -1 | some 1)"
  done | join | some)"
done

say
say "== 8. Scheduled and long-running work outside the apps (SkyLock today: each app's own schedule)"
fact tool "lines in $me's crontab" "$(crontab -l 2>/dev/null | grep -cvE '^[[:space:]]*(#|$|[A-Z_]+=)'), of them Laravel schedulers $(crontab -l 2>/dev/null | grep -v '^[[:space:]]*#' | grep -c 'schedule:run')"
if [ "$ROOT" = yes ]; then fact root "lines in root's crontab" "$(grep . <<<"$R_ROOTCRON" | grep -cvE '^[[:space:]]*[A-Z_]+=')"; else hidden "root's crontab"; fi
fact file "jobs in /etc/cron.d that no package lists as its own" "$(for job in /etc/cron.d/*; do [ -f "$job" ] && ! dpkg -S "$job" >/dev/null 2>&1 && echo "${job##*/}"; done | join | grep . || echo none)"
fact file "programs supervisor is told to keep running" "$(ls /etc/supervisor/conf.d/*.conf 2>/dev/null | wc -l)"
if [ "$ROOT" = yes ] && command -v supervisorctl >/dev/null; then fact root "of them, not running now" "$(grep . <<<"$R_SUPERVISOR" | grep -cv RUNNING)"; elif command -v supervisorctl >/dev/null; then hidden "whether supervisor's programs are running"; fi
fact tool "units systemd says failed" "$(systemctl --failed --no-legend --plain 2>/dev/null | awk '{ print $1 }' | join | grep . || echo none)"
fact tool "services running now" "$(systemctl list-units --type=service --state=running --no-legend --plain 2>/dev/null | awk '{ sub(/\.service$/, "", $1); print $1 }' | join | grep . || echo "couldn't ask")"

say
say "== 9. Room and health (SkyLock today: the app's disk, as a percentage)"
df -P -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs 2>/dev/null | awk 'NR > 1 { print $6, $5 }' | while read -r mount used; do
  fact app "disk at $mount" "$used used"
  slots="$(df -Pi "$mount" 2>/dev/null | awk 'NR == 2 { print $5 }')"
  [ "$slots" != - ] && fact tool "file slots (inodes) at $mount" "$slots used"
done
fact file "memory" "$(awk '/^MemTotal:/ { total = $2 } /^MemAvailable:/ { free = $2 } /^SwapTotal:/ { swap = $2 } /^SwapFree:/ { swapfree = $2 } END { printf "%d MB, %d%% free; swap %d MB, %d MB of it used", total / 1024, free * 100 / total, swap / 1024, (swap - swapfree) / 1024 }' /proc/meminfo)"
fact file "load over 15 minutes, against its processors" "$(cut -d' ' -f3 /proc/loadavg) on $(grep -c '^processor' /proc/cpuinfo)"
fact file "processes the kernel killed for want of memory since it started" "$(oom_kills)"
if [ "$(oom_kills)" != 0 ] && [ "$(oom_kills)" != unknown ]; then
  if [ "$ROOT" = yes ]; then fact root "what it killed, as far back as the journal and the kernel's log files go" "${R_KILLED:-no longer in either}"
  else hidden "which programs the kernel killed for want of memory"; fi
fi
[ -r /proc/pressure/memory ] && fact file "share of the last 5 minutes something waited on memory" "$(sed -n 's/^some.*avg300=\([0-9.]*\).*/\1%/p' /proc/pressure/memory)"
fact tool "clock kept in step" "$(timedatectl show -p NTPSynchronized --value 2>/dev/null | grep . || echo "couldn't ask"), by $(for name in chronyd ntpd systemd-timesyn; do pgrep -x "$name" >/dev/null 2>&1 && echo "$name"; done | sed 's/^systemd-timesyn$/systemd-timesyncd/; s/^chronyd$/chrony/' | join | some 'nothing this could find')"
fact file "the server's time zone" "$(cat /etc/timezone 2>/dev/null || echo unknown)"
fact tool "the journal's size" "$(journalctl --disk-usage 2>/dev/null | grep -oE '[0-9.]+[KMGT]' | head -1 | grep . || echo "couldn't ask")"

say
say "== 10. Updates: how late SkyLock hears, and what never installs itself (SkyLock today: counts, stamps, each package's newer version)"
unattended="$(apt-config dump 2>/dev/null | grep -E '^(Unattended-Upgrade|APT::Periodic)::')"
fact file "automatic updates install from" "$(sed -nE 's/^Unattended-Upgrade::(Allowed-Origins|Origins-Pattern):: "(.*)";$/\2/p' <<<"$unattended" | join ';' | grep . || echo nothing)"
fact file "they restart the server themselves when an update needs it" "$(sed -nE 's/^Unattended-Upgrade::Automatic-Reboot "(.*)";$/\1/p' <<<"$unattended" | grep . || echo 'not set (no)')"
fact file "packages they're told to leave alone" "$(grep -c '^Unattended-Upgrade::Package-Blacklist:: ' <<<"$unattended")"
stamp() { local at; at="$(changed "/var/lib/apt/periodic/$1")"; if [ -n "$at" ]; then day "$at"; else echo 'no stamp'; fi; }
on="$(sed -nE 's/^APT::Periodic::Unattended-Upgrade "(.*)";$/\1/p' <<<"$unattended" | tail -1)"
fact tool "automatic updates are switched on, by apt's own settings" "$(case "$on" in ('') echo 'no (not set)' ;; (0) echo 'no (set to 0)' ;; (*) echo yes ;; esac)"
fact file "and by the one file SkyLock reads for it (20auto-upgrades)" "$(grep -qE 'APT::Periodic::Unattended-Upgrade[[:space:]]+"1"' /etc/apt/apt.conf.d/20auto-upgrades 2>/dev/null && echo yes || echo no)"
fact file "an automatic-update run last reached its end, and the nightly job last finished with no error" "$(stamp unattended-upgrades-stamp), $(stamp upgrade-stamp)"
# The nightly job gives up before it starts when apt's own check fails, as it does after an upgrade that was cut short.
fact file "packages dpkg left half installed" "$(awk '/^Status: / && $0 !~ /^Status: ((install|hold) ok installed|(deinstall|purge) ok config-files)$/ { n++ } END { print n + 0 }' /var/lib/dpkg/status 2>/dev/null)"
fact file "work dpkg was stopped in the middle of (files waiting in /var/lib/dpkg/updates)" "$(ls /var/lib/dpkg/updates 2>/dev/null | grep -c .)"
fact tool "packages that need another that isn't there (apt-get check)" "$(said="$(apt-get -s -qq check -o APT::Get::Show-User-Simulation-Note=false 2>&1)"; if [ -z "$said" ]; then echo none; else grep -m1 '^E:' <<<"$said" | cut -c1-160 | some 'apt complains'; fi)"
holder="$(for lock in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock; do inode="$(stat -c %i "$lock" 2>/dev/null)" || continue; awk -v inode="$inode" '{ n = split($6, part, ":"); if (part[n] == inode) print $5 }' /proc/locks 2>/dev/null; done | sort -un | head -1)"
fact file "a program holds dpkg's lock right now, so nothing else can install" "$(if [ -z "$holder" ]; then echo no; else echo "yes: $(ps -o comm= -p "$holder" 2>/dev/null | some 'one this user can'\''t see'), running for $(ago "$(( now - $(ps -o etimes= -p "$holder" 2>/dev/null | tr -d ' ' | some 0) ))")"; fi)"
for timer in apt-daily apt-daily-upgrade; do
  fact tool "$timer last ran, and runs next" "$(systemctl show "$timer.timer" -p LastTriggerUSec --value 2>/dev/null | grep . || echo unknown), $(systemctl show "$timer.timer" -p NextElapseUSecRealtime --value 2>/dev/null | grep . || echo unknown)"
done
# apt's own history: an upgrade the nightly job started, and one somebody started. Only the second moves a package from a source automatic updates don't install from.
{ zcat -f /var/log/apt/history.log.1.gz 2>/dev/null; cat /var/log/apt/history.log 2>/dev/null; } | awk '
  /^Start-Date:/ { if (open) { cut = date; cuts++ } date = $2; nightly = 0; upgrade = 0; open = 1 }
  /^Commandline:/ { nightly = ($2 ~ /\/unattended-upgrade$/) }
  /^Upgrade:/ { upgrade = 1 }
  /^Error:/ { failed = date; fails++ }
  /^End-Date:/ { open = 0; if (upgrade && nightly) { night = date; nights++ } else if (upgrade) { hand = date; hands++ } }
  END { if (open) { cut = date; cuts++ }
    print "package runs that ended in an error|" (fails ? fails ", the last on " failed : "none in apt\x27s two newest logs")
    print "package runs that started and never ended|" (cuts ? cuts ", the last on " cut : "none in apt\x27s two newest logs")
    print "the nightly job last upgraded something|" (night ? night ", " nights " time(s) in apt\x27s two newest logs" : "not in apt\x27s two newest logs"); print "somebody last upgraded something by hand|" (hand ? hand ", " hands " time(s) in apt\x27s two newest logs" : "not in apt\x27s two newest logs") }' | while IFS='|' read -r label value; do fact file "$label" "$value"; done
how="$(how_of "$UPGRADES_LOG")"
if [ "$how" != none ]; then fact "$how" "errors and warnings in the automatic updates' own log" "$(count_in "$UPGRADES_LOG" "$UPGRADES_TROUBLE")"
elif [ "$ROOT" = yes ]; then fact root "the automatic updates' own log" "there is none"
else hidden "errors in the automatic updates' own log"; fi
# apt's own stamps. The nightly refresh touches the first only when every source answered, the second when any did.
# SkyLock shows the second as "lists refreshed", so one source apt can't refresh hides behind the rest.
fact file "apt's nightly refresh last ended with no error" "$(stamp update-stamp)"
fact file "apt last refreshed at least one source (what SkyLock shows as its lists refreshed)" "$(stamp update-success-stamp)"
# Each source: when apt last rewrote its release file here, when that copy was published, and when the source's own
# was. apt rewrites every source's file on a refresh, changed or not, so one left behind is one it couldn't refresh.
mapfile -t TARGETS < <(apt-get indextargets --format '$(REPO_URI) $(RELEASE)' 2>/dev/null | sort -u | grep .)
named() { local shown="${1#*://}"; shown="${shown#*@}"; echo "${shown%/} $2"; }
copy_of() {
  local shown="${1#*://}" name copy; shown="${shown#*@}"
  name="${shown//_/%5f}"; name="${name//\//_}"; copy="/var/lib/apt/lists/${name}dists_${2//\//_}_InRelease"
  [ -e "$copy" ] || copy="${copy%InRelease}Release"
  echo "$copy"
}
# Why apt can't refresh a source: apt is asked, as this user, to refresh that one source's release file into a folder
# of its own, beside a copy of the one the server has. apt then says what the nightly job only tells root's log.
why_not() {  # $1 the source's address, $2 the server's copy of its release file
  local shown="${1#*://}" file where said skip=() target
  file="$(grep -rlF -- "${shown%/}" /etc/apt/sources.list /etc/apt/sources.list.d 2>/dev/null | grep -E '\.(list|sources)$' | head -1)"
  [ -n "$file" ] || { echo "no file in /etc/apt names it"; return; }
  where="$(mktemp -d 2>/dev/null)" || { echo "apt couldn't be asked: no folder to work in"; return; }
  mkdir -p "$where/lists/partial" "$where/cache/archives/partial"
  cp -p "$2" "${2%Release}Release.gpg" "$where/lists/" 2>/dev/null
  # Only the release file is wanted: the package lists behind it are large and say nothing more.
  while read -r target; do skip+=(-o "Acquire::IndexTargets::${target}::DefaultEnabled=false"); done < <(apt-config dump 2>/dev/null | sed -nE 's/^Acquire::IndexTargets::([a-z-]+::[^: ]+) "";$/\1/p')
  said="$(timeout 60 apt-get update -o Dir::State::lists="$where/lists" -o Dir::Cache="$where/cache" -o Dir::Etc::sourcelist="$file" -o Dir::Etc::sourceparts=- -o Debug::NoLocking=true -o APT::Get::List-Cleanup=false "${skip[@]}" 2>&1)"
  rm -rf "$where"
  # apt's two closing lines say nothing of why. A line of its own does; failing that, what apt says of the fetch
  # itself is the reason (it used to be thrown away, and a source apt couldn't reach read as refreshed).
  said="$(grep -E '^(E|W): ' <<<"$said" | grep -vE 'Some index files failed|previous index files will be used')"
  { grep -v 'Failed to fetch' <<<"$said"; sed -nE 's/^(E|W): Failed to fetch [^ ]+ +/\1: it couldn'"'"'t be fetched: /p' <<<"$said"; } | grep . | head -1 | sed -E 's/ \([0-9a-fA-F.:]+\)//g' | cut -c4-260 | some 'apt, asked just now, refreshed it without complaint'
}
looked=0
for target in "${TARGETS[@]}"; do
  read -r address release <<<"$target"; kept="$(stat -c %Z "$(copy_of "$address" "$release")" 2>/dev/null || echo 0)"
  [ "$kept" -gt "$looked" ] && looked="$kept"
done
fact file "sources apt didn't refresh when it last refreshed the others" "$(for target in "${TARGETS[@]}"; do
  read -r address release <<<"$target"; kept="$(stat -c %Z "$(copy_of "$address" "$release")" 2>/dev/null || echo 0)"
  [ "$kept" -gt 0 ] && [ "$kept" -lt $(( looked - 86400 )) ] && echo "$(named "$address" "$release") (last on $(day "$kept"))"
done | join ';' | some)"
for target in "${TARGETS[@]}"; do
  read -r address release <<<"$target"; source="$(named "$address" "$release")"
  case "$address" in *@*) fact file "source $source" "signs in, so it isn't fetched"; continue ;; esac
  copy="$(copy_of "$address" "$release")"
  [ -r "$copy" ] || { fact file "source $source" "this server has no copy of its release file"; continue; }
  theirs="$(curl -fsSL --max-time 12 "${address}dists/${release}/InRelease" 2>/dev/null || curl -fsSL --max-time 12 "${address}dists/${release}/Release" 2>/dev/null)"
  had="$(date -u -d "$(field Date < "$copy")" +%s 2>/dev/null || echo 0)"; has="$(date -u -d "$(field Date <<<"$theirs")" +%s 2>/dev/null || echo 0)"
  renamed=""; for key in Origin Label Suite Codename; do [ -n "$theirs" ] && [ "$(field "$key" < "$copy")" != "$(field "$key" <<<"$theirs")" ] && renamed+="$key "; done
  # A mirror takes hours to catch up with what it copies, so a newer copy at the source is no sign of trouble. Being left behind is.
  kept="$(stat -c %Z "$copy" 2>/dev/null || echo 0)"
  fact tool "source $source" "this server's copy was published $(day "$had"); $(
    if [ "$has" -eq 0 ]; then echo "the source couldn't be asked"
    elif [ "$has" -le "$had" ]; then echo 'the same as the source'
    else echo "the source's own is $(now="$has" ago "$had") newer"; fi
  )$([ "$kept" -lt $(( looked - 86400 )) ] && echo "; apt didn't refresh it when it last refreshed the others. Asked why, apt says: $(why_not "$address" "$copy")")$([ -n "$renamed" ] && echo "; it calls itself something else now (${renamed% }), which apt refuses until someone accepts it")"
done
if command -v pro >/dev/null 2>&1; then
  pro_says="$(timeout 90 pro security-status --format json 2>/dev/null)"
  fact tool "packages by who patches them (pro security-status)" "$(python3 -c 'import json, sys
s = json.load(sys.stdin)["summary"]
print(", ".join(k[4:].replace("_", " ") + " " + str(v) for k, v in s.items() if k.startswith("num_")))' <<<"$pro_says" 2>/dev/null || echo "couldn't ask")"
  fact tool "installed packages with a fix only Ubuntu Pro has" "$(python3 -c 'import json, sys
names = sorted({p["package"] for p in json.load(sys.stdin).get("packages", []) if p.get("service_name") in ("esm-apps", "esm-infra")})
print(", ".join(names) if names else "none")' <<<"$pro_says" 2>/dev/null || echo "couldn't ask")"
fi

say
say "== 11. Old code still running (SkyLock today: a restart the server asks for, nginx, and nine programs' start times)"
old_libraries | while IFS= read -r line; do fact file "as $me: a library replaced on disk, the old one still loaded" "$line"; done
if [ "$ROOT" = yes ]; then
  grep . <<<"$R_LIBS" | while IFS= read -r line; do fact root "as root: a library replaced on disk, the old one still loaded" "$line"; done
  command -v needrestart >/dev/null && fact root "services needrestart would restart" "${R_NEEDRESTART:-none}"
else
  hidden "which programs still have a replaced library loaded (every process, and needrestart's list)"
fi

say
say "== 12. Backups (SkyLock today: blind). Evidence only: nothing on a server shows a backup can be restored"
fact tool "backup programs installed" "$(for tool in aws s3cmd rclone restic borg pgbackrest wal-g barman mysqldump pg_dump mydumper; do command -v "$tool" >/dev/null 2>&1 && echo "$tool"; done | join | grep . || echo none)"
dumps="$(find "$HOME" /var/backups -xdev -maxdepth 5 \( -name node_modules -o -name vendor -o -name .git -o -path '*/database/schema' \) -prune -o -type f \( -name '*.sql' -o -name '*.sql.gz' -o -name '*.sql.bz2' -o -name '*.sql.xz' -o -name '*.sql.zst' -o -name '*.dump' -o -name '*.dump.gz' -o -name '*.pgdump' \) -printf '%T@ %s %h\n' 2>/dev/null | sort -n)"
fact file "database dumps lying in $me's home or /var/backups (by their names)" "$(say "$dumps" | grep -c .)$([ -n "$dumps" ] && echo ", $(say "$dumps" | awk '{ bytes += $2 } END { if (bytes < 1048576) print "under 1 MB"; else printf "%d MB", bytes / 1048576 }') in all, the newest $(ago "$(say "$dumps" | tail -1 | cut -d. -f1)") old; of them in a folder a site serves (public): $(say "$dumps" | grep -cE '/public(/|$)')")"
say "  the provider's snapshots, and Forge's own database backups: not on the server to see. Their APIs know."

say
say "== 13. Running or installed outside the package list (SkyLock today: a count of programs in /usr/local/bin)"
fact file "snaps" "$(ls /snap 2>/dev/null | grep -vxE 'bin|README' | join | grep . || echo none)"
fact file "names in /opt" "$(ls /opt 2>/dev/null | join | grep . || echo none)"
if command -v docker >/dev/null 2>&1; then
  containers="$(docker ps -q 2>/dev/null | wc -l)"
  if docker ps >/dev/null 2>&1; then fact tool "Docker containers running" "$containers"; elif [ "$ROOT" = yes ]; then fact root "Docker containers running" "${R_DOCKER:-0}"; else hidden "Docker containers running"; fi
else
  fact file "Docker" "not installed"
fi
fact tool "Composer itself" "$(composer --version --no-interaction 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+[^ ]*' | head -1 | grep . || echo 'not found')"
fact tool "Node" "$(node --version 2>/dev/null | grep . || echo 'not found'), installed apart from the package $(ls "$HOME/.nvm/versions/node" 2>/dev/null | wc -l) time(s), global npm packages $(npm ls -g --depth=0 2>/dev/null | grep -c '^[+`|]')"
}

# Everything only root can say, asked before anything else and kept for main to print.
ask_root() {
  local file jail
  R_SSHD="$(sudo -n sshd -T 2>/dev/null)"
  R_ROOTKEYS="$(sudo -n cat /root/.ssh/authorized_keys 2>/dev/null | keys)"
  R_NOPASSWD="$(sudo -n grep -rh NOPASSWD /etc/sudoers /etc/sudoers.d 2>/dev/null | grep -cv '^[[:space:]]*#')"
  if [ -d /etc/fail2ban ]; then
    R_JAILS="$(sudo -n fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p')"
    R_BANNED="$(for jail in ${R_JAILS//,/ }; do sudo -n fail2ban-client status "$jail" 2>/dev/null | awk '/Currently banned/ { print $NF }'; done | awk '{ n += $1 } END { print n + 0 }')"
  fi
  root_counts "$AUTH_LOG" "$AUTH_FAILS"
  root_counts "$UPGRADES_LOG" "$UPGRADES_TROUBLE"
  for file in /var/log/php[0-9]*-fpm.log; do root_counts "$file" "$FPM_FULL"; done
  root_reads /etc/ufw/user.rules; root_reads /etc/ufw/user6.rules
  # Of Redis's settings, only where it listens and whether it has a password: the password itself stays with root.
  for file in /etc/redis/redis.conf /etc/valkey/valkey.conf; do root_reads "$file" 's/^(requirepass|user|aclfile)[[:space:]]+[^[:space:]].*/\1 set/; /^(bind|requirepass|user|aclfile)[[:space:]]/!d'; done
  for file in /etc/postgresql/*/*/postgresql.conf /etc/postgresql/*/*/conf.d/*.conf /etc/postgresql/*/*/pg_hba.conf; do root_reads "$file"; done
  R_LISTENERS="$(sudo -n ss -H -tlnp 2>/dev/null)"
  R_ROOTCRON="$(sudo -n crontab -l 2>/dev/null | grep -vE '^[[:space:]]*(#|$)')"
  command -v supervisorctl >/dev/null && R_SUPERVISOR="$(sudo -n supervisorctl status 2>/dev/null)"
  if [ "$(oom_kills)" != 0 ] && [ "$(oom_kills)" != unknown ]; then
    R_KILLED="$({ sudo -n journalctl -k --no-pager -g 'Killed process' 2>/dev/null; sudo -n zgrep -h 'Killed process' /var/log/kern.log* 2>/dev/null; } | sed -n 's/.*Killed process \([0-9]*\) (\([^)]*\)).*/\1 \2/p' | sort -u | awk '{ print $2 }' | sort | uniq -c | awk '{ printf "%s%s x%s", sep, $2, $1; sep = ", " }')"
  fi
  R_LIBS="$(old_libraries sudo -n)"
  command -v needrestart >/dev/null && R_NEEDRESTART="$(sudo -n needrestart -b -r l 2>/dev/null | sed -n 's/^NEEDRESTART-SVC: //p' | join)"
  if command -v docker >/dev/null 2>&1 && ! docker ps >/dev/null 2>&1; then R_DOCKER="$(sudo -n docker ps -q 2>/dev/null | wc -l)"; fi
  return 0
}

if ! sudo -n true 2>/dev/null && [ -t 0 ] && [ -t 1 ]; then
  say "For the answers only root has, sudo asks for its password."
  sudo -v
fi
if sudo -n true 2>/dev/null; then
  ask_root
  # Had sudo stopped answering partway, an empty answer would read as "none".
  if ! sudo -n true 2>/dev/null; then say "sudo stopped answering while root was being asked. Run it again."; exit 1; fi
  ROOT=yes
  sudo -k
fi

# Everything is printed as it's found, and counted on the way past.
main </dev/null | awk '
  { print; fflush() }
  /\[(file|app|tool|root)\]$/ { got[$NF]++ }
  /: only root can say$/ { line = $0; sub(/^ +/, "", line); sub(/: only root can say$/, "", line); hidden[++count] = line }
  END {
    print ""; print "== In all"
    printf "  the reporter could read from a plain file: %d\n  the reporter could ask PHP or the app: %d\n  needed a command: %d\n  needed root: %d\n", got["[file]"], got["[app]"], got["[tool]"], got["[root]"]
    if (count) { print "  only root could say, and nobody asked as root:"; for (i = 1; i <= count; i++) print "    " hidden[i] }
  }'
say "  it took $SECONDS seconds"
say
say "done"
