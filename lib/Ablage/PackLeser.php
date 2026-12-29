<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Liest Blöcke vom Ziel. Kleine Blöcke (Verzeichnisse, kleine Dateien) liegen nach einer frischen Sicherung hintereinander: Statt für jeden
 * einzeln anzufragen, holt der Leser dann bis zu 1 MiB am Stück und hält die letzten acht Fenster.
 *
 * Nach Monaten liegt vieles verstreut, und das meiste an 1 MiB wäre umsonst geladen. Wie das Vorauslesen eines Dateisystems beginnt er deshalb
 * an jeder neuen Stelle klein und verdoppelt, solange es dort weitergeht und das Geladene auch gebraucht wird. Große Blöcke gehören dazu: Was
 * hinter ihnen liegt, kommt mit derselben Anfrage. Über das Internet kostet jede Anfrage mehr als ein paar hundert KiB.
 */
class PackLeser implements BlockQuelle {
	private const FENSTER = 1048576;
	/** So viel wird an einer neuen Stelle über den Block hinaus geholt */
	private const ANFANG = 65536;
	/** Eine Lücke bis hierher zählt noch als „es geht weiter“ */
	private const LUECKE = 131072;
	private const FENSTER_ZAHL = 8;
	private const KLEIN = 262144;
	/** So viele Sekunden darf eine Web-Anfrage auf das Verzeichnis warten; danach bricht sie sonst der Server ab */
	private const WEB = 20;

	/** @var array<string, array{pack: string, ab: int, daten: string, kopf: int, vor: int, gelesen: int}> kopf = Länge des Blocks, für den geladen wurde; vor = so viel war darüber hinaus gewollt, das Pack-Ende kann es kürzen; gelesen = so viel davon wurde gebraucht */
	private array $fenster = [];
	/** So weit wurde zuletzt vorausgelesen, 0 = es lohnte sich nicht */
	private int $zuletzt = 0;
	/** Wie gründlich in diesem Prozess schon nachgesehen wurde: 1 = Index geladen, 2 = auch die Verzeichnisse aller Packs */
	private int $nachgesehen = 0;

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Verzeichnis $verzeichnis,
	) {
	}

	#[\Override]
	public function holen(string $art, string $id): string {
		$ort = Namen::istId($id) ? $this->register->finden($id) : null;
		while ($ort === null && Namen::istId($id) && $this->nachgesehen < 2) {
			$this->nachsehen();
			$ort = $this->register->finden($id);
		}
		if ($ort === null) {
			throw new AblageFehler(AblageFehler::BLOCK_FEHLT, $id);
		}
		$ablage = $this->zugang->ablage();
		try {
			$daten = $this->teil($ablage, $ort['pack'], $ort['groesse'], $ort['ab'], $ort['laenge']);
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::FEHLT) {
				throw $e;
			}
			if ($this->nachgesehen === 0) {
				// Vielleicht hat ihn ein anderer Server inzwischen umgepackt: im Index am Ziel nachsehen
				$this->nachsehen();
				if (($this->register->finden($id)['pack'] ?? $ort['pack']) !== $ort['pack']) {
					return $this->holen($art, $id);
				}
			}
			throw new AblageFehler(AblageFehler::BLOCK_FEHLT, Namen::pack($ort['pack']), $e);
		}
		return $ablage->krypto->entschluesseln($art, $id, $daten);
	}

	/** @throws LaufFehler VERZEICHNIS, wenn die Zeit nicht reicht; was geladen ist, bleibt */
	private function nachsehen(): void {
		$zeit = new Zeitbudget($this->imWeb() ? self::WEB : null);
		if (!($this->nachgesehen === 0 ? $this->verzeichnis->laden($zeit) : $this->verzeichnis->ausPacks($zeit))) {
			throw new LaufFehler(LaufFehler::VERZEICHNIS);
		}
		$this->nachgesehen++;
	}

	protected function imWeb(): bool {
		return PHP_SAPI !== 'cli';
	}

	private function teil(Ablage $ablage, string $pack, int $groesse, int $ab, int $laenge): string {
		$bis = $ab + $laenge;
		$weiter = null;
		foreach ($this->fenster as $k => $f) {
			if ($f['pack'] !== $pack || $ab < $f['ab']) {
				continue;
			}
			$ende = $f['ab'] + strlen($f['daten']);
			if ($bis <= $ende) {
				unset($this->fenster[$k]);
				$f['gelesen'] += $ab >= $f['ab'] + $f['kopf'] ? $laenge : 0;
				$this->fenster[$k] = $f;
				return substr($f['daten'], $ab - $f['ab'], $laenge);
			}
			if ($ab <= $ende + self::LUECKE && $f['vor'] >= ($weiter['vor'] ?? 0)) {
				$weiter = ['k' => $k] + $f;
			}
		}
		$anfang = '';
		if ($weiter !== null) {
			// Hier geht es weiter; das alte Fenster ist durchgelesen, und was davon zu diesem Block gehört, wird nicht noch einmal geladen
			unset($this->fenster[$weiter['k']]);
			$anfang = substr($weiter['daten'], $ab - $weiter['ab']);
			$dicht = 2 * ($weiter['gelesen'] + strlen($anfang)) >= strlen($weiter['daten']) - $weiter['kopf'];
			$vor = $dicht ? max(self::ANFANG, 2 * $weiter['vor']) : self::ANFANG;
			$this->zuletzt = $dicht ? $weiter['vor'] : 0;
		} elseif ($ab <= self::ANFANG && $this->zuletzt > 0) {
			// Der vorige Pack war dicht, und dieser wird von vorn gelesen: wohl derselbe frische Bestand
			$vor = $this->zuletzt;
		} else {
			$vor = $laenge > self::KLEIN ? 0 : self::ANFANG;
			$this->zuletzt = 0;
		}
		$vor = min(self::FENSTER, $vor);
		$von = $ab + strlen($anfang);
		$gewollt = max($bis - $von, min($bis + $vor, $groesse) - $von);
		try {
			$daten = $anfang . $ablage->ziel->lesenTeil(Namen::pack($pack), $von, $gewollt);
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::FEHLT || $gewollt === $bis - $von) {
				throw $e;
			}
			// Der Pack ist am Ziel kürzer, als er sein soll: Dieser Block kann trotzdem noch ganz da sein
			$vor = $this->zuletzt = 0;
			$daten = $anfang . $ablage->ziel->lesenTeil(Namen::pack($pack), $von, $bis - $von);
		}
		if (count($this->fenster) >= self::FENSTER_ZAHL) {
			array_shift($this->fenster);
		}
		// Ein kleiner Block bleibt mit im Fenster: Gleiche Dateien liegen oft in vielen Ordnern
		$kopf = $laenge > self::KLEIN ? 0 : $laenge;
		$this->fenster[$pack . ':' . $ab] = ['pack' => $pack, 'ab' => $bis - $kopf, 'daten' => $kopf === 0 ? substr($daten, $laenge) : $daten, 'kopf' => $kopf, 'vor' => $vor, 'gelesen' => 0];
		return substr($daten, 0, $laenge);
	}
}
