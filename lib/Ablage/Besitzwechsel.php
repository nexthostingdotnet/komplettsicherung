<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Eine Ablage hat genau einen Server, der hineinschreibt und dort aufräumt. Verbindet sich ein anderer damit, darf er lesen und
 * zurückholen; zum Sichern muss der Admin ausdrücklich zustimmen, dass er die Ablage übernimmt. Der bisherige hört vor seinem nächsten
 * Lauf auf und kann auf demselben Weg wieder übernehmen.
 *
 * Kein Ziel kann bedingt schreiben. Deshalb: zuerst die Sperre nehmen (sie zeigt auch, ob der andere gerade arbeitet), dann eintragen
 * und noch einmal lesen. Schreiben trotzdem zwei gleichzeitig, bleibt eine Fassung liegen, und kopfPruefen() vor jedem Lauf
 * entscheidet auf beiden Servern nach ihr.
 */
class Besitzwechsel {
	public function __construct(
		private AblageDienst $dienst,
		private Sperre $sperre,
		private Staende $staende,
		private Unerreichbar $unerreichbar,
		private Schadensliste $schaeden,
		private Blockregister $register,
		private Laufablage $laeufe,
		private Vermietung $miete,
		private Konfig $konfig,
		private Melder $melder,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Muss dieser Server die Ablage erst übernehmen, bevor er sichern darf? Fragt das Ziel nicht: Was ein anderer inzwischen geändert hat,
	 * zeigt erst der nächste Lauf.
	 *
	 * @return array{name: string, seit: int, stand: string}|null null = nein. name ist der Server, der sie jetzt führt, leer = unbekannt; stand gehört zu bestaetigen()
	 */
	public function noetig(): ?array {
		try {
			$b = $this->dienst->besitzer();
		} catch (LaufFehler) {
			// Datenverzeichnis nicht da: Das sagt der Lauf genauer
			return null;
		}
		return $b === null || $b['hier'] ? null : ['name' => $b['name'], 'seit' => $b['seit'], 'stand' => $this->dienst->besitzstand()];
	}

	/**
	 * Der Admin stimmt zu: Ab jetzt sichert dieser Server in die Ablage und räumt dort alle Stände auf, auch die des bisherigen.
	 *
	 * @param string $gesehen AblageDienst::besitzstand() zu dem Server, den der Admin dabei vor sich hatte. Führt inzwischen ein anderer die
	 *                        Ablage, galt die Zustimmung nicht ihm, und nichts ändert sich.
	 * @throws LaufFehler BELEGT, wenn hier gerade etwas läuft
	 * @throws AblageFehler BESITZER_GEAENDERT, siehe $gesehen; BELEGT, wenn der andere Server gerade sichert (seine Sperre gilt höchstens 30 Minuten); ANDERER_SERVER, wenn im selben Augenblick ein dritter übernommen hat
	 * @throws ZielFehler
	 */
	public function bestaetigen(string $gesehen): void {
		if (!$this->miete->nehmen()) {
			throw new LaufFehler(LaufFehler::BELEGT);
		}
		try {
			if ($this->laeufe->offen() !== null) {
				throw new LaufFehler(LaufFehler::BELEGT);
			}
			$this->sperre->nehmen();
			try {
				$this->dienst->besitzVergleichen($gesehen);
				// Vor dem Eintragen: Bricht es dazwischen ab, ist nur neu aufgebaut worden, was sich aus dem Ziel aufbauen lässt
				$this->vonVorn();
				$this->dienst->besitzNehmen($gesehen);
				$this->dienst->kopfPruefen();
				$this->sichtGilt();
				$this->konfig->merken('nummer_offen', 0);
			} finally {
				try {
					$this->sperre->freigeben();
				} catch (ZielFehler) {
					// Läuft von selbst ab
				}
			}
			$this->melder->wiederBesitzer();
		} finally {
			$this->miete->freigeben();
			$this->dienst->schliessen();
		}
	}

	/**
	 * Eine an Ort und Stelle zurückgeholte Nextcloud hat noch nichts an der Ablage geändert: vorher die Nummer in kopf.json erhöhen, damit
	 * die vorige es merkt, falls sie zurückkommt. Bei jedem Lauf nach kopfPruefen() aufrufen.
	 */
	public function nummerNachholen(): void {
		if ($this->konfig->merker('nummer_offen') === 1 && $this->dienst->nummerErhoehen()) {
			$this->konfig->merken('nummer_offen', 0);
		}
	}

	/** Weiß dieser Server über die Ablage nur Überholtes? Dann vor dem nächsten Schreiben vonVorn() und danach sichtGilt(). */
	public function sichtAlt(): bool {
		return $this->konfig->merker('sicht_alt') === 1;
	}

	public function sichtGilt(): void {
		$this->konfig->merken('sicht_alt', 0);
	}

	/**
	 * Was dieser Server über die Ablage weiß, kann überholt sein: Ein anderer hat inzwischen gesichert und gelöscht. Verzeichnis neu
	 * aufbauen, begonnenes Löschen vergessen, beim nächsten Mal alle Dateien lesen. Welche Packs schadhaft sind, bleibt bekannt, und was
	 * der andere davon wusste, kommt mit dem Index dazu (Schadensliste).
	 */
	public function vonVorn(): void {
		// Verschweigt ihn nur die Auflistung, wird er weiter erwartet. Was wirklich weg ist, kann der andere nach seinen Regeln gelöscht haben
		$da = [...$this->staende->namen(), ...$this->unerreichbar->vermisste()['da']];
		// Gleich, nicht erst mit dem Index beim nächsten Lauf: Bis dahin gälte in der Übersicht jeder Stand als heil
		$this->schaeden->laden(true);
		$this->register->neuAufbauen();
		$this->konfig->feldMerken('schadensliste', []);
		foreach (['gc_rest', 'gc_menge', 'gc_portion', 'gc_zuletzt', 'alles_lesen', 'vormerkungen_alt'] as $m) {
			$this->konfig->merken($m, 0);
		}
		if ($this->register->summe()['defekt'] > 0) {
			$this->konfig->schadenMelden();
		}
		if ($da !== []) {
			$this->konfig->merken('stand_ungeprueft', 1);
		}
		$this->konfig->fremdeStaendeMerken($this->laeufe->fremdeStaende($da));
		// Was hier früher schon einmal nicht lesbar war, kann dazwischen heil gewesen sein: Jede Frist beginnt neu
		$this->konfig->feldMerken('unerreichbar', []);
		$this->konfig->neueEpoche();
		$this->konfig->merken('voll_noetig', 1);
		$this->laeufe->standWeg(array_values(array_diff($this->laeufe->bekannteStaende(), $da)));
		if ($this->konfig->zeitplanAn()) {
			// Sonst hieße es sofort, die letzte Sicherung sei zu lange her
			$this->konfig->merken('zeitplan_seit', $this->zeit->getTime());
		}
	}
}
