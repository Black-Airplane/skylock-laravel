#!/usr/bin/env bash
# What a server's own tools say about it, to hold against what SkyLock shows.
# CI asks a test machine these questions (RealServerTest); this asks a server
# where the tests can't run. It changes nothing and needs no sudo.
#
# Run it as the app's user:
#   ssh forge@<server> 'bash -s' < tests/RealServer/server-says.sh
#
# Unlike the reporter, it prints names: the address of every package source,
# private ones included, and the programs installed by hand. Read it before
# you share it.
set -u
export LC_ALL=C

say() { printf '%s\n' "$*"; }
utc() { date -u -d "$1" '+%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || echo unknown; }
written() { [ -e "$1" ] && utc "@$(stat -c %Y "$1")" || echo none; }

say "== 1. Listening ports, and where each is bound (ss)"
read -r low high < /proc/sys/net/ipv4/ip_local_port_range
ss -H -tln 2>/dev/null | awk -v low="$low" -v high="$high" '{
  at = $4; port = at; sub(/.*:/, "", port); sub(/:[0-9]+$/, "", at); sub(/%.*/, "", at); gsub(/[][]/, "", at)
  sub(/^::ffff:/, "", at)
  scope = "public"
  if (at == "*" || at == "0.0.0.0" || at == "::") scope = "any"
  else if (at ~ /^127\./ || at == "::1") scope = "loopback"
  else if (at ~ /^10\./ || at ~ /^192\.168\./ || at ~ /^169\.254\./ || at ~ /^172\.(1[6-9]|2[0-9]|3[01])\./ || at ~ /^100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\./ || at ~ /^f[cd]/ || at ~ /^fe[89ab]/) scope = "private"
  # The reporter leaves out a port Linux handed a program for talking to itself.
  if (scope == "loopback" && port + 0 >= low + 0 && port + 0 <= high + 0) next
  print port, scope
}' | sort -u | sort -k1,1n -k2,2 | sed 's/^/  /'
ufw="$(grep -m1 -o '^ENABLED=[a-z]*' /etc/ufw/ufw.conf 2>/dev/null | cut -d= -f2)"
say "  ufw switched on: ${ufw:-not installed}"

say
say "== 2. The nine programs: since when each has run (ps), and when its program was put there (stat)"
processes="$(ps -eo pid=,ppid=,comm=)"
for name in nginx 'php-fpm[0-9.]*' mysqld mariadbd postgres redis-server valkey-server memcached sshd; do
  # The main process is the one its own kind didn't start.
  say "$processes" | awk -v name="^${name}\$" '$3 ~ name { kind[$1] = $3; parent[$1] = $2 } END { for (id in kind) if (!(parent[id] in kind) || kind[parent[id]] != kind[id]) print id, kind[id] }' | sort -n | while read -r id kind; do
    workers="$(say "$processes" | awk -v parent="$id" -v kind="$kind" '$2 == parent && $3 == kind { print $1 }')"
    oldest=none
    for worker in $workers; do
      started="$(utc "$(ps -o lstart= -p "$worker" 2>/dev/null)")"
      if [ "$oldest" = none ] || [[ "$started" < "$oldest" ]]; then oldest="$started"; fi
    done
    case "$kind" in
      php-fpm*) program="/usr/sbin/$kind"; idfile="/run/php/php${kind#php-fpm}-fpm.pid" ;;
      nginx) program=/usr/sbin/nginx; idfile=/run/nginx.pid ;;
      sshd) program=/usr/sbin/sshd; idfile=/run/sshd.pid ;;
      postgres) idfile="$(grep -l -x "$id" /run/postgresql/*.pid 2>/dev/null | head -1)"; version="${idfile##*/}"; program="/usr/lib/postgresql/${version%%-*}/bin/postgres" ;;
      mysqld|mariadbd) program="/usr/sbin/$kind"; idfile="$(grep -l -x "$id" /run/mysqld/*.pid /run/mariadb/*.pid 2>/dev/null | head -1)" ;;
      *) program="/usr/bin/$kind"; idfile="$(grep -l -x "$id" /run/redis/*.pid /run/valkey/*.pid /run/memcached/*.pid 2>/dev/null | head -1)" ;;
    esac
    say "  $kind: process started $(utc "$(ps -o lstart= -p "$id")")"
    if [ -n "${idfile:-}" ] && [ -e "$idfile" ]; then say "      process id file $idfile, written $(written "$idfile")"; else say "      process id file: none"; fi
    case "$kind" in php-fpm*) say "      oldest worker started $oldest (its last reload was no later than this)" ;; esac
    say "      program put there $([ -e "$program" ] && utc "@$(stat -L -c %Z "$program")" || echo unknown)"
  done
done
say "  server booted $(utc "$(uptime -s)")"

say
say "== 3. Automatic updates and held packages"
for stamp in update-success-stamp unattended-upgrades-stamp upgrade-stamp; do
  say "  $stamp: $(written "/var/lib/apt/periodic/$stamp" | cut -c1-10)"
done
say "  held (apt-mark): $(apt-mark showhold 2>/dev/null | wc -l)"
say "  restart needed: $([ -e /var/run/reboot-required ] && echo yes || echo no)"

say
say "== 4. Packages (dpkg and apt)"
say "  installed: $(dpkg-query -W -f='${db:Status-Abbrev}\n' 2>/dev/null | grep -c '^ii')"
[ -x /usr/lib/update-notifier/apt-check ] && say "  apt-check (updates;security): $(/usr/lib/update-notifier/apt-check 2>&1 | tail -1)"
upgradable="$(apt list --upgradable 2>/dev/null | grep '/')"
say "  with a newer version apt would install: $(say "$upgradable" | grep -c '/')"
say "  by where the newer version is:"
say "$upgradable" | awk -F'[/ ]' 'NF { print $2 }' | sort | uniq -c | sed 's/^/    /'
# What an upgrade would do, as apt works it out without doing it: -s changes nothing and needs no root.
# Each line becomes name|installed version|new version|where from (the source's own label:release/suite).
plan="$(apt-get -s dist-upgrade 2>/dev/null | grep '^Inst ' | sed -E 's/^Inst ([^ ]+) (\[([^]]*)\] )?\(([^ ]+) (.*) \[[^]]*\]\).*$/\1|\3|\4|\5/')"
say "  the ones from a source that isn't Ubuntu's own (by the source's label, not its suite: a PPA's suite is Ubuntu's):"
say "$plan" | awk -F'|' '$2 != "" && $4 !~ /^Ubuntu:/ { print "    " $1 "  " $2 " -> " $3 "  (" $4 ")" }'
# SkyLock's count of security updates: installed packages with a newer version in a security suite, the
# newest of all or not. apt lists every version of a package newest first, the installed one marked "now".
security="$(apt list --upgradable -a 2>/dev/null | awk -F'[/ ]' '
  NF == 0 { passed = 0; next }
  $2 ~ /(^|,)now(,|$)/ { passed = 1; next }
  !passed && $2 ~ /-security/ { waiting[$1] = 1 }
  END { for (name in waiting) print name }' | sort)"
say "  installed packages with a newer version in a security suite (what SkyLock counts): $(say "$security" | grep -c .)"
say "$security" | sed '/^$/d; s/^/    /'
# apt-check's count has these too: packages that aren't installed, which an upgrade would bring in.
arriving="$(say "$plan" | awk -F'|' 'NF && $2 == "" { print $1 "  " $3 "  (" $4 ")" }')"
say "  packages an upgrade would newly install: $(say "$arriving" | grep -c .), from a security suite: $(say "$arriving" | grep -c -e '-security')"
say "$arriving" | grep -e '-security' | sed 's/^/    /'

say
say "== 5. Package sources (apt's lists): address, suite, Origin, Label, and when the copy this server has was published"
# A source apt can no longer refresh (a key that ran out, a label it won't take without being asked) keeps an
# old copy and says nothing: hold the last column against the source itself.
field() { grep -m1 "^$1: " "$2" | cut -d' ' -f2- | tr -d '\r'; }
for release in /var/lib/apt/lists/*InRelease /var/lib/apt/lists/*_Release; do
  [ -e "$release" ] || continue
  base="$(basename "$release")"; base="${base%_InRelease}"; base="${base%_Release}"
  say "  ${base%%_dists_*} | ${base##*_dists_} | $(field Origin "$release") | $(field Label "$release") | $(utc "$(field Date "$release")")"
done
say "  compressed lists: $(ls /var/lib/apt/lists 2>/dev/null | grep -c -E '_Packages\.(lz4|gz|xz|bz2|zst)$')"
say "  where each PHP-FPM came from (apt-cache policy):"
for package in $(dpkg-query -W -f='${db:Status-Abbrev} ${Package}\n' 'php*-fpm' 2>/dev/null | awk '$1 == "ii" { print $2 }'); do
  version="${package#php}"; version="${version%-fpm}"
  [ -n "$version" ] || continue
  apt-cache policy "$package" 2>/dev/null | sed -n '1,3p;/\*\*\*/,+1p' | sed 's/^/    /'
  say "    its process id file setting: $(grep -m1 -E '^;?\s*pid\s*=' "/etc/php/$version/fpm/php-fpm.conf" 2>/dev/null || echo 'not readable')"
done

say
say "== 6. Installed by hand in /usr/local/bin and /usr/local/sbin (no package owns them)"
count=0
for file in /usr/local/bin/* /usr/local/sbin/*; do
  [ -e "$file" ] || continue
  if ! dpkg -S "$file" >/dev/null 2>&1; then count=$((count + 1)); say "  $file"; fi
done
say "  count: $count"
say
say "done"
