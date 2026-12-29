<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

/** Mischt die Konfiguration aus der Sicherung mit der dieses Servers (Plan 5.3). */
final class KonfigMischer {
	/** Bleiben vom Server: Datenbank, Pfade, Zwischenspeicher, Adressen, Log, alles rund um Updates und Integrität */
	private const VOM_SERVER = ['installed', 'maintenance', 'datadirectory', 'mysql.utf8mb4', 'mysql.collation', 'sqlite.journal_mode',
		'apps_paths', 'trusted_domains', 'trusted_proxies', 'forwarded_for_headers', 'allowed_admin_ranges', 'logfile', 'loglevel', 'logtimezone',
		'logdateformat', 'log_type', 'log_type_audit', 'logfile_audit', 'log_rotate_size', 'log.condition', 'log_query', 'log.backtrace', 'syslog_tag',
		'syslog_tag_audit', 'tempdirectory', 'updatedirectory', 'cache_path', 'cache_chunk_gc_ttl', 'debug', 'appstoreenabled', 'appstoreurl',
		'appcodechecker', 'config_is_read_only', 'skeletondirectory', 'templatedirectory', 'openssl', 'serverid', 'filelocking.debug',
		'check_data_directory_permissions', 'supportedDatabases', 'version.hide', 'session_save_path', 'profiler', 'csrf.disabled'];
	private const VOM_SERVER_ANFANG = ['db', 'memcache', 'memcached', 'redis', 'overwrite', 'updater.', 'upgrade.', 'integrity.', 'objectstore',
		'htaccess.', 'diagnostics.', 'NC_'];
	/** Ohne diese drei passt nichts zusammen: Passwörter, Freigaben, verschlüsselte Werte, appdata-Ordner */
	public const KERN = ['secret', 'passwordsalt', 'instanceid'];
	private const TIEFE = 10;

	private int $werte = 0;

	/**
	 * @param array<string, mixed> $sicherung alle Dateien der Sicherung, übereinandergelegt
	 * @param array<string, mixed> $server config.php dieses Servers
	 * @param array<string, mixed> $vorgaben weitere Dateien und Umgebungsvariablen dieses Servers
	 * @return array{konfig: array<string, mixed>, ausgelassen: list<string>}
	 * @throws GanzFehler
	 */
	public function mischen(array $sicherung, array $server, array $vorgaben, string $version): array {
		$this->werte = 0;
		foreach (self::KERN as $k) {
			$w = $sicherung[$k] ?? null;
			if (!is_string($w) || $w === '' || strlen($w) > 1024 || preg_match('/[\x00-\x1f]/', $w) === 1) {
				throw new GanzFehler(GanzFehler::KONFIG_INHALT, $k);
			}
			if (array_key_exists($k, $vorgaben) && $vorgaben[$k] !== $w) {
				throw new GanzFehler(GanzFehler::KONFIG_FEST, $k);
			}
		}
		$instanz = $sicherung['instanceid'];
		if (!is_string($instanz) || preg_match('/^[A-Za-z0-9]{3,64}$/D', $instanz) !== 1) {
			throw new GanzFehler(GanzFehler::KONFIG_INHALT, 'instanceid');
		}
		$aus = [];
		$ausgelassen = [];
		/** @var mixed $w */
		foreach ($sicherung as $k => $w) {
			if (self::vomServer($k)) {
				continue;
			}
			if (preg_match('/^[A-Za-z0-9_.\-]{1,100}$/D', $k) !== 1 || !$this->fest($w, 0) || self::fremderPfad($k, $w)) {
				$ausgelassen[] = substr($k, 0, 100);
				continue;
			}
			/** @psalm-suppress MixedAssignment */
			$aus[$k] = $w;
		}
		/** @var mixed $w */
		foreach ($server as $k => $w) {
			if (self::vomServer($k)) {
				/** @psalm-suppress MixedAssignment */
				$aus[$k] = $w;
			}
		}
		// Gehört eine Nextcloud zur selben Kennung, kennt der Webserver noch alte Zwischenspeicher unter diesem Namen
		if (($server['instanceid'] ?? '') === $instanz) {
			$aus['memcache_customprefix'] = 'ks' . bin2hex(random_bytes(4));
		}
		$aus['version'] = $version;
		$aus['installed'] = true;
		$aus['maintenance'] = true;
		$aus['data-fingerprint'] = md5((string)microtime(true) . bin2hex(random_bytes(8)));
		return ['konfig' => $aus, 'ausgelassen' => $ausgelassen];
	}

	private static function vomServer(string $k): bool {
		if (in_array($k, self::VOM_SERVER, true)) {
			return true;
		}
		foreach (self::VOM_SERVER_ANFANG as $a) {
			if (str_starts_with($k, $a)) {
				return true;
			}
		}
		return false;
	}

	/** Pfade zu Programmen und Ordnern nur, wenn es sie hier gibt */
	private static function fremderPfad(string $k, mixed $w): bool {
		return is_string($w) && str_starts_with($w, '/') && preg_match('/(_path|directory|binary|executable|\.path)$/D', $k) === 1 && !@file_exists($w);
	}

	/** Nur Skalare und Listen davon, begrenzt in Tiefe und Zahl */
	private function fest(mixed $w, int $tiefe): bool {
		if (++$this->werte > 20000 || $tiefe > self::TIEFE) {
			return false;
		}
		if (is_array($w)) {
			/** @var mixed $x */
			foreach ($w as $x) {
				if (!$this->fest($x, $tiefe + 1)) {
					return false;
				}
			}
			return true;
		}
		return $w === null || is_scalar($w) && (!is_string($w) || strlen($w) <= 65536);
	}
}
