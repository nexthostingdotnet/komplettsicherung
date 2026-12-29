<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Letzter Blick in einen Pack, den nach dem Verzeichnis keiner mehr braucht, bevor er gelöscht wird. Was darin liegt, sagt er selbst.
 *
 * Nach dem Umpacken kennt das Verzeichnis von jedem Block nur den neuen Ort. Geht der neue Pack verloren, liegt die letzte heile Kopie im
 * alten: Dann gilt wieder der alte. Und unmittelbar vor dem Löschen wird der neue noch einmal ganz gelesen: Danach ist ein Schaden darin nicht mehr zu heilen.
 */
class Gegenprobe {
	/** Höchstens so lange vor dem Löschen des alten muss der neue Ort eines Blocks ganz gelesen worden sein */
	private const FRISCH = 86400;

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Schaden $schaden,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Nur nach einem vollständigen Durchgang durch alle Stände mit dieser Epoche. Meldet einen Schaden, wenn ein neuer Ort nicht heil ist;
	 * dann gilt die Epoche nicht mehr, und der Aufrufer beginnt von vorn.
	 *
	 * @param array{name: string, groesse: int, heil: bool, vorgemerkt: int, ...} $p
	 * @param bool $schaden true = einem Stand fehlt etwas. Dann kommt auch zurück, was das Verzeichnis gar nicht mehr kennt
	 * @return int so viele Blöcke gelten jetzt wieder hier
	 * @throws ZielFehler
	 */
	public function pack(array $p, int $epoche, bool $schaden): int {
		$ablage = $this->zugang->ablage();
		$bloecke = $this->verzeichnis($ablage, $p['name'], $p['groesse']);
		if ($bloecke === null) {
			// Hier ist nichts mehr zu holen. Umso wichtiger ist, ob der neue Ort heil ist
			$this->nachfolgerLesen($ablage, $p['name']);
			return 0;
		}
		$orte = $this->register->orte(array_column($bloecke, 1));
		$holen = [];
		$lesen = [];
		foreach ($bloecke as $b) {
			$o = $orte[$b[1]] ?? null;
			if ($o === null) {
				if ($schaden) {
					$holen[] = $b;
				}
			} elseif ($o['pack'] !== $p['name'] && abs($o['marke']) === $epoche) {
				if ($o['zustand'] !== Blockregister::OK) {
					// Sind beide Packs irgendwo beschädigt, zählt, in welchem dieser Block noch heil ist. Sonst zöge er ewig hin und her
					if ($p['heil'] || !$this->lesbar($ablage, $b)) {
						$holen[] = $b;
					}
				} elseif ($p['vorgemerkt'] > 0 && !$this->frisch($o['geprueft'])) {
					$lesen[$o['pack']] = $o['pack'];
				}
			}
		}
		foreach ($lesen as $neu) {
			if (!$this->ganzLesen($ablage, $neu)) {
				return 0;
			}
		}
		return $holen === [] ? 0 : $this->zurueckholen($ablage, $p['name'], $holen);
	}

	/**
	 * Das Umpacken dieses vorgemerkten Packs zurücknehmen: Was in den neuen zog, gilt wieder hier, wenn es hier ganz heil ist.
	 *
	 * @param array{name: string, groesse: int, ...} $p
	 * @return int so viele Blöcke gelten jetzt wieder hier
	 * @throws ZielFehler
	 */
	public function umpackenZuruecknehmen(array $p): int {
		$ablage = $this->zugang->ablage();
		$holen = [];
		// Auch über mehrere Runden, und immer nur in diese Richtung: Sonst zöge ein Block zwischen zwei alten hin und her
		$neue = array_column($this->register->nachfolger($p['name']), 'pack');
		$bloecke = $this->verzeichnis($ablage, $p['name'], $p['groesse']) ?? [];
		$orte = $this->register->orte(array_column($bloecke, 1));
		foreach ($bloecke as $b) {
			if (in_array($orte[$b[1]]['pack'] ?? '', $neue, true)) {
				$holen[] = $b;
			}
		}
		return $holen === [] ? 0 : $this->zurueckholen($ablage, $p['name'], $holen, true);
	}

	/**
	 * Unmittelbar vor dem Löschen: Ist alles, was aus diesem Pack gebraucht wird, an seinem neuen Ort noch heil, und wurde es dort innerhalb des
	 * letzten Tages gelesen? Gelöscht wird über mehrere Tage, die Gegenprobe davor kann also schon eine Weile her sein.
	 *
	 * @param int $ab gebraucht ist, was in dieser oder einer späteren Epoche so markiert wurde: der, mit der über den Pack entschieden wurde
	 * @param bool $schaden true = einem Stand fehlt etwas. Dann bleibt auch ein Pack mit einem heilen Block, den das Verzeichnis nicht kennt, und pack() holt ihn zurück
	 * @return bool false = nichts löschen, sondern alles neu durchgehen. Ein neuer Schaden ist gemeldet
	 * @throws ZielFehler
	 */
	public function darfWeg(string $name, int $groesse, int $ab, bool $schaden): bool {
		$ablage = $this->zugang->ablage();
		$bloecke = $this->verzeichnis($ablage, $name, $groesse);
		if ($bloecke === null) {
			return $this->nachfolgerLesen($ablage, $name);
		}
		$orte = $this->register->orte(array_column($bloecke, 1));
		$lesen = [];
		foreach ($bloecke as $b) {
			$o = $orte[$b[1]] ?? null;
			if ($o === null && $schaden && $this->heilIn($ablage, $name, $b)) {
				return false;
			}
			if ($o === null || $o['pack'] === $name || abs($o['marke']) < $ab) {
				continue;
			}
			if ($o['zustand'] !== Blockregister::OK) {
				// Ist der Block hier auch nicht mehr heil, gibt es nichts zu bewahren, und der Pack darf weg
				if (!$this->lesbar($ablage, $b) && $this->heilIn($ablage, $name, $b)) {
					return false;
				}
			} elseif (!$this->frisch($o['geprueft'])) {
				$lesen[$o['pack']] = $o['pack'];
			}
		}
		foreach ($lesen as $neu) {
			if (!$this->ganzLesen($ablage, $neu)) {
				return false;
			}
		}
		return true;
	}

	/** @return list<array{0: string, 1: string, 2: int, 3: int}>|null null = nicht lesbar oder nicht mehr da */
	private function verzeichnis(Ablage $ablage, string $name, int $groesse): ?array {
		try {
			return PackDatei::verzeichnisLesen($ablage, $name, $groesse);
		} catch (AblageFehler) {
			return null;
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::FEHLT) {
				throw $e;
			}
			return null;
		}
	}

	private function frisch(int $geprueft): bool {
		$jetzt = $this->zeit->getTime();
		return $geprueft > $jetzt - self::FRISCH && $geprueft <= $jetzt;
	}

	/** Ist dieser Pack heil? Wenn nicht, ist der Schaden danach gemeldet. */
	private function ganzLesen(Ablage $ablage, string $name): bool {
		try {
			PackDatei::pruefen($ablage, $name);
			$this->register->packGeprueft($name, $this->zeit->getTime());
			return true;
		} catch (AblageFehler $e) {
			$this->schaden->amPack($name, Schaden::zustand($e));
			return false;
		}
	}

	/** Der Pack sagt nicht mehr, was in ihm lag, aber vom Umpacken ist bekannt, wohin es kam. */
	private function nachfolgerLesen(Ablage $ablage, string $name): bool {
		foreach ($this->register->nachfolger($name) as $n) {
			if ($n['zustand'] === Blockregister::OK && !$this->frisch($n['geprueft']) && !$this->ganzLesen($ablage, $n['pack'])) {
				return false;
			}
		}
		return true;
	}

	/** @param array{0: string, 1: string, 2: int, 3: int} $b */
	private function lesbar(Ablage $ablage, array $b): bool {
		$ort = $this->register->finden($b[1]);
		return $ort !== null && $this->heilIn($ablage, $ort['pack'], [$b[0], $b[1], $ort['ab'], $ort['laenge']]);
	}

	/** @param array{0: string, 1: string, 2: int, 3: int} $b */
	private function heilIn(Ablage $ablage, string $pack, array $b): bool {
		try {
			$ablage->krypto->entschluesseln($b[0], $b[1], $ablage->ziel->lesenTeil(Namen::pack($pack), $b[2], $b[3]));
			return true;
		} catch (AblageFehler) {
			return false;
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::FEHLT) {
				throw $e;
			}
			return false;
		}
	}

	/**
	 * @param non-empty-list<array{0: string, 1: string, 2: int, 3: int}> $bloecke
	 * @param bool $alle true = auch aus einem heilen Pack, aber nur alle oder keinen
	 */
	private function zurueckholen(Ablage $ablage, string $pack, array $bloecke, bool $alle = false): int {
		try {
			$inhalt = $ablage->lesen(Namen::pack($pack), PackDatei::HOECHSTENS);
		} catch (AblageFehler) {
			return 0;
		}
		$gut = [];
		foreach ($bloecke as $b) {
			try {
				$ablage->krypto->entschluesseln($b[0], $b[1], substr($inhalt, $b[2], $b[3]));
				$gut[] = $b;
			} catch (AblageFehler) {
				// Auch hier kaputt
			}
		}
		if ($alle && count($gut) < count($bloecke)) {
			return 0;
		}
		$this->register->zurueckholen($pack, $gut, $alle);
		return count($gut);
	}
}
