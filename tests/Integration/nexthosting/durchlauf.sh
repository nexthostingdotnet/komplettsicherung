#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# „Mit Nexthosting verbinden“ gegen eine Attrappe, in der eigenen Instanz ksn1 (Port 8199), auch im Unterordner.
#   bash durchlauf.sh          (WSL als root; vorher einmal: ops/wsl/app-einspielen.sh komplettsicherung ksn1)
# Startet und beendet Instanz und Attrappe (Port 8198) selbst. Nichts geht an das echte nexthosting.net.
set -uo pipefail
HIER=$(cd "$(dirname "$0")" && pwd)
OPS=$(cd "$HIER/../../../../../ops/wsl" && pwd)
. "$OPS/_gemeinsam.sh"
nur_root
INST=ksn1; PORT=8199; APORT=8198
BASIS=$NC_BASIS/$INST
[ "$(cat "$BASIS/port" 2>/dev/null)" = "$PORT" ] || fehler "zuerst: nc-instanz.sh $INST 34.0.6 sqlite $PORT"
D=$(mktemp -d /srv/nc-dev/nexthosting-attrappe.XXXXXX)
APID=; UPID=
ende() {
	bash "$OPS/nc-stop.sh" $INST >/dev/null 2>&1
	for p in $APID $UPID; do kill -- -"$p" 2>/dev/null; done
	occ $INST config:system:delete komplettsicherung_nexthosting_url >/dev/null 2>&1
	rm -rf "$D"
}
trap ende EXIT
for p in $PORT $APORT; do ss -ltn "sport = :$p" | grep -q LISTEN && fehler "Port $p ist belegt"; done

install -m 644 "$HIER/attrappe.php" "$D/attrappe.php"
mkdir "$D/zustand" "$D/wurzel"; ln -s "$BASIS/web" "$D/wurzel/cloud"; chown -R nc:nc "$D"
# eigene Prozessgruppe, damit am Ende auch die Arbeiter von php -S verschwinden
NH_ATTRAPPE_DIR=$D/zustand setsid runuser -u nc -- php -S 127.0.0.1:$APORT "$D/attrappe.php" >/dev/null 2>&1 & APID=$!

cd "$BASIS/web" || exit 1
ohne() { occ $INST "$@" >/dev/null 2>&1; }
ohne config:system:set komplettsicherung_nexthosting_url --value="http://127.0.0.1:$APORT"
ohne config:system:set auth.bruteforce.protection.enabled --type=boolean --value=false
ohne config:system:set loglevel --type=integer --value=1
for u in admin2 nutzer; do
	ohne user:delete $u
	OC_PASS=$(zufall 24); export OC_PASS
	sudo --preserve-env=OC_PASS -u nc php occ user:add --password-from-env $u >/dev/null
	( umask 077; echo "$u $OC_PASS" > "$D/$u.txt" ); unset OC_PASS
done
ohne group:adduser admin admin2
for u in admin admin2; do ohne user:setting "$u" firstrunwizard show 99; done

lauf() { php "$HIER/durchlauf.php" "$1" "$2" "$BASIS" "$D" "http://127.0.0.1:$APORT"; }
setsid runuser -u nc -- env PHP_CLI_SERVER_WORKERS=4 php -d memory_limit=512M -S 127.0.0.1:$PORT -t "$BASIS/web" >/dev/null 2>&1 & UPID=$!
lauf "http://localhost:$PORT" alles; A=$?
kill -- -"$UPID"; sleep 1
setsid runuser -u nc -- env PHP_CLI_SERVER_WORKERS=4 php -d memory_limit=512M -S 127.0.0.1:$PORT -t "$D/wurzel" >/dev/null 2>&1 & UPID=$!
lauf "http://localhost:$PORT/cloud" unterordner; B=$?
exit $((A + B))
