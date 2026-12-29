#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Spielt den Kern samt Testklassen (Ordner als Speicher, einfache Datenbank-Attrappe) in eine Wegwerf-Instanz ein.
#   ops/wsl/im-wt.sh apps/komplettsicherung/tests/Integration/einspielen.sh <instanz>
set -euo pipefail
I=${1:?Instanz fehlt}
[[ "$I" =~ ^ks[0-9]+$ ]] || { echo "nur eigene Instanzen ks1, ks2, …" >&2; exit 1; }
HIER=$(cd "$(dirname "$0")" && pwd); QUELLE=$(cd "$HIER/../.." && pwd)
B=/srv/nc/$I; Z=$B/web/custom_apps/komplettsicherung
als() { runuser -u nc -- "$@"; }
install -d -o nc -g nc -m 700 "$B/ziel" "$B/ziel-notfall" "$B/werkzeug"
als mkdir -p "$Z"
als rsync -a --delete --no-owner --no-group --exclude=node_modules/ --exclude=/src/ --exclude=/tests/ --exclude=/vendor-bin/ --exclude=.git/ \
	--exclude='*.cache' --exclude=/lib/Ziel/ZielFabrik.php --exclude=/lib/Datenbank/ "$QUELLE/" "$Z/"
als mkdir -p "$Z/lib/Datenbank"
als cp "$HIER/klassen/ZielFabrik.php" "$Z/lib/Ziel/"
als cp "$HIER/klassen/DatenbankSicherung.php" "$Z/lib/Datenbank/"
als cp "$HIER/helfer.php" "$B/werkzeug/"
cd "$B/web"
als php occ app:enable komplettsicherung
