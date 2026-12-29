<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Prüft die Ablage (Plan 4): Auflistung mit Größen nach jedem Lauf, wöchentlich 5 % der Packs ganz lesen, monatlich 20 zufällige
 * Dateien zurückholen und mit dem Original vergleichen. Ergebnisse stehen mit Datum im Merker „pruefung“.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
class Pruefung {
	private const WOCHE = 604800;
	private const MONAT = 2592000;
	private const PROBEN = 20;
	/** So viele fremde Packs werden je Prüfung angesehen, ob sie nicht doch unsere sind */
	private const NACHLESEN = 2000;
	/** So viele als fehlend gemeldete Packs werden einzeln nachgefragt */
	private const NACHFRAGEN = 20;
	/** Große Dateien: nur Anfang und Ende vergleichen */
	private const PROBE_BLOECKE = 8;

	public function __construct(
		private AblageZugang $zugang,
		private Staende $staende,
		private BaumLeser $leser,
		private BlockQuelle $quelle,
		private Blockregister $register,
		private Laufablage $laeufe,
		private Konfig $konfig,
		private Schaden $schaden,
		private ITimeFactory $zeit,
	) {
	}

	// ---- Auflistung

	/**
	 * Alle Packs auflisten und mit dem Register vergleichen. Unbekannte Packs, die sich mit unserem Schlüssel öffnen lassen,
	 * kommen ins Register; alles andere bleibt unangetastet.
	 *
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf
	 * @return array{fertig: bool, stand: array<array-key, mixed>} am Ende: fehlend, falsch, fremd, stand_fehlt
	 * @throws ZielFehler
	 */
	public function auflisten(array $stand): array {
		$ablage = $this->zugang->ablage();
		if ($stand === []) {
			$ordner = $this->register->summe()['packs'] < 5000 ? [Namen::PACKS]
				: array_map(static fn (int $i): string => Namen::PACKS . '/' . sprintf('%02x', $i), range(0, 255));
			$stand = ['marke' => $this->neueMarke(), 'ordner' => $ordner, 'fremd' => 0, 'nachgelesen' => 0, 'eingetragen' => 0, 'fehlend' => 0, 'falsch' => 0, 'stand_fehlt' => 0];
		}
		$marke = Zeile::int($stand, 'marke');
		$ordner = Zeile::texte($stand, 'ordner');
		$jetzt = array_shift($ordner);
		if ($jetzt !== null) {
			$teil = [];
			foreach ($ablage->ziel->auflisten($jetzt) as $name => $groesse) {
				$id = Namen::packId($name);
				if ($id === null) {
					continue;
				}
				$teil[$id] = $groesse;
				if (count($teil) >= 500) {
					$stand = $this->vergleichen($ablage, $teil, $marke, $stand);
					$teil = [];
				}
			}
			$stand = $this->vergleichen($ablage, $teil, $marke, $stand);
			$stand['ordner'] = $ordner;
			return ['fertig' => false, 'stand' => $stand];
		}

		$nachgefragt = 0;
		$bestaetigt = 0;
		$gemeldet = false;
		foreach ($this->register->ungesehen($marke) as $name => $groesse) {
			// Eine lückenhafte Auflistung ist kein Beweis: die ersten einzeln nachfragen
			if ($nachgefragt < self::NACHFRAGEN || $bestaetigt < $nachgefragt) {
				$nachgefragt++;
				if ($ablage->ziel->groesse(Namen::pack($name)) === $groesse) {
					$this->register->gesehen([$name => $groesse], $marke);
					continue;
				}
				$bestaetigt++;
			}
			$lage = $this->register->packLage($name);
			// Vorgemerkt und doch gebraucht: Eine Sicherung oder ein Durchgang brach ab, bevor die Vormerkung fiel
			if ($lage['leer'] || ($lage['vorgemerkt'] && !$this->register->gebrauchtSeit($name, $this->konfig->merker('gc_ab')))) {
				if (!$lage['leer'] && !$gemeldet && $this->konfig->aufgegebeneStaende($this->zeit->getTime()) !== []) {
					// Vielleicht ist das Aufgegebene wieder da und braucht ihn. Das zeigt nur ein Durchgang
					$this->schaden->melden();
					$gemeldet = true;
				}
				// Sonst vermisst kein Stand etwas
				$this->register->packVergessen($name);
				continue;
			}
			if ($lage['zustand'] !== Blockregister::FEHLT && !$gemeldet) {
				$this->schaden->amPack($name, Blockregister::FEHLT);
				$gemeldet = true;
			} else {
				$this->register->packZustand($name, Blockregister::FEHLT);
			}
			$stand['fehlend'] = Zeile::int($stand, 'fehlend') + 1;
		}
		$stand['stand_fehlt'] = count(array_diff([...$this->laeufe->bekannteStaende(), ...$this->konfig->fremdeStaende()], $this->staende->namen()));
		$this->merken('auflistung', [
			'zeit' => $this->zeit->getTime(),
			'packs' => $this->register->summe()['packs'],
			'fehlend' => Zeile::int($stand, 'fehlend'),
			'falsch' => Zeile::int($stand, 'falsch'),
			'fremd' => Zeile::int($stand, 'fremd'),
			'stand_fehlt' => $stand['stand_fehlt'],
			'rest' => Zeile::int($stand, 'nachgelesen') >= self::NACHLESEN && Zeile::int($stand, 'eingetragen') > 0 ? 1 : 0,
		]);
		return ['fertig' => true, 'stand' => $stand];
	}

	/** Lagen dort mehr unbekannte Packs, als eine Auflistung auf einmal ansieht? Dann holt die nächste weitere nach. */
	public function nichtAllesNachgelesen(): bool {
		return Zeile::int(Zeile::feld($this->konfig->feld('pruefung'), 'auflistung'), 'rest') === 1;
	}

	/**
	 * @param array<string, int> $teil
	 * @param array<array-key, mixed> $stand
	 * @return array<array-key, mixed>
	 */
	private function vergleichen(Ablage $ablage, array $teil, int $marke, array $stand): array {
		$r = $this->register->gesehen($teil, $marke);
		if ($r['zurueck']) {
			$this->konfig->merken('suchen', 1);
		}
		// falsche Größe: bleibt „ungesehen“ und wird am Ende als fehlend gezählt
		$stand['falsch'] = Zeile::int($stand, 'falsch') + count($r['falsch']);
		foreach ($r['fremd'] as $id => $groesse) {
			$n = Zeile::int($stand, 'nachgelesen');
			if ($n < self::NACHLESEN) {
				$stand['nachgelesen'] = $n + 1;
				try {
					$this->register->packEintragen($id, $groesse, null, PackDatei::verzeichnisLesen($ablage, $id, $groesse), false);
					$this->register->gesehen([$id => $groesse], $marke);
					$stand['eingetragen'] = Zeile::int($stand, 'eingetragen') + 1;
					continue;
				} catch (AblageFehler) {
					// nicht von uns oder beschädigt
				}
			}
			$stand['fremd'] = Zeile::int($stand, 'fremd') + 1;
		}
		return $stand;
	}

	// ---- Packs ganz lesen

	/**
	 * Einen Pack ganz lesen. Beim ersten Aufruf wird festgelegt, wie viele es werden.
	 *
	 * @param array<array-key, mixed> $stand
	 * @param bool $alle true = alle Packs (occ), sonst 5 %
	 * @return array{fertig: bool, stand: array<array-key, mixed>} am Ende: gelesen, fehler
	 * @throws ZielFehler
	 */
	public function lesen(array $stand, bool $alle): array {
		if ($stand === []) {
			// Muss ohnehin alles gelesen werden, zählt, was seither schon dran war: Der Anfang kann ein abgebrochener Lauf gewesen sein
			$jetzt = $this->zeit->getTime();
			$seit = $alle ? $this->konfig->merker('alles_lesen') : 0;
			if ($seit > $jetzt) {
				$seit = $jetzt;
				$this->konfig->merken('alles_lesen', $seit);
			}
			$stand = ['beginn' => $seit > 0 ? $seit : $jetzt, 'offen' => $alle ? PHP_INT_MAX : (int)ceil($this->register->summe()['packs'] * 0.05), 'gelesen' => 0, 'fehler' => 0];
			// Zeitpunkte in der Zukunft: Damals ging die Uhr falsch. Was nach dem Beginn gelesen wurde, bleibt gelesen
			$this->register->geprueftNichtNach($jetzt);
		}
		$pack = Zeile::int($stand, 'offen') > 0 ? $this->register->aeltesterUngeprueft(Zeile::int($stand, 'beginn')) : null;
		if ($pack === null) {
			if ($alle && !$this->nichtAllesNachgelesen()) {
				$this->konfig->merken('alles_lesen', 0);
			}
			$this->merken('lesen', ['zeit' => $this->zeit->getTime(), 'packs' => Zeile::int($stand, 'gelesen'), 'fehler' => Zeile::int($stand, 'fehler')]);
			return ['fertig' => true, 'stand' => $stand];
		}
		try {
			PackDatei::pruefen($this->zugang->ablage(), $pack);
			if ($this->register->packLage($pack)['zustand'] !== Blockregister::OK) {
				$this->konfig->merken('suchen', 1);
			}
			$this->register->packZustand($pack, Blockregister::OK);
		} catch (AblageFehler $e) {
			$lage = $this->register->packLage($pack);
			$zustand = Schaden::zustand($e);
			// Ohne Blöcke liegt sein Inhalt längst in anderen Packs: kein Schaden, das Aufräumen entfernt ihn. Ebenso, wenn der Schaden bekannt ist und kein
			// Stand ihn mehr braucht
			if (!$lage['leer'] && ($lage['zustand'] === Blockregister::OK || !$lage['vorgemerkt'])) {
				$stand['fehler'] = Zeile::int($stand, 'fehler') + 1;
			}
			if (!$lage['leer'] && $lage['zustand'] === Blockregister::OK) {
				$this->schaden->amPack($pack, $zustand);
			} else {
				// Alles neu lesen hilft nur einmal, nicht bei jeder Prüfung desselben Packs
				$this->register->packZustand($pack, $zustand);
			}
		}
		// max(): Steht die Uhr zurück, käme sonst immer wieder derselbe Pack
		$this->register->packGeprueft($pack, max($this->zeit->getTime(), Zeile::int($stand, 'beginn')));
		$stand['gelesen'] = Zeile::int($stand, 'gelesen') + 1;
		$stand['offen'] = Zeile::int($stand, 'offen') - 1;
		return ['fertig' => false, 'stand' => $stand];
	}

	public function lesenFaellig(): bool {
		return $this->faellig('lesen', self::WOCHE);
	}

	// ---- Probe-Rückholung

	public function probeFaellig(): bool {
		// Nach einem Fehler gleich wieder: Sonst stünde er noch wochenlang da, obwohl der nächste Lauf den Schaden ersetzt hat
		return $this->faellig('probe', self::MONAT) || Zeile::int(Zeile::feld($this->konfig->feld('pruefung'), 'probe'), 'fehler') > 0;
	}

	/**
	 * Eine zufällige Datei aus dem neuesten Stand holen. Jeder Block wird dabei entschlüsselt und nachgerechnet; ist das Original
	 * noch unverändert, muss es Byte für Byte gleich sein.
	 *
	 * @param array<array-key, mixed> $stand
	 * @return array{fertig: bool, stand: array<array-key, mixed>} am Ende: dateien, verglichen, fehler
	 * @throws ZielFehler
	 */
	public function probe(array $stand): array {
		if ($stand === []) {
			$stand = ['id' => $this->staende->namen()[0] ?? '', 'dateien' => 0, 'verglichen' => 0, 'fehler' => 0, 'versuche' => 0];
		}
		$versuche = Zeile::int($stand, 'versuche');
		if (Zeile::str($stand, 'id') === '' || Zeile::int($stand, 'dateien') >= self::PROBEN || $versuche >= 5 * self::PROBEN) {
			$this->merken('probe', ['zeit' => $this->zeit->getTime(), 'dateien' => Zeile::int($stand, 'dateien'),
				'verglichen' => Zeile::int($stand, 'verglichen'), 'fehler' => Zeile::int($stand, 'fehler')]);
			return ['fertig' => true, 'stand' => $stand];
		}
		$stand['versuche'] = $versuche + 1;
		try {
			$wurzeln = Zeile::feld($this->staende->lesen(Zeile::str($stand, 'id')), 'wurzeln');
			// meistens aus den Daten, sonst aus Apps und Themes
			$namen = array_map('strval', array_keys($wurzeln));
			$w = Zeile::feld($wurzeln, $versuche % 5 === 4 && $namen !== [] ? $namen[array_rand($namen)] : 'daten');
			$gefunden = $this->zufaelligeDatei(Zeile::str($w, 'baum'), Zeile::str($w, 'pfad'));
			if ($gefunden !== null) {
				$stand['dateien'] = Zeile::int($stand, 'dateien') + 1;
				$gleich = $this->vergleicheDatei($gefunden['eintrag'], $gefunden['pfad']);
				if ($gleich !== null) {
					$stand['verglichen'] = Zeile::int($stand, 'verglichen') + 1;
				}
				if ($gleich === false) {
					$this->schaden->melden();
					$stand['fehler'] = Zeile::int($stand, 'fehler') + 1;
				}
			}
		} catch (AblageFehler $e) {
			$this->schaden->melden();
			$this->schaden->beimLesen($e);
			$stand['dateien'] = Zeile::int($stand, 'dateien') + 1;
			$stand['fehler'] = Zeile::int($stand, 'fehler') + 1;
		}
		return ['fertig' => false, 'stand' => $stand];
	}

	/**
	 * Von oben nach unten je einen zufälligen Eintrag wählen, gewichtet nach der Zahl der Dateien darunter.
	 *
	 * @return array{eintrag: Eintrag, pfad: string}|null
	 */
	private function zufaelligeDatei(string $baum, string $pfad): ?array {
		while (true) {
			$wahl = null;
			$summe = 0;
			foreach ($this->leser->roh($baum) as $e) {
				$gewicht = $e['art'] === 'datei' ? 1 : $e['zahl'];
				$summe += $gewicht;
				if ($gewicht > 0 && random_int(1, $summe) <= $gewicht) {
					$wahl = $e;
				}
			}
			if ($wahl === null) {
				return null;
			}
			$pfad .= '/' . $wahl['name'];
			if ($wahl['baum'] === null) {
				return ['eintrag' => $wahl, 'pfad' => $pfad];
			}
			$baum = $wahl['baum'];
		}
	}

	/**
	 * @param Eintrag $e
	 * @return bool|null null = Original inzwischen verändert oder weg, nur die Blöcke geprüft
	 */
	private function vergleicheDatei(array $e, string $pfad): ?bool {
		$h = self::unveraendert($e, $pfad) ? @fopen($pfad, 'rb') : false;
		$zahl = $e['listen'] === [] ? count($e['bloecke']) : intdiv($e['groesse'] + BlockSenke::HOECHSTENS - 1, BlockSenke::HOECHSTENS);
		$gleich = true;
		$nr = 0;
		$laenge = 0;
		foreach ($this->leser->dateiBloecke($e) as $id) {
			if ($nr < self::PROBE_BLOECKE || $nr >= $zahl - self::PROBE_BLOECKE) {
				$block = $this->quelle->holen('d', $id);
				$laenge += strlen($block);
				if ($h !== false && ($block === '' || stream_get_contents($h, strlen($block), $nr * BlockSenke::HOECHSTENS) !== $block)) {
					$gleich = false;
				}
			}
			$nr++;
		}
		if ($h !== false) {
			fclose($h);
		}
		if ($nr <= 2 * self::PROBE_BLOECKE && $laenge !== $e['groesse']) {
			return false;
		}
		// Hat sich das Original während des Vergleichs geändert, sagt ein Unterschied nichts
		return $h !== false && self::unveraendert($e, $pfad) ? $gleich : null;
	}

	/** @param Eintrag $e */
	private static function unveraendert(array $e, string $pfad): bool {
		clearstatcache(true, $pfad);
		$s = @lstat($pfad);
		return $s !== false && !$e['unsicher'] && $s['size'] === $e['groesse'] && $s['mtime'] === $e['mtime'] && $s['ctime'] === $e['ctime'] && $s['ino'] === $e['inode'];
	}

	// ---- Ergebnis

	/** @param array<string, int> $ergebnis */
	private function merken(string $was, array $ergebnis): void {
		$this->konfig->feldMerken('pruefung', [$was => $ergebnis] + $this->konfig->feld('pruefung'));
	}

	private function faellig(string $was, int $abstand): bool {
		return abs($this->zeit->getTime() - Zeile::int(Zeile::feld($this->konfig->feld('pruefung'), $was), 'zeit')) >= $abstand;
	}

	/** Fortlaufend, ohne Uhr: Trüge ein fehlender Pack von früher dieselbe Marke, gälte er als gesehen */
	private function neueMarke(): int {
		// Ein anderer Prozess kann sie inzwischen erhöht haben
		$this->konfig->auffrischen();
		$marke = max($this->konfig->merker('liste_marke'), $this->register->letzteMarke()) + 1;
		$this->konfig->merken('liste_marke', $marke);
		return $marke;
	}
}
