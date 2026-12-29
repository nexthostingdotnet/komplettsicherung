#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Richtet eine laufende Test-Instanz als WebDAV-Ziel „andere Nextcloud“ ein und lässt Test-Instanzen der Test-CA vertrauen.
#   bash nc-ziel.sh <ziel-instanz> <instanz> …      (WSL als root, nach ziele-server.sh start)
# Zugang steht nur in $B/nc-ziel.json (root:nc, 0640).
set -euo pipefail
HIER=$(cd "$(dirname "$0")" && pwd)
. "$HIER/../../../../ops/wsl/_gemeinsam.sh"
nur_root
B=${NH_ZIELE:-/srv/nc-dev/ziele-server}
Z=${1:?Aufruf: nc-ziel.sh <ziel-instanz> <instanz> …}; shift
PORT=$(cat "/srv/nc/$Z/port")
OC_PASS=$(zufall 24); export OC_PASS
occ_pw() { (cd "$(nc_pfad "$Z")" && sudo --preserve-env=OC_PASS -u nc php occ "$@"); }
occ "$Z" config:system:set skeletondirectory --value= >/dev/null
for u in zielnutzer zielvoll; do
	occ "$Z" user:delete $u >/dev/null 2>&1 || true
	occ_pw user:add --password-from-env $u >/dev/null
done
# Nextcloud verlangt beim Umbenennen noch einmal den Platz der ganzen Datei, darum mehr als zweimal 17 MiB
occ "$Z" user:setting zielvoll files quota '40 MB' >/dev/null
( umask 077; P=$PORT php -r '$b = "http://localhost:" . getenv("P") . "/remote.php/dav/files/";
	echo json_encode(["adresse" => $b . "zielnutzer", "adresse_voll" => $b . "zielvoll", "nutzer" => "zielnutzer", "nutzer_voll" => "zielvoll", "passwort" => getenv("OC_PASS")]);' > "$B/nc-ziel.json" )
chgrp nc "$B/nc-ziel.json"; chmod 640 "$B/nc-ziel.json"
cp "$B/lauf/tls/ca.crt" /tmp/nh-ziele-ca.crt; chmod 644 /tmp/nh-ziele-ca.crt
for i in "$@"; do occ "$i" security:certificates:import /tmp/nh-ziele-ca.crt; done
rm -f /tmp/nh-ziele-ca.crt
