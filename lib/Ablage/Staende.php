<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Event\Bote;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Krypto\Umschlag;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/** Sicherungsstände am Ziel. Die ID eines Stands ist sein Dateiname: Zeitpunkt (UTC) und 64 Hex-Zeichen. */
class Staende {
	public const FORMAT = 1;
	private const HOECHSTENS = 33554432;
	/** Uhren dürfen etwas auseinanderliegen */
	private const ZUKUNFT_SPIEL = 3600;

	public function __construct(
		private AblageZugang $zugang,
		private ITimeFactory $zeit,
		private Konfig $konfig,
		private Serverkennung $kennung,
		private Nextcloudpfade $pfade,
		private Bote $bote,
	) {
	}

	/**
	 * Alle Stände, neueste zuerst, ohne die großen Listen. Nicht lesbare stehen mit lesbar = false dabei. vollstaendig sagt, ob
	 * beim Sichern alles gelesen wurde, beschaedigt, dass nach der letzten Prüfung inzwischen am Ziel etwas davon fehlt,
	 * ungeklaert, dass am Ziel etwas fehlt und noch nicht feststeht, ob es diesen Stand trifft.
	 * fremd heißt, dass ihn ein anderer Server geschrieben hat, auch der, von dem diese Nextcloud zurückgeholt wurde.
	 *
	 * @return list<array{id: string, zeit: int, beendet: int, lesbar: bool, zukunft: bool, vollstaendig: bool, beschaedigt: bool, ungeklaert: bool, db_genau: bool, ausloeser: string, voll: bool, nextcloud_version: string, app_version: string, fremd: bool, db_art: string, zaehler: array<array-key, mixed>, luecken: int, hinweise: array<array-key, mixed>}>
	 * @throws AblageFehler wenn der Anbieter den Grund einer Ablehnung kennt, etwa ANDERER_SERVER
	 * @throws ZielFehler
	 */
	public function liste(): array {
		try {
			$namen = $this->namen();
		} catch (ZielFehler $e) {
			throw $this->begruendet($e);
		}
		$aus = [];
		// Kommt ein aufgegebener wieder, gilt er erst als heil, wenn ein Durchgang alles gefunden hat
		$aufgegeben = array_fill_keys($this->konfig->aufgegebeneStaende($this->zeit->getTime()), true);
		foreach ($namen as $id) {
			try {
				$s = $this->lesen($id);
				$lesbar = true;
			} catch (AblageFehler) {
				$s = [];
				$lesbar = false;
			}
			$zeit = (int)Namen::standZeit($id);
			$kaputt = $this->konfig->standBeschaedigt($id) ?? (isset($aufgegeben[$id]) ? true : null);
			$aus[] = [
				'id' => $id,
				'zeit' => $zeit,
				'beendet' => Zeile::int($s, 'beendet'),
				'lesbar' => $lesbar,
				'zukunft' => $zeit > $this->zeit->getTime() + self::ZUKUNFT_SPIEL,
				'vollstaendig' => ($s['vollstaendig'] ?? false) === true,
				'beschaedigt' => $kaputt === true,
				'ungeklaert' => $lesbar && $kaputt === null,
				'db_genau' => ($s['db_genau'] ?? false) === true,
				'ausloeser' => Zeile::str($s, 'ausloeser'),
				'voll' => ($s['voll'] ?? false) === true,
				'nextcloud_version' => Zeile::str($s, 'nextcloud_version'),
				'app_version' => Zeile::str($s, 'app_version'),
				'fremd' => $lesbar && $this->fremd($s),
				'db_art' => Zeile::str($s, 'db_art'),
				'zaehler' => Zeile::feld($s, 'zaehler'),
				'luecken' => Zeile::int(Zeile::feld($s, 'luecken'), 'zahl'),
				'hinweise' => Zeile::feld($s, 'hinweise'),
			];
		}
		return $aus;
	}

	/** @param array<string, mixed> $s */
	private function fremd(array $s): bool {
		$server = Zeile::str($s, 'server');
		if ($server === '') {
			return Zeile::str($s, 'instanceid') !== $this->pfade->instanz();
		}
		try {
			return $server !== $this->kennung->wert();
		} catch (LaufFehler) {
			// Datenverzeichnis nicht da: Das sagt der Lauf genauer
			return Zeile::str($s, 'instanceid') !== $this->pfade->instanz();
		}
	}

	/** Lehnt der Speicher den Zugang ab, weiß vielleicht der Anbieter, warum */
	private function begruendet(ZielFehler $e): ZielFehler|AblageFehler {
		if (!in_array($e->getMessage(), [ZielFehler::ANMELDUNG, ZielFehler::RECHTE], true)) {
			return $e;
		}
		$ereignis = new Speicherfehler($e->getMessage(), false);
		$this->bote->schicken($ereignis);
		$grund = $ereignis->grund();
		return $grund === null ? $e : new AblageFehler($grund, Namen::STAENDE);
	}

	/**
	 * IDs aller Stände, neueste zuerst.
	 *
	 * @return list<string>
	 * @throws ZielFehler
	 */
	public function namen(): array {
		$aus = [];
		foreach ($this->zugang->ablage()->ziel->auflisten(Namen::STAENDE) as $name => $_) {
			$id = substr($name, strlen(Namen::STAENDE) + 1);
			if (str_starts_with($name, Namen::STAENDE . '/') && Namen::istStand($id)) {
				$aus[$id] = true;
			}
		}
		$aus = array_map('strval', array_keys($aus));
		rsort($aus, SORT_STRING);
		return $aus;
	}

	/**
	 * Ganzer Stand (Plan 2: Stand).
	 *
	 * @return array<string, mixed>
	 * @throws AblageFehler fehlt, beschädigt oder unbekanntes Format
	 * @throws ZielFehler
	 */
	public function lesen(string $id): array {
		if (!Namen::istStand($id)) {
			throw new AblageFehler(AblageFehler::BLOCK_FEHLT, Namen::STAENDE);
		}
		$ablage = $this->zugang->ablage();
		$d = json_decode($ablage->oeffnen(Umschlag::STAND, $id, $ablage->lesen(Namen::STAENDE . '/' . $id, self::HOECHSTENS), 3 * self::HOECHSTENS), true, 32);
		if (!is_array($d) || !is_int($d['format'] ?? null)) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::STAENDE . '/' . $id);
		}
		if ($d['format'] !== self::FORMAT) {
			throw new AblageFehler(AblageFehler::FORMAT, Namen::STAENDE . '/' . $id);
		}
		/** @var array<string, mixed> $d */
		return $d;
	}

	/**
	 * Stand schreiben und zur Probe wieder lesen.
	 *
	 * @param array<string, mixed> $stand
	 * @throws AblageFehler|ZielFehler
	 */
	public function schreiben(string $id, array $stand): void {
		$ablage = $this->zugang->ablage();
		$name = Namen::STAENDE . '/' . $id;
		if ($ablage->ziel->groesse($name) !== null) {
			// Abbruch zwischen Schreiben und Merken: Liegt er schon richtig da, ist alles gut
			$this->lesen($id);
			return;
		}
		$text = json_encode(['format' => self::FORMAT, 'server' => $this->kennung->wert()] + $stand, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$ablage->ziel->schreiben($name, $ablage->verschliessen(Umschlag::STAND, $id, $text));
		$this->lesen($id);
	}

	/** Einen Stand löschen. Seine Packs räumt der nächste Aufräum-Durchgang ab. */
	public function loeschen(string $id): void {
		if (Namen::istStand($id)) {
			$this->zugang->ablage()->ziel->loeschen(Namen::STAENDE . '/' . $id);
		}
	}
}
