<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCP\IConfig;

/**
 * Zufallswert, an dem eine Ablage ihren Besitzer erkennt. Er liegt mit Absicht nicht in der Datenbank, sondern im eigenen Ordner im
 * Datenverzeichnis, der nie gesichert wird: Eine zurückgeholte Nextcloud hat dieselbe instanceid wie die alte, aber diesen Wert nicht.
 * Nur wer an Ort und Stelle ersetzt, was die Ablage nachweislich führt, bekommt ihn weitergegeben (GanzRueckholung).
 */
class Serverkennung {
	private const DATEI = 'server.id';

	public function __construct(
		private Nextcloudpfade $pfade,
		private IConfig $config,
	) {
	}

	/** @throws LaufFehler wenn das Datenverzeichnis fehlt */
	public function wert(): ?string {
		$datei = $this->datei();
		$v = is_file($datei) ? @file_get_contents($datei, false, null, 0, 64) : false;
		return $v !== false && Kopf::istBesitzer(trim($v)) ? trim($v) : null;
	}

	/** Vorhandenen Wert liefern oder einen neuen anlegen */
	public function sicherstellen(): string {
		$wert = $this->wert();
		if ($wert !== null) {
			return $wert;
		}
		$wert = bin2hex(random_bytes(16));
		self::schreiben($this->datei(), $wert);
		return $wert;
	}

	/**
	 * Den Wert dieses Servers in ein Datenverzeichnis legen, das seines gleich ersetzt.
	 *
	 * @param bool $weiter false = dort soll keiner liegen, auch nicht aus einem abgebrochenen Versuch
	 */
	public function uebergeben(string $datenordner, string $instanz, bool $weiter): void {
		$wert = $weiter ? $this->wert() : null;
		$ordner = $datenordner . '/appdata_' . $instanz . '/komplettsicherung';
		if ($wert === null) {
			if (is_file($ordner . '/' . self::DATEI)) {
				@unlink($ordner . '/' . self::DATEI);
			}
			return;
		}
		if (!is_dir($ordner) && !@mkdir($ordner, 0700, true) && !is_dir($ordner)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		self::schreiben($ordner . '/' . self::DATEI, $wert);
	}

	private static function schreiben(string $datei, string $wert): void {
		$neu = $datei . '.neu';
		$h = @fopen($neu, 'wb');
		if ($h === false || !@chmod($neu, 0600) || @fwrite($h, $wert . "\n") !== 33 || !fflush($h) || !fsync($h) || !fclose($h) || !@rename($neu, $datei)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
	}

	/** Wie dieser Server auf anderen angezeigt wird. Der Rechnername gehört dazu: Eine zurückgeholte Nextcloud hat oft dieselbe Adresse */
	public function name(): string {
		$adresse = parse_url($this->config->getSystemValueString('overwrite.cli.url', ''), PHP_URL_HOST);
		$rechner = (string)gethostname();
		$name = is_string($adresse) && $adresse !== '' && $adresse !== 'localhost' ? $adresse . ' (' . $rechner . ')' : $rechner;
		return mb_substr((string)preg_replace('/[^\x20-\x7e]/', '', $name), 0, 150);
	}

	private function datei(): string {
		return dirname($this->pfade->arbeitsordner()) . '/' . self::DATEI;
	}
}
