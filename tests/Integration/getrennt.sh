#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Der Testserver (ziele-server.sh) beendet die Sitzung mitten im Schreiben:
#   bash getrennt.sh <instanz-ordner> <ziel>        (WSL als root)
# Beendet werden nur Sitzungsprozesse der eigenen Testserver, erkannt am Elternprozess aus $L/pid.
set -uo pipefail
L=${NH_ZIELE:-/srv/nc-dev/ziele-server}/lauf
case "$2" in
	s3) DIENST=apache; WARTEN=1.2 ;; # erst nach der Prüfsumme über den Inhalt wird gesendet
	webdav) DIENST=apache ;;
	sftp*) DIENST=sshd_a ;;
	ftp-vsftpd) DIENST=vsftpd_tls ;;
	ftp-proftpd) DIENST=proftpd_gut ;;
	smb) DIENST=smbd ;;
	*) echo "nicht für $2" >&2; exit 2 ;;
esac
sudo -u nc php -d memory_limit=1G "$(dirname "$0")/ziele.php" "$1" --getrennt "$2" | while IFS= read -r zeile; do
	if [ "$zeile" = los ]; then
		sleep "${NH_WARTEN:-${WARTEN:-0.1}}"
		for p in $(pgrep -P "$(tr -dc 0-9 < "$L/pid/$DIENST")"); do pkill -KILL -P "$p"; kill -KILL "$p"; done 2>/dev/null
	else
		echo "$zeile"
	fi
done
exit "${PIPESTATUS[0]}"
