<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Aufraeumer;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackSchreiber;
use OCA\Komplettsicherung\Ablage\Platzreserve;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Schaden;
use OCA\Komplettsicherung\Ablage\Schadensliste;
use OCA\Komplettsicherung\Ablage\Sperre;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Verweisgang;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Quelle\Ausschluss;
use OCA\Komplettsicherung\Quelle\Dateigang;
use OCA\Komplettsicherung\Quelle\Dateileser;
use OCA\Komplettsicherung\Quelle\Nachgang;
use OCA\Komplettsicherung\Quelle\Nachsehen;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Quelle\Ordnerliste;
use OCA\Komplettsicherung\Quelle\Umgebung;
use OCA\Komplettsicherung\Quelle\Voraussetzungen;
use OCA\Komplettsicherung\Ziel\RaeumtReste;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Eine Sicherung von Anfang bis Ende (Plan 3):
 * vorbereiten → datenbank → dateien → nachsehen → abschliessen → aufraeumen → fertig.
 *
 * Jeder Zustand arbeitet in Stücken. Zwischen den Stücken wird der Zwischenstand gesichert; stirbt der Prozess, geht es genau dort
 * weiter. Der Stand am Ziel entsteht erst, wenn alle seine Blöcke nachweislich am Ziel liegen.
 */
class Sicherungslauf {
	public const VORBEREITEN = 'vorbereiten';
	public const DATENBANK = 'datenbank';
	public const DATEIEN = 'dateien';
	public const NACHSEHEN = 'nachsehen';
	public const ABSCHLIESSEN = 'abschliessen';
	public const AUFRAEUMEN = 'aufraeumen';

	/** Hinweise im Ergebnis, keine Fehler: Das Ziel lässt gerade kein Löschen oder Überschreiben zu, der nächste Lauf holt es nach */
	public const AUFGESCHOBEN = 'aufraeumen_aufgeschoben';
	public const SPERRE_ALT = 'sperre_alt';
	public const KOPF_ALT = 'kopf_alt';

	/** Abstand, in dem angefangene Dateien am Ziel gesucht werden */
	private const RESTE_ABSTAND = 604800;
	/** Abstand der Sicherungspunkte in Sekunden */
	private const PUNKT = 5.0;
	/** Einmal im Monat alles neu lesen */
	private const VOLL = 2592000;
	/** Beim Aufräumen so oft nachsehen, ob die Ablage noch diesem Server gehört */
	private const BESITZ = 300.0;
	/** So oft wird nach Verschobenem gesucht. Jede Runde betrifft nur noch, was sich während der vorigen änderte */
	private const NACHGAENGE = 5;

	private string $zustand = '';
	/** @var array<array-key, mixed> */
	private array $daten = [];
	private int $lauf = 0;
	private Stoppuhr $letzterPunkt;
	private Stoppuhr $besitzGeprueft;
	private Zeitbudget $budget;
	private ?Punkt $punkt = null;

	public function __construct(
		private Voraussetzungen $voraussetzungen,
		private AblageDienst $dienst,
		private Besitzwechsel $besitz,
		private Sperre $sperre,
		private Index $index,
		private Staende $staende,
		private Verweisgang $verweise,
		private Blockregister $register,
		private Aufraeumer $aufraeumer,
		private Platzreserve $reserve,
		private Pruefung $pruefung,
		private Schaden $schaden,
		private Schadensliste $schaeden,
		private PackSchreiber $senke,
		private BaumLeser $leser,
		private Ordnerliste $liste,
		private Dateileser $dateileser,
		private Nachsehen $nachsehen,
		private Nachgang $nachgang,
		private Umgebung $umgebung,
		private Nextcloudpfade $pfade,
		private Luecken $luecken,
		private Nachliste $nachliste,
		private Laufablage $laeufe,
		private Konfig $konfig,
		private Melder $melder,
		private IDBConnection $db,
		private IAppManager $apps,
		private ITimeFactory $zeit,
		private ?DatenbankQuelle $datenbank = null,
	) {
		$this->budget = new Zeitbudget(0);
		$this->letzterPunkt = new Stoppuhr();
		$this->besitzGeprueft = new Stoppuhr();
	}

	/** @return array<string, mixed> Zwischenstand für einen neuen Lauf */
	public static function anfang(bool $voll): array {
		return ['voll' => $voll];
	}

	/**
	 * @param array<array-key, mixed> $daten
	 * @return array<string, mixed>|null Ergebnis, wenn der Lauf fertig ist; null = Zeit um
	 */
	public function ausfuehren(int $lauf, string $ausloeser, string $zustand, array $daten, Zeitbudget $budget, Punkt $punkt): ?array {
		$this->lauf = $lauf;
		$this->zustand = $zustand;
		$this->daten = $daten;
		$this->budget = $budget;
		$this->punkt = $punkt;
		$this->letzterPunkt = new Stoppuhr();
		if ($zustand === self::VORBEREITEN && Zeile::str($daten, 'schritt') === '') {
			if (!$this->dienst->bestaetigt()) {
				throw new LaufFehler(LaufFehler::NICHT_BESTAETIGT);
			}
			$this->voraussetzungen->pruefen();
		}
		$this->besitzGeprueft = new Stoppuhr();
		$kopf = $this->dienst->kopfPruefen();
		if ($kopf === 'erneuert') {
			$this->daten['kopf_erneuert'] = true;
		} elseif ($kopf === 'veraltet') {
			$this->hinweis(self::KOPF_ALT);
		}
		$durchgehend = $this->sperre->nehmen();
		if (!$this->sperre->gehalten()) {
			$this->hinweis(self::SPERRE_ALT);
		}
		$this->besitz->nummerNachholen();
		if ($zustand === self::VORBEREITEN && Zeile::str($daten, 'schritt') === '') {
			$this->schaeden->nachsehen();
		}
		if ($this->besitz->sichtAlt()) {
			$this->neueSicht();
		} elseif (!$durchgehend && $zustand !== self::VORBEREITEN) {
			$this->daten['pause'] = ['schritt' => 'index'];
		}
		if (isset($this->daten['pause']) && !$this->nachPause()) {
			return null;
		}
		if (!$this->senke->laden(Zeile::feld($this->daten, 'packs'))) {
			$this->vonVorn($this->zustand === self::DATENBANK ? self::DATENBANK : self::DATEIEN);
		}
		while (true) {
			// Auch wenn gerade nur gelesen, gezählt oder gelöscht wird. Nach 30 Minuten ohne Erneuerung hielte ein anderer die Ablage für frei
			$this->sperre->erneuern();
			if (isset($this->daten['platz'])) {
				$weiter = $this->platzSchaffen();
			} else {
				try {
					$weiter = match ($this->zustand) {
						self::VORBEREITEN => $this->vorbereiten(),
						self::DATENBANK => $this->datenbank(),
						self::DATEIEN => $this->dateien(),
						self::NACHSEHEN => $this->nachsehen(),
						self::ABSCHLIESSEN => $this->abschliessen($ausloeser),
						self::AUFRAEUMEN => $this->aufraeumen(),
						default => throw new LaufFehler(LaufFehler::INTERN),
					};
				} catch (ZielFehler $e) {
					if ($e->getMessage() !== ZielFehler::VOLL || !$this->platzBrauchen()) {
						throw $e;
					}
					$weiter = null;
				} catch (AblageFehler $e) {
					if (!in_array($e->getMessage(), [AblageFehler::BLOCK_FEHLT, AblageFehler::BESCHAEDIGT], true) || !in_array($this->zustand, [self::DATENBANK, self::DATEIEN, self::NACHSEHEN, self::ABSCHLIESSEN], true)) {
						throw $e;
					}
					// Ein Verzeichnis, auf das sich diese Sicherung stützt, ist nicht mehr heil. Bliebe es dabei, scheiterte die nächste genauso
					$this->schaden->beimLesen($e);
					if (!$this->nochEinmal()) {
						throw $e;
					}
					$weiter = null;
				}
			}
			if ($weiter !== null) {
				if ($weiter === Laufablage::FERTIG) {
					$this->schaeden->schreiben();
					return $this->fertig();
				}
				$this->zustand = $weiter;
				$this->punktSetzen();
			} elseif ($this->letzterPunkt->vergangen() >= self::PUNKT) {
				$this->punktSetzen();
			}
			if ($this->budget->abgelaufen()) {
				$this->punktSetzen();
				return null;
			}
		}
	}

	/**
	 * Unsere Sperre war abgelaufen: Eine andere Nextcloud kann in dieser Ablage inzwischen gesichert und gelöscht haben, auch Packs, die
	 * dieser Lauf schon hochgeladen hat, denn noch braucht sie kein Stand. Also nachsehen, was noch da ist.
	 *
	 * @return bool false = Zeit um
	 */
	private function nachPause(): bool {
		while (true) {
			$p = Zeile::feld($this->daten, 'pause');
			if (Zeile::str($p, 'schritt') === 'index') {
				if ($this->index->abgleichen($this->budget, !$this->konfig->nurAnhaengen() && $this->sperre->gehalten())['fertig']) {
					$this->daten['pause'] = ['schritt' => 'liste', 'st' => []];
				}
			} else {
				$r = $this->pruefung->auflisten(Zeile::feld($p, 'st'));
				$this->daten['pause'] = ['schritt' => 'liste', 'st' => $r['stand']];
				if ($r['fertig']) {
					unset($this->daten['pause']);
					if ($this->zustand === self::AUFRAEUMEN) {
						// Ein neuer Stand der anderen kann brauchen, was hier schon zum Löschen anstand
						$this->aufraeumer->vonVorn();
						$this->daten['schritt'] = '';
						$this->daten['st'] = [];
					} elseif (Zeile::int($r['stand'], 'fehlend') > 0) {
						$this->zustand = self::VORBEREITEN;
						$this->daten = self::anfang(Zeile::bool($this->daten, 'voll'));
					}
				}
			}
			$this->punkt?->setzen($this->zustand, $this->daten);
			if (!isset($this->daten['pause'])) {
				return true;
			}
			if ($this->budget->abgelaufen()) {
				return false;
			}
		}
	}

	/**
	 * Alles, was dieser Server über die Ablage weiß, ist überholt. Was dieser Lauf schon getan hat, beruht darauf: von vorn. Erst wenn das
	 * festgehalten ist, gilt die Sicht wieder.
	 */
	private function neueSicht(): void {
		$this->besitz->vonVorn();
		if ($this->zustand === self::AUFRAEUMEN) {
			$this->daten['pause'] = ['schritt' => 'index'];
		} else {
			$this->zustand = self::VORBEREITEN;
			$this->daten = $this->behalten() + self::anfang(true);
		}
		$this->punkt?->setzen($this->zustand, $this->daten);
		$this->besitz->sichtGilt();
	}

	/** Aufräumen nach Ende oder Abbruch. Das Ziel ist danach für andere frei. */
	public function loslassen(): void {
		$this->senke->verwerfen();
		$this->sperre->freigeben();
	}

	/** Alles vom Lauf entfernen, was nur während des Laufs gebraucht wird */
	public function vergessen(int $lauf): void {
		$this->luecken->leeren($lauf);
		$this->nachliste->leeren($lauf);
	}

	private function hinweis(string $code): void {
		$this->daten['hinweise'] = array_values(array_unique([...Zeile::texte($this->daten, 'hinweise'), $code]));
	}

	private function punktSetzen(): void {
		$this->daten['neu_bytes'] = Zeile::int($this->daten, 'neu_bytes') + $this->senke->neueBytes();
		$this->daten['packs'] = $this->senke->sichern();
		$this->punkt?->setzen($this->zustand, $this->daten);
		$this->letzterPunkt->neu();
		// Nicht erst am Ende: Fällt dieser Server vorher aus, soll der nächste es wissen
		$this->schaeden->schreiben();
	}

	/**
	 * Das Ziel ist voll. Aufgeräumt wird sonst erst nach einer gelungenen Sicherung, und die gelingt nun nicht mehr. Deshalb jetzt, einmal je Lauf.
	 * Danach beginnt er von vorn: Er kann sich auf Packs verlassen haben, die gleich gelöscht werden. Was er schon hochgeladen hat, bleibt.
	 * Reicht es auch dann nicht, ist er gescheitert, und der Rest vom Platz ist für das Umpacken: Sonst füllte jeder Lauf aufs Neue, was in der Woche davor
	 * frei wurde, und was in halb gebrauchten Packs steckt, käme nie frei.
	 *
	 * @return bool false = hier lässt sich nichts tun
	 */
	private function platzBrauchen(): bool {
		if ($this->konfig->merker('platz_voll') <= 0) {
			$this->konfig->merken('platz_voll', $this->zeit->getTime());
		}
		if ($this->konfig->merker('knapp_seit') === 0) {
			$this->konfig->merken('knapp_seit', $this->zeit->getTime());
		}
		$gescheitert = Zeile::bool($this->daten, 'platz_versucht');
		if (Zeile::bool($this->daten, 'platz_zuletzt') || $this->konfig->nurAnhaengen() || !$this->sperre->gehalten() || $this->staende->namen() === []) {
			return false;
		}
		$this->zustand = self::VORBEREITEN;
		$this->daten = ['platz' => ['eng' => true, 'gescheitert' => $gescheitert], 'platz_versucht' => true, 'platz_zuletzt' => $gescheitert, 'platz_vorher' => $this->register->summe()['bytes']] + $this->behalten() + self::anfang(Zeile::bool($this->daten, 'voll'));
		$this->senke->laden([]);
		$this->punktSetzen();
		return true;
	}

	/** @throws ZielFehler VOLL, wenn nichts frei wurde oder das Umpacken den Platz bekam */
	private function platzSchaffen(): null {
		$st = Zeile::feld($this->daten, 'platz');
		if (!isset($st['reste'])) {
			$ziel = $this->dienst->ablage()->ziel;
			$st['reste'] = $ziel instanceof RaeumtReste ? $ziel->resteLoeschen() : 0;
			// Hat sie danach schon wieder nicht gepasst, bekommt das Umpacken alles
			$r = Zeile::bool($this->daten, 'platz_zuletzt') ? ['frei' => $this->reserve->freigeben(), 'bleibt' => false] : $this->reserve->teilen(false);
			$st['reserve'] = $r['frei'];
			$st['luft'] = $st['reste'] > 0 || $r['frei'] > 0 || $r['bleibt'];
			$this->daten['platz'] = $st;
		}
		// Starb der Prozess gleich nach dem Löschen, zählt es keiner mehr
		$st['luft'] = Zeile::bool($st, 'luft') || $this->register->summe()['bytes'] < Zeile::int($this->daten, 'platz_vorher');
		$r = $this->alteWegraeumen(array_diff_key($st, ['reste' => 0, 'reserve' => 0]));
		if (!$r['fertig']) {
			$this->daten['platz'] = ['reste' => $st['reste'], 'reserve' => Zeile::int($st, 'reserve')] + $r['stand'];
			return null;
		}
		unset($this->daten['platz']);
		$this->punktSetzen();
		$umgepackt = Zeile::feld($r['stand'], 'umpacken');
		// Starb der Prozess nach dem Löschen, zählt keiner mehr, was weg ist. Dem Verzeichnis sieht man es an
		if (Zeile::int($umgepackt, 'packs') + Zeile::int($umgepackt, 'verworfen') > 0
			|| (Zeile::int($st, 'reste') + max(0, Zeile::int($st, 'reserve')) + Zeile::int($r['stand'], 'geloescht') + Zeile::int($r['stand'], 'packs_geloescht') === 0
				&& $this->register->summe()['bytes'] >= Zeile::int($this->daten, 'platz_vorher'))) {
			throw new ZielFehler(ZielFehler::VOLL);
		}
		// Mindestens so viel ist jetzt frei. Was die Sicherung davon übrig lässt, dient danach dem Umpacken
		$frei = Zeile::int($this->daten, 'platz_vorher') - $this->register->summe()['bytes'] + Zeile::int($st, 'reserve');
		$this->daten['platz_frei'] = max(0, $frei + (Zeile::bool($this->daten, 'platz_zuletzt') ? 0 : $this->reserve->teilen(true)['frei']));
		return null;
	}

	/** @return array<string, mixed> was auch gilt, wenn der Lauf neu ansetzt */
	private function behalten(): array {
		return ['kopf_erneuert' => Zeile::bool($this->daten, 'kopf_erneuert'), 'hinweise' => Zeile::texte($this->daten, 'hinweise')];
	}

	/**
	 * Etwas fehlt am Ziel, obwohl das Verzeichnis es kannte: nachsehen, was noch fehlt, und dann alle Dateien neu lesen, einmal je Lauf.
	 *
	 * @return bool false = das war schon der zweite Versuch
	 */
	private function nochEinmal(): bool {
		if (Zeile::bool($this->daten, 'wiederholt')) {
			return false;
		}
		$this->zustand = self::VORBEREITEN;
		$this->daten = ['schritt' => 'auflisten', 'wiederholt' => true, 'platz_versucht' => Zeile::bool($this->daten, 'platz_versucht')] + $this->behalten() + self::anfang(true);
		$this->senke->laden([]);
		$this->punktSetzen();
		return true;
	}

	/** Gemerkte Blöcke sind verloren (Arbeitsordner geleert): ab hier neu. Was schon am Ziel liegt, wird nicht noch einmal übertragen. */
	private function vonVorn(string $zustand): void {
		$this->nachliste->leeren($this->lauf);
		unset($this->daten['gang'], $this->daten['nach'], $this->daten['nachgang'], $this->daten['ab'], $this->daten['teile']);
		if ($zustand === self::DATENBANK) {
			unset($this->daten['db']);
		}
		$this->zustand = $zustand;
		$this->daten['packs'] = [];
	}

	private function vorbereiten(): ?string {
		$schritt = Zeile::str($this->daten, 'schritt');
		if ($schritt === '') {
			$r = $this->index->abgleichen($this->budget, !$this->konfig->nurAnhaengen() && $this->sperre->gehalten());
			if ($r['fertig']) {
				$this->daten['schritt'] = $r['unlesbar'] > 0 ? 'nachlesen' : 'auswahl';
			}
			return null;
		}
		if ($schritt === 'auflisten') {
			$r = $this->pruefung->auflisten(Zeile::feld($this->daten, 'liste'));
			$this->daten['liste'] = $r['fertig'] ? [] : $r['stand'];
			$this->daten['schritt'] = $r['fertig'] ? 'auswahl' : $schritt;
			return null;
		}
		if ($schritt === 'nachlesen') {
			// Index beschädigt: Die Packs nennen ihren Inhalt am Ende selbst
			$r = $this->pruefung->auflisten(Zeile::feld($this->daten, 'liste'));
			$this->daten['liste'] = $r['fertig'] ? [] : $r['stand'];
			$this->daten['schritt'] = $r['fertig'] ? 'index_neu' : $schritt;
			$this->daten['index_erneuert'] = true;
			return null;
		}
		if ($schritt === 'index_neu') {
			$r = $this->index->neuSchreiben(Zeile::feld($this->daten, 'index'));
			$this->daten['index'] = $r['stand'];
			$this->daten['schritt'] = $r['fertig'] ? 'auswahl' : $schritt;
			return null;
		}

		$jetzt = $this->zeit->getTime();
		$letzter = [];
		foreach ($this->staende->liste() as $s) {
			if (!$s['lesbar'] || $s['zukunft']) {
				continue;
			}
			$ganz = $this->staende->lesen($s['id']);
			if (Zeile::str($ganz, 'instanceid') === $this->pfade->instanz()) {
				$letzter = $ganz;
				break;
			}
		}
		$voll = Zeile::bool($this->daten, 'voll') || $letzter === [] || $this->konfig->merker('voll_noetig') === 1
			|| abs($jetzt - $this->konfig->merker('voll_zuletzt')) >= self::VOLL;
		$this->luecken->leeren($this->lauf);
		$this->nachliste->leeren($this->lauf);
		$this->umgebung->fremdesVermerken($this->lauf);
		$this->daten = [
			'voll' => $voll,
			'stand' => Namen::neuerStand($jetzt),
			'zeit' => $jetzt,
			'seit' => $this->nachgang->jetzt(),
			'alte' => $voll ? [] : Zeile::feld($letzter, 'wurzeln'),
			'kopf_erneuert' => Zeile::bool($this->daten, 'kopf_erneuert'),
			'index_erneuert' => Zeile::bool($this->daten, 'index_erneuert'),
			'hinweise' => Zeile::texte($this->daten, 'hinweise'),
			'platz_versucht' => Zeile::bool($this->daten, 'platz_versucht'),
			'wiederholt' => Zeile::bool($this->daten, 'wiederholt'),
		];
		return self::DATENBANK;
	}

	private function datenbank(): ?string {
		if ($this->datenbank === null) {
			$this->luecken->merken($this->lauf, Luecken::DATENBANK_FEHLT, '');
			$this->daten['db'] = ['ergebnis' => null, 'genau' => false];
			return self::DATEIEN;
		}
		$this->senke->zurueckhalten(true);
		try {
			$r = $this->datenbank->schritt($this->senke, Zeile::feld(Zeile::feld($this->daten, 'db'), 'stand'), $this->budget);
		} finally {
			$this->senke->zurueckhalten(false);
		}
		if (!$r['fertig']) {
			$this->daten['db'] = ['stand' => $r['stand']];
			return null;
		}
		$this->senke->alleAbschliessen();
		$this->daten['db'] = ['ergebnis' => $r['ergebnis'], 'genau' => $r['genau']];
		return self::DATEIEN;
	}

	private function dateien(): ?string {
		$g = Zeile::feld($this->daten, 'gang');
		if ($g === []) {
			$g = Dateigang::anfang($this->pfade->wurzeln(), Zeile::feld($this->daten, 'alte'));
		}
		$gang = new Dateigang($this->lauf, $g, Zeile::bool($this->daten, 'voll'), $this->ausschluss(), $this->senke, $this->leser, $this->liste, $this->dateileser, $this->luecken, $this->nachliste);
		$fertig = $gang->gehen(function () use ($gang): bool {
			if ($this->letzterPunkt->vergangen() >= self::PUNKT) {
				$this->daten['gang'] = $gang->stand();
				$this->punktSetzen();
			}
			return !$this->budget->abgelaufen();
		});
		$this->daten['gang'] = $gang->stand();
		if (!$fertig) {
			return null;
		}
		$this->senke->alleAbschliessen();
		$this->daten['alte'] = [];
		return self::NACHSEHEN;
	}

	private function ausschluss(): Ausschluss {
		return new Ausschluss($this->pfade->datenverzeichnis(), $this->pfade->instanz(), $this->pfade->sqliteDatei(), $this->pfade->logdateien());
	}

	/** Im Wechsel: Dateien der Nachliste lesen und suchen, was seither an eine Stelle kam, die schon erledigt war */
	private function nachsehen(): ?string {
		$gang = Zeile::feld($this->daten, 'gang');
		$n = Zeile::feld($this->daten, 'nachgang');
		if (Zeile::bool($n, 'suchen')) {
			if (Zeile::feld($n, 'stand') === []) {
				$this->nachliste->leeren($this->lauf);
			}
			$r = $this->nachgang->schritt($this->lauf, Zeile::feld($n, 'stand'), Zeile::feld($gang, 'wurzeln'), Zeile::int($n, 'seit'), $this->ausschluss(), function () use (&$n): bool {
				return !$this->budget->abgelaufen() && $this->letzterPunkt->vergangen() < self::PUNKT;
			});
			$n['stand'] = $r['stand'];
			$n['nutzer'] = array_values(array_unique([...Zeile::texte($n, 'nutzer'), ...$r['nutzer']]));
			if ($r['fertig']) {
				if ($r['gefunden'] === 0) {
					$this->daten['nachgang'] = $n;
					return self::ABSCHLIESSEN;
				}
				$n['suchen'] = false;
			}
			$this->daten['nachgang'] = $n;
			return null;
		}
		$r = $this->nachsehen->schritt($this->lauf, Zeile::feld($this->daten, 'nach'), Zeile::feld($gang, 'wurzeln'), fn (int $_): bool => !$this->budget->abgelaufen(), $n !== []);
		$this->daten['nach'] = $r['stand'];
		$gang['wurzeln'] = $r['wurzeln'];
		$this->daten['gang'] = $gang;
		if (!$r['fertig']) {
			return null;
		}
		$runde = Zeile::int($n, 'runde') + 1;
		if ($runde > self::NACHGAENGE) {
			// Bis zuletzt wurde verschoben. Ob dabei noch etwas durchrutschte, lässt sich nicht mehr sagen
			$this->luecken->merken($this->lauf, Luecken::BEWEGUNG, implode(', ', array_slice(Zeile::texte($n, 'nutzer'), 0, 10)));
			return self::ABSCHLIESSEN;
		}
		$this->daten['nachgang'] = ['suchen' => true, 'runde' => $runde, 'seit' => $runde === 1 ? Zeile::int($this->daten, 'seit') : Zeile::int($n, 'neu'),
			'neu' => $this->nachgang->jetzt(), 'nutzer' => Zeile::texte($n, 'nutzer'), 'stand' => []];
		return null;
	}

	private function abschliessen(string $ausloeser): ?string {
		switch (Zeile::str($this->daten, 'ab')) {
			case '':
				$this->daten['teile'] = $this->standBauen($ausloeser);
				$this->senke->alleAbschliessen();
				$this->daten['ab'] = 'index';
				return null;
			case 'index':
				if ($this->index->schreibenNeue()) {
					$this->daten['ab'] = 'verweise';
				}
				return null;
			case 'verweise':
				/** @var array<string, mixed> $stand */
				$stand = Zeile::feld($this->daten, 'teile');
				$r = $this->verweise->markieren($stand, $this->konfig->epoche(), $this->budget);
				if ($r['fehlend'] > 0) {
					$this->konfig->neueEpoche();
					if (!$this->nochEinmal()) {
						throw new LaufFehler(LaufFehler::LUECKENHAFT);
					}
					return null;
				}
				if ($r['fertig']) {
					if ($this->register->zuRetten($this->konfig->epoche())) {
						$this->konfig->merken('vormerkungen_alt', 1);
						$this->register->retten($this->konfig->epoche());
					}
					$this->daten['ab'] = 'stand';
				}
				return null;
			default:
				$this->vormerkungenErneuern();
				/** @var array<string, mixed> $stand */
				$stand = Zeile::feld($this->daten, 'teile');
				$name = Zeile::str($this->daten, 'stand');
				$this->besitzNachsehen();
				$this->staende->schreiben($name, ['beendet' => $this->zeit->getTime()] + $stand);
				$this->laeufe->standNennen($this->lauf, $name);
				// Negativ: Seitdem passt wieder etwas hin
				$this->konfig->merken('platz_voll', -abs($this->konfig->merker('platz_voll')));
				if (($stand['vollstaendig'] ?? false) === true) {
					$this->konfig->merken('letzte_gute', $this->zeit->getTime());
				}
				if (Zeile::bool($this->daten, 'voll')) {
					$this->konfig->merken('voll_zuletzt', $this->zeit->getTime());
					$this->konfig->merken('voll_noetig', 0);
					if ($this->konfig->beschaedigteStaende() !== []) {
						// Vielleicht ist jetzt ersetzt, was ihnen fehlte
						$this->konfig->schadenMelden();
					}
				}
				$this->daten = ['stand' => $name, 'hinweise' => Zeile::texte($this->daten, 'hinweise'), 'voll' => Zeile::bool($this->daten, 'voll'), 'neu_bytes' => Zeile::int($this->daten, 'neu_bytes'),
					'vollstaendig' => ($stand['vollstaendig'] ?? false) === true, 'zaehler' => Zeile::feld($stand, 'zaehler'),
					'platz_versucht' => Zeile::bool($this->daten, 'platz_versucht'), 'platz_frei' => max(0, Zeile::int($this->daten, 'platz_frei') - Zeile::int($this->daten, 'neu_bytes')),
					'luecken' => Zeile::int(Zeile::feld($stand, 'luecken'), 'zahl'), 'db_genau' => ($stand['db_genau'] ?? false) === true];
				return self::AUFRAEUMEN;
		}
	}

	/**
	 * Was dieser Stand gerettet hat, steht in der Liste am Ziel noch als vorgemerkt. Wer sein Verzeichnis daraus aufbaut, löschte es ohne neue Frist,
	 * sobald der Stand weg ist, und vermisste es bis dahin nicht, wenn es fehlt.
	 */
	private function vormerkungenErneuern(): void {
		if ($this->konfig->merker('vormerkungen_alt') !== 1 || $this->konfig->nurAnhaengen() || !$this->sperre->gehalten()) {
			return;
		}
		try {
			$this->index->vormerkungenSchreiben($this->zeit->getTime());
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			// Die neue liegt dort und gilt. Die alte geht beim nächsten Mal
		}
	}

	/** Stand dieser Prozess lange still, kann inzwischen ein anderer Server die Ablage übernommen haben */
	private function besitzNachsehen(): void {
		if ($this->besitzGeprueft->vergangen() >= self::BESITZ) {
			$jetzt = new Stoppuhr();
			$this->dienst->kopfPruefen();
			if ($this->besitz->sichtAlt()) {
				// Ein zweiter Server mit derselben Kennung hat inzwischen hier gearbeitet. Neu ansetzen wie nach einer fremden Sperre
				throw new AblageFehler(AblageFehler::BELEGT, Namen::SPERRE);
			}
			$this->besitzGeprueft = $jetzt;
		}
	}

	/** @return array<string, mixed> Inhalt des Stands (Plan 2: Stand) */
	private function standBauen(string $ausloeser): array {
		$gang = Zeile::feld($this->daten, 'gang');
		$db = Zeile::feld($this->daten, 'db');
		$wurzeln = [];
		/** @var mixed $w */
		foreach (Zeile::feld($gang, 'wurzeln') as $k => $w) {
			$w = is_array($w) ? $w : [];
			$wurzeln[(string)$k] = ['pfad' => mb_scrub((string)base64_decode(Zeile::str($w, 'pfad'), true), 'UTF-8'), 'baum' => Zeile::str($w, 'baum'),
				'groesse' => Zeile::int($w, 'groesse'), 'zahl' => Zeile::int($w, 'zahl')];
		}
		$konfiguration = $this->umgebung->konfiguration($this->lauf, $this->senke);
		$hinweise = $this->luecken->hinweise($this->lauf);
		foreach (array_keys(Zeile::feld($gang, 'ausgeschlossen')) as $regel) {
			$hinweise[] = ['code' => 'ausgeschlossen_' . $regel, 'zahl' => Zeile::int(Zeile::feld($gang, 'ausgeschlossen'), (string)$regel),
				'beispiele' => Zeile::texte(Zeile::feld($gang, 'beispiele'), (string)$regel)];
		}
		foreach (['kopf_erneuert', 'index_erneuert'] as $k) {
			if (Zeile::bool($this->daten, $k)) {
				$hinweise[] = ['code' => $k, 'zahl' => 1, 'beispiele' => []];
			}
		}
		return [
			'zeit' => Zeile::int($this->daten, 'zeit'),
			'ausloeser' => $ausloeser,
			'voll' => Zeile::bool($this->daten, 'voll'),
			'nextcloud_version' => $this->pfade->version(),
			'app_version' => $this->apps->getAppVersion(Application::APP_ID),
			'instanceid' => $this->pfade->instanz(),
			'db_art' => $this->db->getDatabaseProvider(),
			'db_genau' => Zeile::bool($db, 'genau'),
			'wurzeln' => $wurzeln,
			'datenbank' => is_array($db['ergebnis'] ?? null) ? $db['ergebnis'] : null,
			'konfiguration' => $konfiguration,
			'apps' => $this->umgebung->apps(),
			'hinweise' => $hinweise,
			// Während der Sicherung geändert: Hier können Datenbank und Dateien auseinandergehen, die Rückholung gleicht es ab
			'abgleichen' => Zeile::texte(Zeile::feld($this->daten, 'nachgang'), 'nutzer'),
			'luecken' => $this->luecken->ablegen($this->lauf, $this->senke),
			'zaehler' => Zeile::feld($gang, 'zaehler') + ['neu_bytes' => Zeile::int($this->daten, 'neu_bytes')],
			'vollstaendig' => !$this->luecken->schwer($this->lauf),
		];
	}

	private function aufraeumen(): ?string {
		$schritt = Zeile::str($this->daten, 'schritt');
		$st = Zeile::feld($this->daten, 'st');
		switch ($schritt) {
			case '':
				$r = $this->pruefung->auflisten($st);
				$naechster = 'aufraeumen';
				$name = 'auflistung';
				break;
			case 'aufraeumen':
				$r = $this->alteWegraeumen($st);
				$naechster = $this->pruefung->lesenFaellig() ? 'lesen' : ($this->pruefung->probeFaellig() ? 'probe' : 'platz');
				$name = 'aufraeumen';
				break;
			case 'lesen':
				$r = $this->pruefung->lesen($st, false);
				$naechster = $this->pruefung->probeFaellig() ? 'probe' : 'platz';
				$name = 'lesen';
				break;
			case 'probe':
				$r = $this->pruefung->probe($st);
				$naechster = 'platz';
				$name = 'probe';
				break;
			default:
				$this->resteWegraeumen();
				$this->reservieren();
				$p = $this->dienst->ablage()->ziel->platz();
				$this->konfig->feldMerken('speicher_stand', ['zeit' => $this->zeit->getTime()] + $p);
				$this->melder->speicher($p['belegt'], $p['gesamt']);
				return Laufablage::FERTIG;
		}
		if (!$r['fertig']) {
			$this->daten['st'] = $r['stand'];
			return null;
		}
		$ergebnis = Zeile::feld($this->daten, 'pruefung');
		unset($r['stand']['ordner'], $r['stand']['offen'], $r['stand']['loeschen'], $r['stand']['index'], $r['stand']['nur_nachsehen'], $r['stand']['nach'], $r['stand']['reif_vor'], $r['stand']['zurueck'], $r['stand']['unerreichbar'], $r['stand']['da'], $r['stand']['nachsehen'], $r['stand']['brauchbar'], $r['stand']['liste'], $r['stand']['eingetragen']);
		if (isset($r['stand']['umpacken']) && is_array($r['stand']['umpacken'])) {
			unset($r['stand']['umpacken']['offen']);
		}
		$ergebnis[$name] = $r['stand'];
		$this->daten['pruefung'] = $ergebnis;
		// Es passte erst, nachdem etwas weg war. Morgen reicht das nicht mehr: Jetzt umpacken, solange noch etwas frei ist. Braucht eine weitere Sicherung den
		// Platz heute noch, nimmt sie das zurück
		$this->daten['st'] = $naechster === 'aufraeumen' && Zeile::bool($this->daten, 'platz_versucht') && !$this->konfig->nurAnhaengen() && $this->sperre->gehalten()
			? ['eng' => true, 'gescheitert' => true, 'aufgelistet' => true, 'frei' => Zeile::int($this->daten, 'platz_frei') + $this->reserve->freigeben()] : [];
		$this->daten['schritt'] = $naechster;
		return null;
	}

	/** Für den Tag, an dem das Ziel voll ist. Misslingt es, bleibt die Sicherung gelungen. */
	private function reservieren(): void {
		if (Zeile::bool($this->daten, 'platz_versucht') || !$this->sperre->gehalten()) {
			return;
		}
		$this->besitzNachsehen();
		try {
			if ($this->reserve->auffuellen()) {
				$this->konfig->merken('knapp_seit', 0);
			}
		} catch (ZielFehler) {
			// Der Speicher lehnt sie ab oder ist gerade nicht zu erreichen: Das nächste Mal wieder. Der Stand liegt schon sicher dort
		}
	}

	/** Höchstens wöchentlich: angefangene Dateien früherer Abbrüche am Ziel löschen. Misslingt es, bleibt die Sicherung gelungen. */
	private function resteWegraeumen(): void {
		$ziel = $this->dienst->ablage()->ziel;
		$zuletzt = Zeile::int($this->konfig->feld('reste'), 'zeit');
		if (!$ziel instanceof RaeumtReste || $this->konfig->nurAnhaengen() || $zuletzt > $this->zeit->getTime() - self::RESTE_ABSTAND) {
			return;
		}
		$this->konfig->feldMerken('reste', ['zeit' => $this->zeit->getTime()]);
		try {
			$ziel->resteLoeschen();
		} catch (ZielFehler $e) {
			$this->hinweis(self::AUFGESCHOBEN);
		}
	}

	/**
	 * Der Stand liegt schon sicher am Ziel. Lehnt es nur das Löschen ab, weil sein Papierkorb voll ist, ist die Sicherung gelungen.
	 *
	 * @param array<array-key, mixed> $st
	 * @return array{fertig: bool, stand: array<array-key, mixed>}
	 */
	private function alteWegraeumen(array $st): array {
		if (!$this->konfig->nurAnhaengen() && !$this->sperre->gehalten()) {
			$this->hinweis(self::AUFGESCHOBEN);
			return ['fertig' => true, 'stand' => $st];
		}
		$this->besitzNachsehen();
		try {
			// Liegt unsere Sperre noch nicht dort, nach jedem gelöschten Pack nachholen: Jetzt passt sie hin
			$einzeln = $this->sperre->knapp() && Zeile::str($st, 'schritt') === 'packs';
			return $this->aufraeumer->schritt($st, $einzeln ? new Zeitbudget(0) : $this->budget);
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			$this->hinweis(self::AUFGESCHOBEN);
			return ['fertig' => true, 'stand' => $st];
		}
	}

	/** @return array<string, mixed> */
	private function fertig(): array {
		$p = Zeile::feld($this->daten, 'pruefung');
		$liste = Zeile::feld($p, 'auflistung');
		$auf = Zeile::feld($p, 'aufraeumen');
		$fehler = Zeile::int($liste, 'fehlend') + Zeile::int($liste, 'stand_fehlt') + Zeile::int(Zeile::feld($p, 'lesen'), 'fehler')
			+ Zeile::int(Zeile::feld($p, 'probe'), 'fehler') + count(Zeile::texte($auf, 'beschaedigt')) + Zeile::int($auf, 'unlesbar') + Zeile::int($auf, 'zukunft')
			+ Zeile::int(Zeile::feld($auf, 'umpacken'), 'beschaedigt');
		// Alles durchgegangen wird nur alle paar Tage. Dazwischen findet ein Lauf nichts, aber der Schaden ist noch da
		$this->melder->pruefung(max($fehler, count($this->konfig->beschaedigteStaende()), $this->konfig->schadenOffen() ? 1 : 0));
		unset($this->daten['packs'], $this->daten['st'], $this->daten['schritt'], $this->daten['platz_versucht'], $this->daten['platz_frei']);
		/** @var array<string, mixed> $aus */
		$aus = ['pruefung_fehler' => $fehler] + $this->daten;
		return $aus;
	}
}
