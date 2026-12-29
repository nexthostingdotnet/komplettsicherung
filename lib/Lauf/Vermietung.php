<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Sorgt dafür, dass immer nur ein Prozess sichert, prüft oder zurückholt. Zwei Teile:
 *  - Zeile in ks_lauf_miete mit Marke und Ablauf in 10 Minuten, wird verlängert. Gilt über mehrere Server hinweg.
 *  - Dateisperre im Arbeitsordner. Sie verschwindet mit dem Prozess: Stirbt er auf demselben Rechner, geht es sofort weiter statt
 *    erst nach 10 Minuten. Und sie hält auch, während die Datenbank in einer langen Transaktion gesichert wird.
 */
class Vermietung {
	private const DAUER = 600;
	private const VERLAENGERN = 60;
	private const NAME = 'kern';

	private ?string $marke = null;
	private int $bis = 0;
	private Stoppuhr $verlaengert;
	/** @var resource|null */
	private $datei = null;

	public function __construct(
		private IDBConnection $db,
		private Nextcloudpfade $pfade,
		private ITimeFactory $zeit,
	) {
		$this->verlaengert = new Stoppuhr();
	}

	public function nehmen(): bool {
		$h = @fopen($this->pfade->arbeitsordner() . '/lauf.sperre', 'c');
		if ($h === false) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		if (!flock($h, LOCK_EX | LOCK_NB)) {
			fclose($h);
			return false;
		}
		$rechner = substr(php_uname('n'), 0, 128);
		$jetzt = $this->zeit->getTime();
		$marke = bin2hex(random_bytes(16));
		$this->db->insertIgnoreConflict('ks_lauf_miete', ['name' => self::NAME, 'marke' => '', 'rechner' => '', 'ablauf' => 0]);
		// Abgelaufen, frei, oder derselbe Rechner: Dann hielte ein lebender Prozess dort die Dateisperre
		$n = $this->db->executeStatement('UPDATE *PREFIX*ks_lauf_miete SET marke = ?, rechner = ?, ablauf = ? WHERE name = ? AND (ablauf <= ? OR marke = ? OR rechner = ?)',
			[$marke, $rechner, $jetzt + self::DAUER, self::NAME, $jetzt, '', $rechner]);
		if ($n !== 1) {
			fclose($h);
			return false;
		}
		$this->datei = $h;
		$this->marke = $marke;
		$this->bis = $jetzt + self::DAUER;
		$this->verlaengert->neu();
		return true;
	}

	/**
	 * Verlängern, höchstens einmal je Minute. In einer fremden Transaktion geschieht nichts: Die Änderung wäre für andere unsichtbar.
	 *
	 * @throws LaufFehler VERMIETUNG_VERLOREN
	 */
	public function verlaengern(): void {
		$jetzt = $this->zeit->getTime();
		if ($this->marke === null) {
			throw new LaufFehler(LaufFehler::VERMIETUNG_VERLOREN);
		}
		$frisch = $this->bis - $jetzt > self::DAUER - self::VERLAENGERN && $this->verlaengert->vergangen() < self::VERLAENGERN;
		if ($frisch || $this->db->inTransaction()) {
			return;
		}
		$n = $this->db->executeStatement('UPDATE *PREFIX*ks_lauf_miete SET ablauf = ? WHERE name = ? AND marke = ?', [$jetzt + self::DAUER, self::NAME, $this->marke]);
		if ($n !== 1 && !$this->gehoertMir()) {
			$this->marke = null;
			throw new LaufFehler(LaufFehler::VERMIETUNG_VERLOREN);
		}
		$this->bis = $jetzt + self::DAUER;
		$this->verlaengert->neu();
	}

	public function freigeben(): void {
		if ($this->marke !== null) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_miete SET marke = ?, ablauf = 0 WHERE name = ? AND marke = ?', ['', self::NAME, $this->marke]);
			$this->marke = null;
		}
		$h = $this->datei;
		$this->datei = null;
		if ($h !== null) {
			fclose($h);
		}
	}

	/** Arbeitet gerade jemand? Nur zur Anzeige. */
	public function belegt(): bool {
		$z = Zeile::eine($this->db->executeQuery('SELECT marke, ablauf FROM *PREFIX*ks_lauf_miete WHERE name = ?', [self::NAME])) ?? [];
		return Zeile::str($z, 'marke') !== '' && Zeile::int($z, 'ablauf') > $this->zeit->getTime();
	}

	private function gehoertMir(): bool {
		$z = Zeile::eine($this->db->executeQuery('SELECT marke FROM *PREFIX*ks_lauf_miete WHERE name = ?', [self::NAME])) ?? [];
		return $this->marke !== null && Zeile::str($z, 'marke') === $this->marke;
	}
}
