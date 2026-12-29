<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Echt;

use OCA\Komplettsicherung\Datenbank\DatenbankSicherung;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Rueckholung\Ganz\StandQuelle;

/** Stände als JSON-Dateien, Verzeichnisse als Blöcke der Art „b“; einfache Sicherung einer Test-Nextcloud im Format des Plans */
final class TestStaende implements StandQuelle {
	public function __construct(
		private string $ordner,
		private TestAblage $ablage,
	) {
	}

	#[\Override]
	public function liste(): array {
		$aus = [];
		foreach (array_reverse(glob($this->ordner . '/stand-*.json') ?: []) as $f) {
			$aus[] = ['id' => substr(basename($f, '.json'), 6), 'zeit' => filemtime($f)];
		}
		return $aus;
	}

	#[\Override]
	public function lesen(string $id): array {
		if (preg_match('/^[\w-]+$/D', $id) !== 1) {
			throw new \InvalidArgumentException();
		}
		return json_decode((string)file_get_contents($this->ordner . '/stand-' . $id . '.json'), true, 32, JSON_THROW_ON_ERROR);
	}

	#[\Override]
	public function eintraege(string $baumId): \Generator {
		foreach (json_decode($this->ablage->holen('b', $baumId), true, 8, JSON_THROW_ON_ERROR) as $e) {
			$e['name'] = (string)base64_decode($e['name'], true);
			yield $e;
		}
	}

	public function sichern(DatenbankSicherung $db, Zeitbudget $budget): string {
		$c = \OCP\Server::get(\OCP\IConfig::class);
		$daten = (string)realpath($c->getSystemValueString('datadirectory'));
		$r = $db->schritt($this->ablage, [], $budget);
		$wurzeln = ['daten' => ['pfad' => $daten] + $this->baum($daten, static fn (string $p): bool => preg_match('#^/(komplettsicherung-.*|updater-.*|[^/]*\.log|[^/]*\.db[^/]*|appdata_[^/]+/(preview|js|css|dav-photocache|appstore)|[^/]+/(cache|uploads))$#D', $p) !== 1)];
		$n = 0;
		foreach (\OC::$APPSROOTS as $a) {
			if ($a['writable']) {
				$wurzeln['apps/' . $n++] = ['pfad' => $a['path']] + $this->baum($a['path'], static fn (string $p): bool => !str_starts_with($p, '/.'));
			}
		}
		$wurzeln['themes'] = ['pfad' => \OC::$SERVERROOT . '/themes'] + $this->baum(\OC::$SERVERROOT . '/themes', static fn (string $p): bool => !str_starts_with($p, '/.'));
		$konfig = [];
		foreach (glob(\OC::$configDir . '*.php') ?: [] as $f) {
			$konfig[] = ['name' => basename($f), 'bloecke' => [$this->ablage->ablegen('k', (string)file_get_contents($f))]];
		}
		$id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
		file_put_contents($this->ordner . '/stand-' . $id . '.json', json_encode(['format' => 1, 'zeit' => time(), 'nextcloud_version' => $c->getSystemValueString('version'),
			'app_version' => \OCP\Server::get(\OCP\App\IAppManager::class)->getAppVersion('komplettsicherung'), 'instanceid' => $c->getSystemValueString('instanceid'),
			'db_genau' => $r['genau'], 'wurzeln' => $wurzeln, 'datenbank' => $r['ergebnis'], 'konfiguration' => $konfig, 'vollstaendig' => true], JSON_THROW_ON_ERROR));
		return $id;
	}

	/** @return array{baum: string, groesse: int, zahl: int} */
	private function baum(string $ordner, callable $nehmen, string $rel = ''): array {
		$e = [];
		$groesse = 0;
		$zahl = 0;
		foreach (array_diff(scandir($ordner . $rel) ?: [], ['.', '..']) as $n) {
			$p = $rel . '/' . $n;
			$s = lstat($ordner . $p);
			$art = is_link($ordner . $p) ? 'link' : (is_dir($ordner . $p) ? 'ordner' : 'datei');
			if (!$nehmen($p)) {
				continue;
			}
			$x = ['name' => base64_encode($n), 'art' => $art, 'groesse' => $s['size'], 'mtime' => $s['mtime'], 'rechte' => $s['mode'] & 07777, 'bloecke' => [], 'baum' => null];
			if ($art === 'ordner') {
				$b = $this->baum($ordner, $nehmen, $p);
				$x['baum'] = $b['baum'];
				$groesse += $b['groesse'];
				$zahl += $b['zahl'];
			} elseif ($art === 'datei') {
				$f = fopen($ordner . $p, 'r');
				while (($t = stream_get_contents($f, 1048576)) !== '' && $t !== false) {
					$x['bloecke'][] = $this->ablage->ablegen('d', $t);
				}
				fclose($f);
				$groesse += $s['size'];
				$zahl++;
			}
			$e[] = $x;
		}
		return ['baum' => $this->ablage->ablegen('b', json_encode($e, JSON_THROW_ON_ERROR)), 'groesse' => $groesse, 'zahl' => $zahl];
	}
}
