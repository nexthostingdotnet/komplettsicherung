<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Krypto\Umschlag;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Index am Ziel: index/<id> mit einer JSON-Zeile je Pack. Das örtliche Blockregister wird daraus gefüllt; fehlt oder ändert sich
 * etwas, wird es neu aufgebaut. Nicht lesbare Index-Dateien ersetzt das Verzeichnis am Ende jedes Packs.
 */
class Index {
	/** Klartext je Index-Datei */
	private const ZIEL = 4194304;
	private const HOECHSTENS = 33554432;
	/** Kommen seit dem letzten Zusammenfassen so viele Index-Dateien dazu oder wächst ihre Zahl um die Hälfte, wird wieder zusammengefasst */
	private const ZU_VIELE = 60;

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Schadensliste $schaeden,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Register mit dem Ziel abgleichen. Mehrmals aufrufen, bis fertig. Lässt das Ziel gerade kein Löschen zu (VOLL), bleiben ersetzte
	 * Index-Dateien als solche gemerkt und werden später gelöscht.
	 *
	 * @return array{fertig: bool, unlesbar: int} unlesbar = Index-Dateien, die sich nicht öffnen lassen
	 * @throws ZielFehler
	 */
	public function abgleichen(Zeitbudget $budget, bool $loeschenErlaubt): array {
		$ablage = $this->zugang->ablage();
		// Zuerst, was hier bekannt ist: Schreibt ein anderer Prozess gerade eine neue Datei, fehlt sie sonst scheinbar am Ziel
		$bekannt = $this->register->indexNamen();
		$dort = [];
		foreach ($ablage->ziel->auflisten(Namen::INDEX) as $name => $_) {
			$id = Namen::idUnter(Namen::INDEX, $name);
			if ($id !== null) {
				$dort[$id] = true;
			}
		}
		foreach ($bekannt as $id => $zustand) {
			if ($zustand === Blockregister::INDEX_WEG) {
				if ($loeschenErlaubt) {
					try {
						if (isset($dort[$id])) {
							$ablage->ziel->loeschen(Namen::INDEX . '/' . $id);
						}
						$this->register->indexVergessen($id);
					} catch (ZielFehler $e) {
						if ($e->getMessage() !== ZielFehler::VOLL) {
							throw $e;
						}
						$loeschenErlaubt = false;
					}
				}
				unset($dort[$id]);
			} elseif (!isset($dort[$id])) {
				if (($this->register->indexNamen()[$id] ?? Blockregister::INDEX_WEG) === Blockregister::INDEX_WEG) {
					// Der laufende Prozess hat sie eben ersetzt
					continue;
				}
				// Index-Datei verschwunden: Was sie beschrieb, gilt nicht mehr. Neu aufbauen. Mit den Einträgen gehen auch ihre Marken, und ein
				// Aufräumen, das gerade zählt, hielte sonst alles für überflüssig. Fehlt auch ein Pack, den nur sie nannte, vermisst ihn die
				// Auflistung nicht: Es braucht einen Durchgang durch alle Stände
				$this->register->indexVerwerfen();
				$this->konfig->neueEpoche();
				$this->konfig->schadenMelden();
				$bekannt = [];
				break;
			}
		}
		if ($bekannt === [] || $this->konfig->feld('schadensliste') === []) {
			$staende = $this->staendeDa($ablage);
			if ($bekannt === [] && $staende) {
				// Neuer Server, verlorene Datenbank, neu verbunden: Fehlt mit einer Index-Datei ein Pack, den nur sie nannte, vermisst ihn hier niemand
				$this->konfig->merken('stand_ungeprueft', 1);
			}
			$this->schaeden->laden($bekannt !== [] || ($dort === [] && !$staende));
		}
		$neu = false;
		// Neueste zuerst: Steht ein Block in zwei Packs, hat der spätere einen fehlenden oder beschädigten ersetzt und gilt
		krsort($dort, SORT_STRING);
		foreach (array_keys($dort) as $id) {
			if (isset($bekannt[$id])) {
				continue;
			}
			$neu = true;
			$this->laden($ablage, $id);
			if ($budget->abgelaufen()) {
				return ['fertig' => false, 'unlesbar' => 0];
			}
		}
		if ($neu) {
			$this->vormerkungenLaden($ablage);
		}
		return ['fertig' => true, 'unlesbar' => count(array_filter($this->register->indexNamen(), static fn (int $z): bool => $z === Blockregister::INDEX_UNLESBAR))];
	}

	/**
	 * Schreibt eine Index-Datei über Packs, die noch in keinem Index stehen.
	 *
	 * @return bool true = es gibt nichts mehr zu schreiben
	 */
	public function schreibenNeue(): bool {
		return $this->eineDatei(false, 0) === null;
	}

	/**
	 * Schreibt den Index neu (nach dem Aussortieren von Packs oder bei zu vielen kleinen Dateien). Je Aufruf eine Datei.
	 *
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf
	 * @return array{fertig: bool, stand: array<string, mixed>}
	 */
	public function neuSchreiben(array $stand): array {
		$alt = $stand === [] ? array_map('strval', array_keys($this->register->indexNamen())) : Zeile::texte($stand, 'alt');
		$nach = $this->eineDatei(true, Zeile::int($stand, 'nach'));
		if ($nach !== null) {
			return ['fertig' => false, 'stand' => ['alt' => $alt, 'nach' => $nach]];
		}
		foreach ($alt as $id) {
			$this->register->indexMerken($id, Blockregister::INDEX_WEG);
		}
		$this->konfig->merken('index_zahl', $this->zahl());
		return ['fertig' => true, 'stand' => []];
	}

	/** Im Index am Ziel stehen Packs, die es dort nicht mehr gibt: Beim nächsten Mal auf jeden Fall neu schreiben */
	public function veraltet(): void {
		$this->konfig->merken('index_zahl', -1);
	}

	/** Lohnt es sich, den Index zusammenzufassen? Eine große Ablage braucht immer viele Dateien, deshalb zählt der Zuwachs. */
	public function zuViele(): bool {
		$zuletzt = $this->konfig->merker('index_zahl');
		return $zuletzt < 0 || $this->zahl() > $zuletzt + max(self::ZU_VIELE, intdiv($zuletzt, 2));
	}

	private function zahl(): int {
		return count(array_filter($this->register->indexNamen(), static fn (int $z): bool => $z !== Blockregister::INDEX_WEG));
	}

	/** Nennt keine Index-Datei am Ziel einen Pack, von dem man hier nichts davon weiß? Stirbt der Prozess gleich nach dem Schreiben einer Datei, ist es so. */
	public function alleBekannt(): bool {
		$bekannt = $this->register->indexNamen();
		foreach ($this->zugang->ablage()->ziel->auflisten(Namen::INDEX) as $name => $_) {
			if (!isset($bekannt[(string)Namen::idUnter(Namen::INDEX, $name)])) {
				return false;
			}
		}
		return true;
	}

	/** Ersetzte Index-Dateien am Ziel löschen */
	public function alteLoeschen(): void {
		$ziel = $this->zugang->ablage()->ziel;
		foreach ($this->register->indexNamen() as $id => $zustand) {
			if ($zustand === Blockregister::INDEX_WEG) {
				$ziel->loeschen(Namen::INDEX . '/' . $id);
				$this->register->indexVergessen($id);
			}
		}
	}

	/** @return int|null letzter enthaltener Pack, null = nichts geschrieben */
	private function eineDatei(bool $alle, int $nach): ?int {
		$text = '';
		$packs = [];
		foreach ($this->register->fuerIndex($alle, $nach) as $p) {
			$text .= json_encode(['p' => $p['name'], 'g' => $p['groesse'], 'b' => $p['bloecke']], JSON_THROW_ON_ERROR) . "\n";
			$packs[] = $p['id'];
			if (strlen($text) >= self::ZIEL) {
				break;
			}
		}
		if ($packs === []) {
			return null;
		}
		$ablage = $this->zugang->ablage();
		// Nach allen bisherigen, auch in derselben Sekunde oder wenn die Uhr zurückgestellt wurde: Steht ein Block in zwei Dateien, gilt die neueste
		$id = Namen::neueIdNach($this->zeit->getTime(), array_map('strval', array_keys($this->register->indexNamen())));
		$ablage->ziel->schreiben(Namen::INDEX . '/' . $id, $ablage->verschliessen(Umschlag::INDEX, $id, $text));
		$this->register->indexGeschrieben($id, $packs);
		return $packs[count($packs) - 1];
	}

	private function staendeDa(Ablage $ablage): bool {
		foreach ($ablage->ziel->auflisten(Namen::STAENDE) as $_) {
			return true;
		}
		return false;
	}

	private function laden(Ablage $ablage, string $id): void {
		try {
			$text = $ablage->oeffnen(Umschlag::INDEX, $id, $ablage->lesen(Namen::INDEX . '/' . $id, self::HOECHSTENS), 2 * self::HOECHSTENS);
			$ab = 0;
			while (($ende = strpos($text, "\n", $ab)) !== false) {
				$d = Zeile::ausJson(substr($text, $ab, $ende - $ab), 5);
				$ab = $ende + 1;
				$groesse = Zeile::int($d, 'g');
				$bloecke = PackDatei::bloeckePruefen(Zeile::feld($d, 'b'), $groesse);
				if ($bloecke === null || !Namen::istId(Zeile::str($d, 'p'))) {
					throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::INDEX . '/' . $id);
				}
				$this->register->packEintragen(Zeile::str($d, 'p'), $groesse, null, $bloecke, true);
			}
			$this->register->indexMerken($id, Blockregister::INDEX_GELADEN);
		} catch (AblageFehler) {
			$this->register->indexMerken($id, Blockregister::INDEX_UNLESBAR);
			$this->konfig->schadenMelden();
		}
	}

	/** Nur die neueste Liste gilt. Ältere können liegen geblieben sein, wenn das Ziel ihr Löschen ablehnte. */
	private function vormerkungenLaden(Ablage $ablage): void {
		$ids = [];
		foreach ($ablage->ziel->auflisten(Namen::LOESCHEN) as $name => $_) {
			$id = Namen::idUnter(Namen::LOESCHEN, $name);
			if ($id !== null) {
				$ids[] = $id;
			}
		}
		$neueste = $ids === [] ? '' : Namen::zeitTeil(max($ids));
		foreach ($ids as $id) {
			if (Namen::zeitTeil($id) !== $neueste) {
				continue;
			}
			$name = Namen::LOESCHEN . '/' . $id;
			try {
				$d = Zeile::ausJson($ablage->oeffnen(Umschlag::LOESCHEN, $id, $ablage->lesen($name, self::HOECHSTENS), 2 * self::HOECHSTENS), 4);
			} catch (AblageFehler) {
				// Verlorene Vormerkung: Die Frist beginnt neu, gelöscht wird nur später
				continue;
			}
			$umgepackt = Zeile::feld($d, 'nach');
			/** @var mixed $seit */
			foreach (Zeile::feld($d, 'packs') as $pack => $seit) {
				if (is_string($pack) && is_int($seit) && $seit > 0) {
					$this->register->vormerkungLaden($pack, $seit, Zeile::str($umgepackt, $pack));
				}
			}
		}
	}

	/** Liste der vorgemerkten Packs am Ziel erneuern: erst die neue Datei, dann die alten löschen. Passt die neue nicht mehr hin, gilt die alte weiter. */
	public function vormerkungenSchreiben(int $zeit): void {
		$ablage = $this->zugang->ablage();
		$alte = [];
		foreach ($ablage->ziel->auflisten(Namen::LOESCHEN) as $name => $_) {
			$id = Namen::idUnter(Namen::LOESCHEN, $name);
			if ($id !== null) {
				$alte[] = $id;
			}
		}
		// Alle Teile mit derselben Zeit, und nach denen von vorhin: Sonst gälten beide Listen
		$kennzeit = (int)hexdec(Namen::zeitTeil(Namen::neueIdNach($zeit, $alte)));
		$umgepackt = $this->register->umgepackte();
		$teil = [];
		try {
			foreach ($this->register->vorgemerkte() as $pack => $seit) {
				$teil[$pack] = $seit;
				if (count($teil) >= 50000) {
					$this->vormerkungSchreiben($ablage, $teil, $umgepackt, $zeit, $kennzeit);
					$teil = [];
				}
			}
			if ($teil !== []) {
				$this->vormerkungSchreiben($ablage, $teil, $umgepackt, $zeit, $kennzeit);
			}
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return;
		}
		$this->konfig->merken('vormerkungen_alt', 0);
		foreach ($alte as $id) {
			$ablage->ziel->loeschen(Namen::LOESCHEN . '/' . $id);
		}
	}

	/**
	 * @param array<string, int> $packs
	 * @param array<string, string> $umgepackt
	 */
	private function vormerkungSchreiben(Ablage $ablage, array $packs, array $umgepackt, int $zeit, int $kennzeit): void {
		$id = Namen::neueId($kennzeit);
		$ablage->ziel->schreiben(Namen::LOESCHEN . '/' . $id, $ablage->verschliessen(Umschlag::LOESCHEN, $id, json_encode(['zeit' => $zeit, 'packs' => $packs, 'nach' => array_intersect_key($umgepackt, $packs)], JSON_THROW_ON_ERROR)));
	}
}
