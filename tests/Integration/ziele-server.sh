#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Testserver für die Speicherziele, alle nur auf 127.0.0.1 und ohne Systemdienste (WSL als root):
#   bash ziele-server.sh start | stop
#
#   sshd     2222 (Schlüssel A), 2223 (Schlüssel B: „Host-Schlüssel geändert“)
#   vsftpd   2121 (TLS explizit, kein MLSD), 2122 (ohne TLS), 2990 (TLS implizit)
#   proftpd  2131 (TLS explizit, MLSD), 2132 (abgelaufenes Zertifikat), 2133 (kein Überschreiben)
#   apache   8443 WebDAV + S3 davor, 8444 dasselbe mit abgelaufenem Zertifikat
#   garage   3900 (S3)
#   samba    127.0.0.50:445, 127.0.0.51:445 (kann nicht verschlüsseln, unbekannte Namen werden Gast)
#
# Pakete: openssh-server vsftpd samba smbclient apache2, proftpd entpackt unter $B/proftpd, garage unter $B/s3.
# Zugangsdaten entstehen bei jedem Start neu und stehen nur in $L/zugang.json (root:nc, 0640).
set -euo pipefail
B=${NH_ZIELE:-/srv/nc-dev/ziele-server}
L=$B/lauf
NUTZER=nhziel
[ "$(id -u)" = 0 ] || { echo "nur als root" >&2; exit 1; }

stoppen() {
	local f pid
	for f in "$L"/pid/*; do
		[ -f "$f" ] || continue
		pid=$(tr -dc 0-9 < "$f")
		[ -n "$pid" ] && kill "$pid" 2>/dev/null || true
	done
	sleep 1
	pkill -KILL -u "$NUTZER" 2>/dev/null || true
	for f in konto/voll voll/dav voll/konto voll/ordner; do
		mountpoint -q "$L/$f" 2>/dev/null && umount -l "$L/$f"
	done
	id "$NUTZER" >/dev/null 2>&1 && userdel "$NUTZER" 2>/dev/null || true
	rm -rf "$L"
}

zertifikat() { # zertifikat <name> <openssl-Zeitangaben>
	local n=$1; shift
	openssl req -newkey rsa:2048 -nodes -keyout "$L/tls/$n.key" -out "$L/tls/$n.csr" -subj "/CN=localhost" 2>/dev/null
	openssl x509 -req -in "$L/tls/$n.csr" -CA "$L/tls/ca.crt" -CAkey "$L/tls/ca.key" -CAcreateserial -out "$L/tls/$n.crt" \
		-extfile <(printf 'subjectAltName=DNS:localhost,IP:127.0.0.1') "$@" 2>/dev/null
}

starten() {
	stoppen
	mkdir -p "$L"/{pid,tls,log,dav,dav/lock,voll/dav,voll/konto,voll/ordner,ordner,konto,garage,samba,leer}
	chmod 755 "$B" "$L"
	local pw
	pw=$(openssl rand -hex 16)
	useradd -M -d "$L/konto" -s /bin/bash "$NUTZER"
	printf '%s:%s\n' "$NUTZER" "$pw" | chpasswd
	local uid gid; uid=$(id -u "$NUTZER"); gid=$(id -g "$NUTZER")
	# kleine Platten für „Speicher voll“: eine Datei von 17 MiB passt, die zweite nicht
	mount -t tmpfs -o size=24m,mode=0755,uid="$uid",gid="$gid" tmpfs "$L/voll/konto"
	mount -t tmpfs -o size=24m,mode=0777 tmpfs "$L/voll/dav"
	mount -t tmpfs -o size=24m,mode=0755,uid="$(id -u nc)" tmpfs "$L/voll/ordner"
	chown nc "$L/ordner"
	mkdir "$L/konto/voll"; mount --bind "$L/voll/konto" "$L/konto/voll"
	chown "$NUTZER:$NUTZER" "$L/konto"

	openssl req -x509 -newkey rsa:2048 -nodes -keyout "$L/tls/ca.key" -out "$L/tls/ca.crt" -days 30 -subj "/CN=Test-CA Speicherziele" 2>/dev/null
	zertifikat gut -days 30
	# abgelaufen: „openssl ca“, weil „openssl x509“ in Ubuntu 24.04 kein Anfangsdatum kennt
	openssl req -newkey rsa:2048 -nodes -keyout "$L/tls/alt.key" -out "$L/tls/alt.csr" -subj "/CN=localhost" 2>/dev/null
	: > "$L/tls/index"; mkdir "$L/tls/neu"
	printf '[ca]\ndefault_ca=x\n[x]\ndatabase=%s\nnew_certs_dir=%s\nrand_serial=yes\ndefault_md=sha256\npolicy=p\nx509_extensions=e\n[p]\ncommonName=supplied\n[e]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\n' "$L/tls/index" "$L/tls/neu" > "$L/tls/ca.conf"
	openssl ca -batch -config "$L/tls/ca.conf" -cert "$L/tls/ca.crt" -keyfile "$L/tls/ca.key" -in "$L/tls/alt.csr" -out "$L/tls/alt.crt" -notext \
		-startdate 20200101000000Z -enddate 20200201000000Z 2>/dev/null
	chmod 600 "$L"/tls/*.key

	# --- SFTP
	ssh-keygen -q -t ed25519 -N '' -f "$L/tls/host_a"; ssh-keygen -q -t ed25519 -N '' -f "$L/tls/host_b"
	ssh-keygen -q -t ed25519 -N 'kenn wort' -f "$L/tls/client"
	cp "$L/tls/client.pub" "$L/tls/erlaubt"; chmod 644 "$L/tls/erlaubt"
	mkdir -p /run/sshd
	local s
	for s in a:2222 b:2223; do
		cat > "$L/sshd_${s%%:*}.conf" <<-X
			ListenAddress 127.0.0.1
			Port ${s##*:}
			HostKey $L/tls/host_${s%%:*}
			PidFile $L/pid/sshd_${s%%:*}
			AuthorizedKeysFile $L/tls/erlaubt
			StrictModes no
			MaxStartups 100
			UsePAM no
			PasswordAuthentication yes
			AllowUsers $NUTZER
			Subsystem sftp internal-sftp
			ForceCommand internal-sftp
		X
		/usr/sbin/sshd -f "$L/sshd_${s%%:*}.conf" -E "$L/log/sshd"
	done

	# --- FTP: vsftpd
	printf 'auth required pam_unix.so\naccount required pam_unix.so\n' > /etc/pam.d/nhziel-ftp
	vsftpd_starten tls 2121 41000 $'ssl_enable=YES\nforce_local_logins_ssl=YES\nforce_local_data_ssl=YES'
	vsftpd_starten offen 2122 41500 'ssl_enable=NO'
	vsftpd_starten implizit 2990 42000 $'ssl_enable=YES\nimplicit_ssl=YES\nforce_local_logins_ssl=YES\nforce_local_data_ssl=YES'
	# --- FTP: proftpd
	printf '%s:%s:%s:%s::%s:/bin/bash\n' "$NUTZER" "$(openssl passwd -6 "$pw")" "$uid" "$gid" "$L/konto" > "$L/tls/ftp.passwd"
	chmod 600 "$L/tls/ftp.passwd"
	proftpd_starten gut 2131 40200 gut on
	proftpd_starten alt 2132 40220 alt on
	proftpd_starten fest 2133 40240 gut off

	# --- WebDAV und TLS vor S3
	printf '%s:%s\n' "$NUTZER" "$(openssl passwd -apr1 "$pw")" > "$L/tls/htpasswd"; chmod 644 "$L/tls/htpasswd"
	mkdir "$L/dav/daten"; chown -R www-data "$L/dav"
	{
		cat <<-X
			ServerRoot /usr/lib/apache2
			ServerName localhost
			PidFile $L/pid/apache
			ErrorLog $L/log/apache
			User www-data
			Group www-data
			$(for m in mpm_event authn_core authn_file authz_core authz_user auth_basic dav dav_fs alias ssl proxy proxy_http mime setenvif; do echo "LoadModule ${m}_module modules/mod_$m.so"; done)
			TypesConfig /etc/mime.types
			DavLockDB $L/dav/lock/lock
			DocumentRoot $L/leer
			SSLSessionCache none
			Alias /dav $L/dav/daten
			Alias /voll $L/voll/dav
			<Location /dav>
				Dav On
			</Location>
			<Location /voll>
				Dav On
			</Location>
			<LocationMatch "^/(dav|voll)">
				AuthType Basic
				AuthName Test
				AuthUserFile $L/tls/htpasswd
				Require valid-user
			</LocationMatch>
			ProxyPreserveHost On
			Redirect 302 /umleitung https://127.0.0.1:8444/dav
			ProxyPass /umleitung !
			ProxyPass /dav !
			ProxyPass /voll !
			ProxyPass / http://127.0.0.1:3900/ nocanon
			AllowEncodedSlashes NoDecode
		X
		for s in gut:8443 alt:8444; do
			cat <<-X
				Listen 127.0.0.1:${s##*:}
				<VirtualHost 127.0.0.1:${s##*:}>
					SSLEngine on
					SSLCertificateFile $L/tls/${s%%:*}.crt
					SSLCertificateKeyFile $L/tls/${s%%:*}.key
				</VirtualHost>
			X
		done
	} > "$L/apache.conf"
	/usr/sbin/apache2 -f "$L/apache.conf" -k start

	# --- S3: garage
	cat > "$L/garage.toml" <<-X
		metadata_dir = "$L/garage/meta"
		data_dir = "$L/garage/data"
		db_engine = "sqlite"
		replication_factor = 1
		rpc_bind_addr = "127.0.0.1:3901"
		rpc_public_addr = "127.0.0.1:3901"
		rpc_secret = "$(openssl rand -hex 32)"
		[s3_api]
		s3_region = "garage"
		api_bind_addr = "127.0.0.1:3900"
		root_domain = ".localhost"
	X
	chmod 600 "$L/garage.toml"
	"$B/s3/garage" -c "$L/garage.toml" server > "$L/log/garage" 2>&1 &
	echo $! > "$L/pid/garage"
	G() { "$B/s3/garage" -c "$L/garage.toml" "$@" 2>/dev/null; }
	for _ in $(seq 40); do G status >/dev/null && break; sleep 0.25; done
	G layout assign -z a -c 5G "$(G node id -q | cut -d@ -f1)" >/dev/null
	G layout apply --version 1 >/dev/null
	local kid ksec aus
	aus=$(G key create test); kid=$(sed -n 's/^Key ID: *//p' <<< "$aus"); ksec=$(sed -n 's/^Secret key: *//p' <<< "$aus")
	aus=$(G key create nurlesen); local lid lsec; lid=$(sed -n 's/^Key ID: *//p' <<< "$aus"); lsec=$(sed -n 's/^Secret key: *//p' <<< "$aus")
	for s in eimer eimer2 klein; do G bucket create $s >/dev/null; G bucket allow --read --write $s --key test >/dev/null; G bucket allow --read $s --key nurlesen >/dev/null; done
	G bucket set-quotas --max-size 24MiB klein >/dev/null

	# --- SMB
	cat > "$L/smb.conf" <<-X
		[global]
		interfaces = 127.0.0.50/8
		bind interfaces only = yes
		smb ports = 445
		disable netbios = yes
		security = user
		server min protocol = SMB2
		private dir = $L/samba
		lock directory = $L/samba
		state directory = $L/samba
		cache directory = $L/samba
		pid directory = $L/samba
		ncalrpc dir = $L/samba/ncalrpc
		log file = $L/log/samba
		load printers = no
		disable spoolss = yes
		[daten]
		path = $L/konto
		read only = no
		valid users = $NUTZER
		[voll]
		path = $L/konto/voll
		read only = no
		valid users = $NUTZER
		[lesen]
		path = $L/konto
		read only = yes
		valid users = $NUTZER
	X
	printf '%s\n%s\n' "$pw" "$pw" | smbpasswd -c "$L/smb.conf" -s -a "$NUTZER" >/dev/null
	/usr/sbin/smbd -D -s "$L/smb.conf"
	cp "$L/samba/smbd.pid" "$L/pid/smbd" 2>/dev/null || { sleep 1; cp "$L/samba/smbd.pid" "$L/pid/smbd"; }
	mkdir "$L/samba2"; cp "$L"/samba/*.tdb "$L/samba2/"
	sed -e "s#127.0.0.50#127.0.0.51#; s#$L/samba\$#$L/samba2#; s#$L/samba/#$L/samba2/#" \
		-e 's/^\([[:space:]]*\)security = user/&\n\1map to guest = Bad User\n\1server smb encrypt = off/' -e 's/^\([[:space:]]*\)valid users = .*/\1guest ok = yes/' "$L/smb.conf" > "$L/smb2.conf"
	/usr/sbin/smbd -D -s "$L/smb2.conf"
	for _ in $(seq 20); do [ -s "$L/samba2/smbd.pid" ] && break; sleep 0.1; done; cp "$L/samba2/smbd.pid" "$L/pid/smbd2"

	( umask 077; NUTZER=$NUTZER PW=$pw KID=$kid KSEC=$ksec LID=$lid LSEC=$lsec L=$L php -r '
		$e = getenv();
		echo json_encode(["nutzer" => $e["NUTZER"], "passwort" => $e["PW"], "s3_id" => $e["KID"], "s3_geheim" => $e["KSEC"],
			"lesen_id" => $e["LID"], "lesen_geheim" => $e["LSEC"], "schluessel" => file_get_contents($e["L"] . "/tls/client"), "kennwort" => "kenn wort", "ordner" => $e["L"]]);
	' > "$L/zugang.json" )
	chgrp nc "$L/zugang.json"; chmod 640 "$L/zugang.json"
	sleep 1
	ss -ltn | awk '{print $4}' | grep -E '^127\.0\.0\.(1:(2222|2223|2121|2122|2990|2131|2132|2133|8443|8444|3900)|5[01]:445)$' | sort | tr '\n' ' '; echo
}

vsftpd_starten() { # name port passiv-ab zusatz
	cat > "$L/vsftpd_$1.conf" <<-X
		listen=YES
		listen_address=127.0.0.1
		listen_port=$2
		background=NO
		anonymous_enable=NO
		local_enable=YES
		write_enable=YES
		local_umask=077
		pam_service_name=nhziel-ftp
		secure_chroot_dir=$L/leer
		pasv_min_port=$3
		pasv_max_port=$(($3 + 499))
		seccomp_sandbox=NO
		rsa_cert_file=$L/tls/gut.crt
		rsa_private_key_file=$L/tls/gut.key
		require_ssl_reuse=NO
		$4
	X
	sed -i 's/^\t*//' "$L/vsftpd_$1.conf"
	/usr/sbin/vsftpd "$L/vsftpd_$1.conf" > "$L/log/vsftpd_$1" 2>&1 &
	echo $! > "$L/pid/vsftpd_$1"
}

proftpd_starten() { # name port passiv-ab zertifikat ueberschreiben
	cat > "$L/proftpd_$1.conf" <<-X
		ServerType standalone
		DefaultAddress 127.0.0.1
		SocketBindTight on
		Port $2
		PassivePorts $3 $(($3 + 19))
		UseIPv6 off
		User $NUTZER
		Group $NUTZER
		PidFile $L/pid/proftpd_$1
		ScoreboardFile $L/leer/score_$1
		SystemLog $L/log/proftpd_$1
		ModulePath $B/proftpd/usr/lib/proftpd
		LoadModule mod_tls.c
		AuthOrder mod_auth_file.c
		AuthUserFile $L/tls/ftp.passwd
		RequireValidShell off
		Umask 077
		AllowOverwrite $5
		TLSEngine on
		TLSRequired on
		TLSOptions NoSessionReuseRequired
		TLSRSACertificateFile $L/tls/$4.crt
		TLSRSACertificateKeyFile $L/tls/$4.key
	X
	"$B/proftpd/usr/sbin/proftpd" -c "$L/proftpd_$1.conf" > "$L/log/proftpd_$1.start" 2>&1 || { cat "$L/log/proftpd_$1.start" >&2; return 1; }
}

case "${1:-}" in
	start) starten ;;
	stop) stoppen; rm -f /etc/pam.d/nhziel-ftp ;;
	*) echo "Aufruf: ziele-server.sh start|stop" >&2; exit 2 ;;
esac
