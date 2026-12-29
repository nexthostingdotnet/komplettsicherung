<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCP\IDBConnection;

/**
 * Nimmt Blöcke an, verschlüsselt sie und lädt sie in Packs hoch. Dateiinhalte, Verzeichnisse und Datenbank kommen in
 * getrennte Packs: Verzeichnisse und Datenbank ändern sich täglich, so werden ihre Packs beim Aufräumen ganz frei.
 *
 * Reihenfolge beim Abschließen eines Packs: hochladen → „fertig-<id>.json“ im Arbeitsordner → örtliche Teile löschen →
 * ins Blockregister eintragen (nie innerhalb einer fremden Transaktion). Nach einem Abbruch an jeder dieser Stellen holt
 * laden() den Rest nach.
 */
class PackSchreiber implements BlockSenke {
	private const KLASSEN = ['d' => 'daten', 'b' => 'baum', 't' => 'datenbank', 's' => 'datenbank', 'k' => 'datenbank'];

	/** @var array<string, OffenerPack> */
	private array $offen = [];
	/** @var array<string, true> hochgeladen, aber noch nicht im Register */
	private array $wartend = [];
	private ?string $ordner = null;
	private bool $zurueckhalten = false;
	private int $neueBytes = 0;
	private ?int $ziel = null;
	/** @var (\Closure(): void)|null */
	private ?\Closure $puls = null;

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Nextcloudpfade $pfade,
		private IDBConnection $db,
	) {
	}

	/** @param (\Closure(): void)|null $puls wird bei jedem Block aufgerufen (verlängert Vermietung und Sperre) */
	public function pulsSetzen(?\Closure $puls): void {
		$this->puls = $puls;
	}

	/** Packs verschiedener Klassen werden nie gemischt */
	public static function klasse(string $art): string {
		return self::KLASSEN[$art] ?? 'daten';
	}

	/** true = nichts in die Datenbank schreiben (während die Datenbank selbst gesichert wird) */
	public function zurueckhalten(bool $an): void {
		$this->zurueckhalten = $an;
		if (!$an) {
			$this->eintragen();
		}
	}

	#[\Override]
	public function ablegen(string $art, string $klartext): string {
		$klasse = self::KLASSEN[$art] ?? null;
		if ($klasse === null) {
			throw new \InvalidArgumentException('art');
		}
		if ($this->puls !== null) {
			($this->puls)();
		}
		$krypto = $this->zugang->ablage()->krypto;
		$id = $krypto->id($art, $klartext);
		foreach ($this->offen as $p) {
			if ($p->enthaelt($id)) {
				return $id;
			}
		}
		if (isset($this->wartend[$id]) || $this->register->vorhanden($id)) {
			return $id;
		}
		$pack = $this->offen[$klasse] ??= OffenerPack::neu($this->ordner(), $klasse);
		$daten = $krypto->verschluesseln($art, $id, $klartext);
		$pack->anhaengen($art, $id, $daten);
		$this->neueBytes += strlen($daten);
		unset($daten, $klartext);
		$this->ziel ??= PackDatei::ziel($this->register->summe()['bytes']);
		if ($pack->voll($this->ziel)) {
			$this->abschliessen($klasse);
		}
		return $id;
	}

	/** Seit dem letzten Aufruf neu angenommene Bytes (verschlüsselt) */
	public function neueBytes(): int {
		$n = $this->neueBytes;
		$this->neueBytes = 0;
		return $n;
	}

	/** Alle angefangenen Packs hochladen. Danach sind alle bisher gelieferten Block-IDs am Ziel. */
	public function alleAbschliessen(): void {
		foreach (array_keys($this->offen) as $klasse) {
			$this->abschliessen($klasse);
		}
		$this->eintragen();
	}

	/**
	 * Angefangene Packs auf die Platte zwingen. Das Ergebnis gehört in den Zwischenstand des Laufs.
	 *
	 * @return list<array{klasse: string, nr: string, laenge: int, verz: int}>
	 */
	public function sichern(): array {
		$aus = [];
		foreach ($this->offen as $p) {
			if (!$p->leer()) {
				$aus[] = $p->sichern();
			}
		}
		return $aus;
	}

	/**
	 * Zwischenstand laden: genau die gemerkten Blöcke, alles spätere wird verworfen.
	 *
	 * @param array<array-key, mixed> $stand Ergebnis von sichern()
	 * @return bool false = gemerkte Blöcke sind verloren, der Aufrufer muss die Dateien noch einmal durchgehen
	 */
	public function laden(array $stand): bool {
		$this->verwerfen();
		$ordner = $this->ordner();
		$this->eintragen();
		$ok = true;
		$behalten = [];
		/** @var mixed $s */
		foreach ($stand as $s) {
			if (!is_array($s)) {
				return false;
			}
			$nr = Zeile::str($s, 'nr');
			$klasse = Zeile::str($s, 'klasse');
			if (!in_array($klasse, self::KLASSEN, true)) {
				return false;
			}
			if ($this->register->nrBekannt($nr)) {
				continue;
			}
			$p = OffenerPack::fortsetzen($ordner, $klasse, $nr, Zeile::int($s, 'laenge'), Zeile::int($s, 'verz'));
			if ($p === null) {
				$ok = false;
				continue;
			}
			$this->offen[$klasse] = $p;
			$behalten[$nr] = true;
		}
		foreach (self::dateien($ordner . '/offen-*') as $datei) {
			if (preg_match('#/offen-([0-9a-f]{32})\.(pack|verz)\z#', $datei, $m) === 1 && !isset($behalten[$m[1]])) {
				@unlink($datei);
			}
		}
		return $ok;
	}

	/** Zustand im Speicher vergessen, ohne die Dateien anzufassen */
	public function verwerfen(): void {
		foreach ($this->offen as $p) {
			$p->schliessen();
		}
		$this->offen = [];
		$this->wartend = [];
		$this->neueBytes = 0;
		$this->zurueckhalten = false;
	}

	private function abschliessen(string $klasse): void {
		$pack = $this->offen[$klasse] ?? null;
		if ($pack === null) {
			return;
		}
		if ($pack->leer()) {
			$pack->entfernen();
			unset($this->offen[$klasse]);
			return;
		}
		$this->ziel = null;
		$ablage = $this->zugang->ablage();
		$bloecke = $pack->bloecke();
		$inhalt = $pack->inhalt();
		['id' => $id, 'schluss' => $schluss] = PackDatei::schluss($ablage, $inhalt, $bloecke);
		$inhalt .= $schluss;
		$groesse = strlen($inhalt);
		$ablage->ziel->schreiben(Namen::pack($id), $inhalt);
		unset($inhalt);

		$datei = $this->ordner() . '/fertig-' . $id . '.json';
		$text = json_encode(['name' => $id, 'groesse' => $groesse, 'nr' => $pack->nr, 'bloecke' => $bloecke], JSON_THROW_ON_ERROR);
		$h = @fopen($datei . '.neu', 'wb');
		if ($h === false || @fwrite($h, $text) !== strlen($text) || !fflush($h) || !fsync($h) || !fclose($h) || !rename($datei . '.neu', $datei)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		foreach ($bloecke as $b) {
			$this->wartend[$b[1]] = true;
		}
		unset($this->offen[$klasse]);
		$pack->entfernen();
		$this->eintragen();
	}

	/** @return list<string> */
	private static function dateien(string $muster): array {
		$d = glob($muster);
		return $d === false ? [] : $d;
	}

	/** Hochgeladene Packs ins Register übernehmen */
	private function eintragen(): void {
		if ($this->zurueckhalten || $this->db->inTransaction()) {
			return;
		}
		foreach (self::dateien($this->ordner() . '/fertig-*.json') as $datei) {
			$d = Zeile::ausJson((string)@file_get_contents($datei), 5);
			$groesse = Zeile::int($d, 'groesse');
			$bloecke = PackDatei::bloeckePruefen(Zeile::feld($d, 'bloecke'), $groesse);
			$name = Zeile::str($d, 'name');
			if ($bloecke === null || !Namen::istId($name)) {
				throw new LaufFehler(LaufFehler::ARBEITSORDNER);
			}
			$this->register->packEintragen($name, $groesse, Zeile::str($d, 'nr'), $bloecke, false);
			@unlink($datei);
		}
		$this->wartend = [];
	}

	private function ordner(): string {
		return $this->ordner ??= $this->pfade->arbeitsordner();
	}
}
