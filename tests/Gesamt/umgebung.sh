#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Eigene Server und Instanzen für den Gesamttest (WSL als root). Nichts davon teilt sich etwas mit anderen Testumgebungen:
#   umgebung.sh start | stop                                 MariaDB (nur Socket), S3 (Garage 8207), Störer davor (8208), SFTP (8209)
#   umgebung.sh mehr                                        dazu FTPS (proftpd, 127.0.0.1:8210, eigene Test-CA in $K/tls/ca.crt) und SMB (127.0.0.78:445), Konto wie bei SFTP
#   umgebung.sh instanz <ksg1..4> <version> <mariadb|pgsql|sqlite>   frische leere Nextcloud, eine vorhandene wird ersetzt
#   umgebung.sh app <ksg1..4>                                App aus der Arbeitskopie einspielen und einschalten
#   umgebung.sh weg <ksg1..4>                                Instanz samt Datenbank löschen
#   umgebung.sh web <ksg1..4> an|aus                         Webserver (php -S mit 4 Prozessen) auf 8203 bis 8206
# Zugangsdaten entstehen zufällig und stehen nur in $K/zugang.json (root:nc, 0640).
set -euo pipefail
K=/srv/nc-dev/ksg
GARAGE=/srv/nc-dev/ziele-server/s3/garage
PROFTPD=/srv/nc-dev/ziele-server/proftpd
HIER=$(cd "$(dirname "$0")" && pwd)
OPS=$(cd "$HIER/../../../../ops/wsl" && pwd)
ARBEIT=${NC_ARBEIT:-/srv/nc-dev/wt-sicherung-gesamttest}
SOCK=$K/run/mysql.sock
[ "$(id -u)" = 0 ] || { echo "nur als root" >&2; exit 1; }
name_pruefen() { [[ "${1:-}" =~ ^ksg[1-4]$ ]] || { echo "nur ksg1 bis ksg4" >&2; exit 1; }; PORT=$((8202 + ${1#ksg})); B=/srv/nc/$1; WEB=$B/web; }
laeuft() { [ -f "$K/pid/$1" ] && kill -0 "$(cat "$K/pid/$1")" 2>/dev/null; }
sql() { mariadb --no-defaults -S "$SOCK" -u root "$@"; }
zufall() { openssl rand -hex 12; }
occ() { (cd "$WEB" && runuser -u nc -- php -d memory_limit=512M occ "$@"); }

starten() {
	mkdir -p "$K"/{pid,log,garage,sftp}; install -d -o nc -g nc -m 700 "$K/not" "$K/ordner"; install -d -o mysql -g mysql -m 755 "$K/run"
	chmod 755 "$K"
	if [ ! -d "$K/mysql/mysql" ]; then
		install -d -o mysql -g mysql -m 700 "$K/mysql"
		mariadb-install-db --no-defaults --user=mysql --datadir="$K/mysql" --auth-root-authentication-method=socket >/dev/null
	fi
	if ! laeuft mysql; then
		setsid mariadbd --no-defaults --user=mysql --datadir="$K/mysql" --socket="$SOCK" --pid-file="$K/mysql/pid" --skip-networking \
			--innodb-buffer-pool-size=256M --innodb-flush-log-at-trx-commit=2 --transaction-isolation=READ-COMMITTED --character-set-server=utf8mb4 --max-connections=100 >"$K/log/mysql" 2>&1 < /dev/null &
		echo $! > "$K/pid/mysql"
		for _ in $(seq 60); do sql -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.5; done
	fi
	if ! laeuft garage; then
		if [ ! -f "$K/garage.toml" ]; then
			cat > "$K/garage.toml" <<-X
				metadata_dir = "$K/garage/meta"
				data_dir = "$K/garage/data"
				db_engine = "sqlite"
				replication_factor = 1
				rpc_bind_addr = "127.0.0.77:8207"
				rpc_public_addr = "127.0.0.77:8207"
				rpc_secret = "$(openssl rand -hex 32)"
				[s3_api]
				s3_region = "garage"
				api_bind_addr = "127.0.0.1:8207"
				root_domain = ".localhost"
			X
			chmod 600 "$K/garage.toml"
		fi
		setsid "$GARAGE" -c "$K/garage.toml" server > "$K/log/garage" 2>&1 < /dev/null &
		echo $! > "$K/pid/garage"
		for _ in $(seq 60); do G status >/dev/null && break; sleep 0.25; done
		if [ ! -f "$K/zugang.json" ]; then
			G layout assign -z a -c 20G "$(G node id -q | cut -d@ -f1)" >/dev/null
			G layout apply --version 1 >/dev/null
			local aus kid ksec e
			aus=$(G key create ksg); kid=$(sed -n 's/^Key ID: *//p' <<< "$aus"); ksec=$(sed -n 's/^Secret key: *//p' <<< "$aus")
			for e in a b c d voll; do G bucket create "eimer-$e" >/dev/null; G bucket allow --read --write "eimer-$e" --key ksg >/dev/null; done
			G bucket set-quotas --max-size 40MiB eimer-voll >/dev/null
			ssh-keygen -q -t ed25519 -N '' -f "$K/sftp/host"
			id ksgziel >/dev/null 2>&1 || useradd -M -d "$K/sftp/konto" -s /usr/sbin/nologin ksgziel
			local pw; pw=$(zufall); echo "ksgziel:$pw" | chpasswd
			install -d -o ksgziel -g ksgziel -m 700 "$K/sftp/konto"
			( umask 027; printf '{"s3_id":"%s","s3_geheim":"%s","sftp_nutzer":"ksgziel","sftp_passwort":"%s"}\n' "$kid" "$ksec" "$pw" > "$K/zugang.json" ); chgrp nc "$K/zugang.json"
		fi
	fi
	if ! laeuft stoerer; then
		install -o root -g root -m 644 "$HIER/stoerer.mjs" "$K/stoerer.mjs"
		[ -f "$K/stoerung.json" ] || echo '{}' > "$K/stoerung.json"
		chown nc "$K/stoerung.json"
		setsid runuser -u nc -- node "$K/stoerer.mjs" 8208 8207 "$K/stoerung.json" > "$K/log/stoerer" 2>&1 < /dev/null &
		echo $! > "$K/pid/stoerer"
	fi
	if ! laeuft sshd; then
		mkdir -p /run/sshd
		printf 'ListenAddress 127.0.0.1\nPort 8209\nHostKey %s\nPidFile %s\nStrictModes no\nUsePAM no\nPasswordAuthentication yes\nMaxStartups 100\nAllowUsers ksgziel\nSubsystem sftp internal-sftp\nForceCommand internal-sftp\n' \
			"$K/sftp/host" "$K/pid/sshd" > "$K/sshd.conf"
		/usr/sbin/sshd -f "$K/sshd.conf" -E "$K/log/sshd"
	fi
	sleep 0.5
	ss -ltn | grep -oE '127\.0\.0\.1:820[0-9]' | sort | tr '\n' ' '; echo "MariaDB $(sql -Nse 'SELECT version()')"
}
mehr() {
	local pw uid gid; pw=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["sftp_passwort"];' "$K/zugang.json"); uid=$(id -u ksgziel); gid=$(id -g ksgziel)
	mkdir -p "$K"/{tls,leer,samba}
	if [ ! -f "$K/tls/gut.crt" ]; then
		openssl req -x509 -newkey rsa:2048 -nodes -keyout "$K/tls/ca.key" -out "$K/tls/ca.crt" -days 30 -subj "/CN=Test-CA Gesamttest" 2>/dev/null
		openssl req -newkey rsa:2048 -nodes -keyout "$K/tls/gut.key" -out "$K/tls/gut.csr" -subj "/CN=localhost" 2>/dev/null
		openssl x509 -req -in "$K/tls/gut.csr" -CA "$K/tls/ca.crt" -CAkey "$K/tls/ca.key" -CAcreateserial -out "$K/tls/gut.crt" -extfile <(printf 'subjectAltName=DNS:localhost,IP:127.0.0.1') -days 30 2>/dev/null
		chmod 600 "$K"/tls/*.key; chmod 644 "$K/tls/ca.crt"
	fi
	if ! laeuft proftpd; then
		printf 'ksgziel:%s:%s:%s::%s:/bin/bash\n' "$(openssl passwd -6 -stdin <<< "$pw")" "$uid" "$gid" "$K/sftp/konto" > "$K/tls/ftp.passwd"; chmod 600 "$K/tls/ftp.passwd"
		cat > "$K/proftpd.conf" <<-X
			ServerType standalone
			DefaultAddress 127.0.0.1
			SocketBindTight on
			Port 8210
			PassivePorts 40300 40339
			UseIPv6 off
			User ksgziel
			Group ksgziel
			PidFile $K/pid/proftpd
			ScoreboardFile $K/leer/score
			SystemLog $K/log/proftpd
			ModulePath $PROFTPD/usr/lib/proftpd
			LoadModule mod_tls.c
			AuthOrder mod_auth_file.c
			AuthUserFile $K/tls/ftp.passwd
			RequireValidShell off
			Umask 077
			AllowOverwrite on
			TLSEngine on
			TLSRequired on
			TLSOptions NoSessionReuseRequired
			TLSRSACertificateFile $K/tls/gut.crt
			TLSRSACertificateKeyFile $K/tls/gut.key
		X
		"$PROFTPD/usr/sbin/proftpd" -c "$K/proftpd.conf" > "$K/log/proftpd.start" 2>&1 || { cat "$K/log/proftpd.start" >&2; return 1; }
	fi
	if ! laeuft smbd; then
		printf '[global]\ninterfaces = 127.0.0.78/8\nbind interfaces only = yes\nsmb ports = 445\ndisable netbios = yes\nsecurity = user\nserver min protocol = SMB2\nprivate dir = %s\nlock directory = %s\nstate directory = %s\ncache directory = %s\npid directory = %s\nncalrpc dir = %s/ncalrpc\nlog file = %s\nload printers = no\ndisable spoolss = yes\n[daten]\npath = %s\nread only = no\nvalid users = ksgziel\n' \
			"$K/samba" "$K/samba" "$K/samba" "$K/samba" "$K/samba" "$K/samba" "$K/log/samba" "$K/sftp/konto" > "$K/smb.conf"
		printf '%s\n%s\n' "$pw" "$pw" | smbpasswd -c "$K/smb.conf" -s -a ksgziel >/dev/null
		/usr/sbin/smbd -D -s "$K/smb.conf"
		for _ in $(seq 20); do [ -s "$K/samba/smbd.pid" ] && break; sleep 0.1; done; tr -dc 0-9 < "$K/samba/smbd.pid" > "$K/pid/smbd"
	fi
	sleep 0.5; ss -ltn | grep -oE '127\.0\.0\.(1:8210|78:445)' | sort | tr '\n' ' '; echo
}
G() { "$GARAGE" -c "$K/garage.toml" "$@" 2>/dev/null; }

stoppen() {
	local p
	for p in 1 2 3 4; do web "ksg$p" aus; done
	for p in stoerer garage sshd proftpd smbd mysql; do laeuft "$p" && kill "$(cat "$K/pid/$p")" && echo "$p gestoppt"; done || true
	for _ in $(seq 40); do laeuft mysql || break; sleep 0.25; done
	rm -f "$K"/pid/*
}

web() {
	name_pruefen "$1"
	if [ -f "$B/server.pid" ]; then kill -- "-$(cat "$B/server.pid")" 2>/dev/null || true; rm -f "$B/server.pid"; sleep 0.3; fi
	[ "$2" = an ] || return 0
	PHP_CLI_SERVER_WORKERS=4 setsid runuser -u nc -- php -d memory_limit=512M -S "127.0.0.1:$PORT" -t "$WEB" > "$B/server.log" 2>&1 < /dev/null &
	echo $! > "$B/server.pid"
	for _ in $(seq 50); do curl -fsS "http://127.0.0.1:$PORT/status.php" 2>/dev/null && { echo; return 0; }; sleep 0.2; done
	echo "keine Antwort auf $PORT" >&2; return 1
}

weg() {
	name_pruefen "$1"
	web "$1" aus
	local db; db=$(cat "$B/db" 2>/dev/null || true)
	if [ "$db" = pgsql ]; then runuser -u postgres -- psql -q -c "DROP DATABASE IF EXISTS nc_$1" -c "DROP ROLE IF EXISTS nc_$1" 2>/dev/null; fi
	if [ "$db" = mariadb ]; then sql -e "DROP DATABASE IF EXISTS nc_$1; DROP USER IF EXISTS 'nc_$1'@'localhost'"; fi
	rm -rf "${B:?}"
}

instanz() {
	name_pruefen "$1"; local version=$2 db=$3 pw dbpw args
	[ ! -d "$B" ] || weg "$1"
	install -d -o nc -g nc -m 750 "$B" "$WEB" "$B/daten"
	runuser -u nc -- tar -xf "$K/vorlage-$version.tar" -C "$WEB" 2>/dev/null || {
		bzip2 -dc "/srv/nc/_cache/nextcloud-$version.tar.bz2" > "$K/vorlage-$version.tar"
		runuser -u nc -- tar -xf "$K/vorlage-$version.tar" -C "$WEB"
	}
	mv "$WEB"/nextcloud/* "$WEB"/nextcloud/.[a-z]* "$WEB"/; rmdir "$WEB/nextcloud"
	install -d -o nc -g nc "$WEB/custom_apps"
	echo "$PORT" > "$B/port"; echo "$db" > "$B/db"
	pw=$(zufall); dbpw=$(zufall)
	( umask 027; printf 'admin %s\n' "$pw" > "$B/zugang.txt" ); chgrp nc "$B/zugang.txt"
	args=(--database=sqlite)
	case "$db" in
		mariadb)
			sql -e "CREATE DATABASE nc_$1 CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; CREATE USER 'nc_$1'@'localhost' IDENTIFIED BY '$dbpw'; GRANT ALL ON nc_$1.* TO 'nc_$1'@'localhost'"
			args=(--database=mysql --database-name="nc_$1" --database-user="nc_$1" --database-pass="$dbpw" --database-host="localhost:$SOCK") ;;
		pgsql)
			systemctl start postgresql
			runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -c "CREATE ROLE nc_$1 LOGIN PASSWORD '$dbpw'" -c "CREATE DATABASE nc_$1 OWNER nc_$1" -c "ALTER ROLE nc_$1 SET synchronous_commit = off"
			args=(--database=pgsql --database-name="nc_$1" --database-user="nc_$1" --database-pass="$dbpw" --database-host=localhost) ;;
	esac
	occ maintenance:install -n "${args[@]}" --admin-user=admin --admin-pass="$pw" --data-dir="$B/daten" | tail -1
	runuser -u nc -- php "$OPS/nc-einstellen.php" "$WEB/config/config.php" "$WEB" "$PORT"
	occ background:cron >/dev/null
	occ config:system:set default_timezone --value=Europe/Berlin >/dev/null
	occ config:system:set auth.bruteforce.protection.enabled --type=boolean --value=false >/dev/null
	occ config:app:set --value=no --type=boolean core enable_dns_check >/dev/null 2>&1 || true
	echo "$1: Nextcloud $version, $db, Port $PORT"
}

app() {
	name_pruefen "$1"
	local z=$WEB/custom_apps/komplettsicherung
	runuser -u nc -- mkdir -p "$z"
	runuser -u nc -- rsync -a --delete --no-owner --no-group --exclude=node_modules/ --exclude=/src/ --exclude=/tests/ --exclude=/vendor-bin/ --exclude=/l10n-quelle/ --exclude='*.cache' \
		"$ARBEIT/apps/komplettsicherung/" "$z/"
	occ app:enable komplettsicherung
}

case "${1:-}" in
	start) starten ;;
	mehr) mehr ;;
	stop) stoppen ;;
	instanz) instanz "$2" "$3" "$4" ;;
	app) app "$2" ;;
	weg) weg "$2" ;;
	web) web "$2" "$3" ;;
	*) sed -n '5,13p' "$0" >&2; exit 2 ;;
esac
