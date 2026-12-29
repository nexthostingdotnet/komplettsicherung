<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\BackgroundJob\WiederherstellenJob;
use OCA\Komplettsicherung\Datenbank\Einspielort;
use OCA\Komplettsicherung\Datenbank\Feld;
use OCA\Komplettsicherung\Datenbank\Tabelle;
use OCA\Komplettsicherung\Datenbank\Verbindung;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCP\IAppConfig;
use OCP\Security\ICrypto;

/**
 * Passt die eingespielten Tabellen an diesen Server an, bevor sie an ihren Platz kommen: Ort des Datenverzeichnisses,
 * Hintergrundaufgaben und die eigene App, die danach eingeschaltet und mit demselben Speicher verbunden sein muss.
 */
final class Nacharbeit {
	/** Kennzeichen, mit dem Nextcloud vertrauliche Einstellungen in der Datenbank markiert */
	private const VERSCHLUESSELT = '$AppConfigEncryption$';
	private const GEHEIMTEXT = '/^[0-9a-f]+\|[0-9a-f]+\|[0-9a-f]+(\|\d)?$/D';

	public function __construct(
		private VerbindungFabrik $fabrik,
		private ICrypto $crypto,
	) {
	}

	/**
	 * @param array<string, Tabelle> $tabellen aus der Sicherung
	 * @param list<string> $alteOrdner Datenverzeichnis, wie es in der Sicherung heißt
	 * @param string $geheimnis „secret“ aus der Sicherung
	 * @param bool $alleAbmelden Sitzungen, App-Passwörter und angemeldete Anwendungen verwerfen
	 */
	public function anpassen(Einspielort $ort, array $tabellen, array $alteOrdner, string $neuerOrdner, #[\SensitiveParameter] string $geheimnis, bool $alleAbmelden = false): void {
		$jetzt = $this->fabrik->neu();
		$jetzt->sitzung(false);
		$appconfig = $jetzt->maskiert($jetzt->praefix . 'appconfig');
		$eigene = $jetzt->zeilen('SELECT * FROM ' . $appconfig . ' WHERE appid = ?', [Application::APP_ID]);
		$modus = $jetzt->wert('SELECT configvalue FROM ' . $appconfig . " WHERE appid = 'core' AND configkey = 'backgroundjobs_mode'");
		$jetzt->schliessen();

		$db = $ort->oeffnen();
		$db->beginnen();
		if (isset($tabellen['storages'])) {
			$this->speicherort($db, $ort->ort($db, 'storages'), $alteOrdner, $neuerOrdner);
		}
		if (isset($tabellen['jobs'])) {
			$jobs = $ort->ort($db, 'jobs');
			// Eine Reservierung aus der Sicherung hielte den Auftrag sonst zwölf Stunden an
			if ($this->hat($tabellen['jobs'], 'reserved_at')) {
				$db->ausfuehren('UPDATE ' . $jobs . ' SET reserved_at = 0');
			}
			if ($this->hat($tabellen['jobs'], 'class')) {
				$db->ausfuehren('DELETE FROM ' . $jobs . ' WHERE class = ?', [WiederherstellenJob::class]);
			}
		}
		if ($alleAbmelden) {
			foreach (['authtoken', 'oauth2_access_tokens'] as $t) {
				if (isset($tabellen[$t])) {
					$db->ausfuehren('DELETE FROM ' . $ort->ort($db, $t));
				}
			}
			if (isset($tabellen['preferences'])) {
				// „Angemeldet bleiben“
				$db->ausfuehren('DELETE FROM ' . $ort->ort($db, 'preferences') . " WHERE appid = 'login_token'");
			}
		}
		// Vorschaubilder sind nicht in der Sicherung. Ohne diese Zeilen erzeugt Nextcloud sie bei Bedarf neu
		foreach (['preview_versions', 'previews', 'preview_locations'] as $t) {
			if (isset($tabellen[$t])) {
				$db->ausfuehren('DELETE FROM ' . $ort->ort($db, $t));
			}
		}
		if (isset($tabellen['appconfig'])) {
			$ziel = $ort->ort($db, 'appconfig');
			$this->eigeneEinstellungen($db, $tabellen['appconfig'], $ziel, $eigene, $geheimnis);
			$wo = " WHERE appid = 'core' AND configkey = 'backgroundjobs_mode'";
			if ($modus === null) {
				$db->ausfuehren('DELETE FROM ' . $ziel . $wo);
			} elseif ($db->wert('SELECT appid FROM ' . $ziel . $wo) !== null) {
				$db->ausfuehren('UPDATE ' . $ziel . ' SET configvalue = ?' . $wo, [$modus]);
			} else {
				$this->setzen($db, $tabellen['appconfig'], $ziel, ['appid' => 'core', 'configkey' => 'backgroundjobs_mode', 'configvalue' => $modus]);
			}
		}
		$db->festschreiben();
		$ort->abschliessen($db);
	}

	private function hat(Tabelle $t, string $spalte): bool {
		foreach ($t->spalten as $s) {
			if ($s->name === $spalte) {
				return true;
			}
		}
		return false;
	}

	/** @param list<string> $alte */
	private function speicherort(Verbindung $db, string $tabelle, array $alte, string $neu): void {
		$kennung = static function (string $ordner): string {
			$id = 'local::' . rtrim($ordner, '/') . '/';
			return strlen($id) > 64 ? md5($id) : $id;
		};
		$nach = $kennung($neu);
		if ($db->wert('SELECT id FROM ' . $tabelle . ' WHERE id = ?', [$nach]) !== null) {
			return;
		}
		foreach ($alte as $a) {
			$von = $kennung($a);
			if ($db->wert('SELECT id FROM ' . $tabelle . ' WHERE id = ?', [$von]) !== null) {
				$db->ausfuehren('UPDATE ' . $tabelle . ' SET id = ? WHERE id = ?', [$nach, $von]);
				return;
			}
		}
	}

	/**
	 * Einstellungen der eigenen App: die der Sicherung bleiben, die dieses Servers (Speicher, Schlüssel) gehen vor
	 *
	 * @param list<array<string, mixed>> $zeilen
	 */
	private function eigeneEinstellungen(Verbindung $db, Tabelle $t, string $ziel, array $zeilen, #[\SensitiveParameter] string $geheimnis): void {
		foreach (self::mitNeuerSicht($zeilen) as $z) {
			$k = Feld::text($z, 'configkey');
			if ($k === 'installed_version' || $k === 'enabled') {
				// Die Version gehört zu den Tabellen aus der Sicherung: Ist sie älter, führt Nextcloud die Umbauten nach
				continue;
			}
			$z['configvalue'] = $this->umschluesseln(Feld::textOderNull($z, 'configvalue') ?? '', $geheimnis);
			$this->setzen($db, $t, $ziel, $z);
		}
		$this->setzen($db, $t, $ziel, ['appid' => Application::APP_ID, 'configkey' => 'enabled', 'configvalue' => 'yes']);
	}

	/**
	 * Einstellungen dieser App für die zurückgeholte Datenbank. Was die über die Ablage weiß, ist überholt: Vor dem ersten Schreiben baut
	 * der nächste Lauf alles neu auf und erhöht die Nummer in kopf.json, damit die jetzige Nextcloud es merkt, falls sie zurückkommt.
	 * Eine Sperre am Ziel ist nicht mehr die eigene: Ein liegen gebliebener Lauf muss erst ablaufen.
	 *
	 * @param list<array<string, mixed>> $zeilen aus appconfig dieses Servers
	 * @return list<array<string, mixed>>
	 */
	public static function mitNeuerSicht(array $zeilen): array {
		$weg = ['sperre_marke', 'sperre_fremd', 'sicht_alt', 'nummer_offen'];
		$aus = array_values(array_filter($zeilen, static fn (array $z): bool => !in_array($z['configkey'] ?? '', $weg, true)));
		foreach (['sicht_alt', 'nummer_offen'] as $k) {
			$aus[] = ['appid' => Application::APP_ID, 'configkey' => $k, 'configvalue' => '1', 'type' => IAppConfig::VALUE_INT, 'lazy' => 1];
		}
		return $aus;
	}

	/** @param array<string, mixed> $z */
	private function setzen(Verbindung $db, Tabelle $t, string $ziel, array $z): void {
		$db->ausfuehren('DELETE FROM ' . $ziel . ' WHERE appid = ? AND configkey = ?', [Feld::text($z, 'appid'), Feld::text($z, 'configkey')]);
		$namen = [];
		$werte = [];
		/** @var mixed $w */
		foreach ($z as $k => $w) {
			if ($this->hat($t, $k)) {
				$namen[] = $db->maskiert($k);
				$werte[] = is_bool($w) ? (int)$w : (is_int($w) || is_string($w) ? $w : null);
			}
		}
		$db->ausfuehren('INSERT INTO ' . $ziel . ' (' . implode(', ', $namen) . ') VALUES ('
			. implode(', ', array_fill(0, count($namen), '?')) . ')', $werte);
	}

	/**
	 * Vertrauliche Werte sind mit dem „secret“ dieses Servers verschlüsselt, danach gilt das aus der Sicherung. Auch
	 * verschachtelt und innerhalb von JSON.
	 */
	private function umschluesseln(#[\SensitiveParameter] string $wert, #[\SensitiveParameter] string $geheimnis, int $tiefe = 0): string {
		if ($tiefe > 4) {
			return $wert;
		}
		$vorn = str_starts_with($wert, self::VERSCHLUESSELT) ? self::VERSCHLUESSELT : '';
		$text = substr($wert, strlen($vorn));
		if (preg_match(self::GEHEIMTEXT, $text) === 1) {
			try {
				$klar = $this->crypto->decrypt($text);
			} catch (\Exception) {
				return $wert;
			}
			return $vorn . $this->crypto->encrypt($this->umschluesseln($klar, $geheimnis, $tiefe + 1), $geheimnis);
		}
		if (str_starts_with($wert, '{') || str_starts_with($wert, '[')) {
			/** @var mixed $a */
			$a = json_decode($wert, true, 16);
			if (is_array($a) && $this->feldUmschluesseln($a, $geheimnis, $tiefe + 1)) {
				return json_encode($a, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			}
		}
		return $wert;
	}

	/** @return bool etwas geändert */
	private function feldUmschluesseln(array &$a, #[\SensitiveParameter] string $geheimnis, int $tiefe): bool {
		$neu = false;
		/** @var mixed $w */
		foreach ($a as &$w) {
			if (is_string($w)) {
				$x = $this->umschluesseln($w, $geheimnis, $tiefe);
				$neu = $neu || $x !== $w;
				$w = $x;
			} elseif (is_array($w)) {
				$neu = $this->feldUmschluesseln($w, $geheimnis, $tiefe) || $neu;
			}
		}
		return $neu;
	}
}
