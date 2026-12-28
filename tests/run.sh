#!/usr/bin/env bash
# Tests the Divi adapter, Kit, ActiveCampaign and the free Pro trial on a throwaway WordPress in Docker, over HTTP, with a pretend Divi theme.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD; NET=fsc-test; DB=fsc-db; WEB=fsc-web; VOL=fsc-wp
cleanup() { docker rm -f $DB $WEB >/dev/null 2>&1 || true; docker volume rm $VOL >/dev/null 2>&1 || true; docker network rm $NET >/dev/null 2>&1 || true; }
trap cleanup EXIT; cleanup
MOUNTS=(-v $VOL:/var/www/html -v "$ROOT":/var/www/html/wp-content/plugins/form-sync-core:ro
  -v "$ROOT/tests/env/Divi":/var/www/html/wp-content/themes/Divi:ro -v "$ROOT/tests/env/mu-plugins":/var/www/html/wp-content/mu-plugins:ro)
ENVS=(-e WORDPRESS_DB_HOST=$DB -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp -e WORDPRESS_DEBUG=1
  -e "WORDPRESS_CONFIG_EXTRA=define('WP_DEBUG_LOG',true);define('WP_DEBUG_DISPLAY',false);")
docker network create $NET >/dev/null
docker run -d --name $DB --network $NET -e MARIADB_ROOT_PASSWORD=r -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp mariadb:11 >/dev/null
docker run -d --name $WEB --network $NET "${MOUNTS[@]}" "${ENVS[@]}" wordpress:php8.5-apache >/dev/null
wp() { docker run --rm -i --network $NET --user 33:33 "${MOUNTS[@]}" "${ENVS[@]}" -e HOME=/tmp wordpress:cli-php8.5 wp "$@"; }
for _ in $(seq 60); do docker exec $DB mariadb -h127.0.0.1 -uwp -pwp -e "select 1" wp >/dev/null 2>&1 && docker exec $WEB test -f /var/www/html/wp-config.php && break; sleep 1; done
wp core install --url=http://$WEB --title=T --admin_user=a --admin_password=a --admin_email=a@example.com --skip-email >/dev/null
wp theme activate Divi >/dev/null
wp plugin activate form-sync-core >/dev/null
P=/var/www/html/wp-content/plugins/form-sync-core/tests
IDS=$(wp eval-file $P/setup.php | tail -1)
id() { sed -E "s/.*\"$1\":([0-9]+).*/\1/" <<<"$IDS"; }
FAIL=0; N=0
post() { docker exec $WEB curl -s -o /dev/null "http://localhost/?page_id=$1${3:-}" -H "Host: $WEB" -L --post302 --post301 --data "$2"; }
# expect <name> <post> <data> <form id, or "none"> <text in the fields> [query]
expect() {
  post "$2" "$3" "${6:-}"; local got; got=$(docker exec $WEB php $P/last.php | tail -1)
  [ "$4" = none ] || N=$((N+1))
  if [ "${got%%|*}" = "$N" ] && { [ "$4" = none ] || { [[ "$got" == *"|$4|"* ]] && [[ "$got" == *"$5"* ]]; }; }; then echo "ok   $1"; else echo "FAIL $1: want $N|$4|$5 got $got"; FAIL=1; fi
}
STD='f[name]=Amy&f[email]=amy@example.com&f[message]=Hi'
C=$(id contact); T=$(id two); U=$(id unique); F=$(id footer); G=$(id global); D=$(id divi4)
expect "page form" $C "submit_n=0&$STD" p$C-1 '"message":"Hi"'
expect "failed captcha is not sent" $C "submit_n=0&bad_captcha=1&$STD" none ''
expect "footer form with the same fields" $C "submit_n=1&$STD" p$F-1 Amy
expect "content rendered twice is sent once" $C "submit_n=0,1&$STD" p$C-1 Amy '&twice=1'
expect "first of two forms" $T "submit_n=0&$STD" p$T-1 Amy
expect "second form, numeric field id" $T "submit_n=1&f[email]=amy@example.com&f[7]=Blue" p$T-2 '"7":"Blue"'
expect "same fields, told apart by uniqueId" $U "submit_n=1&$STD" p$U-2 Amy
expect "field hidden by a condition" $C "submit_n=0&f[name]=Amy&f[email]=amy@example.com" p$C-1 '"message":""'
expect "global library form" $(id useglobal) "submit_n=0&f[email]=amy@example.com&f[company]=O'Neil" p$G-1 "O'Neil"
expect "Divi 4 form, quotes not slashed" $D "submit4_n=0&f[name]=O'Neil&f[email]=amy@example.com" p$D-1 "\"O'Neil\""
wp eval-file $P/edits.php "$IDS" || FAIL=1
wp eval-file $P/trial.php || FAIL=1
wp eval-file $P/help.php || FAIL=1
wp eval-file $P/abilities.php || FAIL=1
wp eval-file $P/newsletter.php "$IDS" || FAIL=1
# Saved secrets survive new WordPress salts: update from an older version, two changes, then both copies of the key lost.
new_salts() { docker exec $WEB sed -i -E "s/^(define\( *'([A-Z_]+_(KEY|SALT))',).*/\1 '\2-$(head -c 32 /dev/urandom | base64 | tr -d /+=)' );/" /var/www/html/wp-config.php; } # WordPress ignores values used twice.
for s in old updated new_salts changed new_salts again new_salts lost uninstall; do
  if [ $s = new_salts ]; then new_salts; else wp eval-file $P/secrets.php $s || FAIL=1; fi
done
LOG=$(docker exec $WEB sh -c 'cat /var/www/html/wp-content/debug.log 2>/dev/null' || true)
if grep -q form-sync-core <<<"$LOG"; then echo "FAIL debug.log:"; grep form-sync-core <<<"$LOG" | sort -u | head; FAIL=1; else echo "ok   clean debug.log"; fi
[ $FAIL = 0 ] && echo "All passed" || { echo "Failed"; exit 1; }
