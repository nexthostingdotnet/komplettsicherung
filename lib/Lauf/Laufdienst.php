<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackSchreiber;
use OCA\Komplettsicherung\Ablage\Sperre;
use OCA\Komplettsicherung\Ablage\Verweisgang;
use OCA\Komplettsicherung\Ablage\Wiederholer;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Event\Bote;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Rueckholung\Dateien\Rueckhollauf;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Startet, setzt fort und beendet Läufe. Einziger Eingang für Job, occ und Oberfläche.
 *
 * @psalm-import-type Lauf from Laufablage
 */
class Laufdienst {
	/** So oft nacheinander darf der Prozess hart sterben, ohne einen Sicherungspunkt zu erreichen */
	private const ABSTUERZE = 5;
	/** Vorübergehende Fehler nacheinander; mit wachsender Pause zusammen rund vier Stunden */
	private const VERSUCHE = 8;
	private const PAUSE = 60;
	private const PAUSE_HOECHSTENS = 3600;

	public function __construct(
		private Laufablage $laeufe,
		private Vermietung $miete,
		private Sicherungslauf $sicherung,
		private Rueckhollauf $rueckholung,
		private AblageDienst $dienst,
		private Sperre $sperre,
		private PackSchreiber $senke,
		private Verweisgang $verweise,
		private Wiederholer $wiederholer,
		private Konfig $konfig,
		private Melder $melder,
		private ITimeFactory $zeit,
		private Bote $bote,
		private LoggerInterface $log,
	) {
	}

	/**
	 * Sicherung vormerken. Sie beginnt mit dem nächsten Job oder weiter().
	 *
	 * @param 'hand'|'zeitplan'|'occ' $ausloeser
	 * @throws LaufFehler BELEGT, NICHT_EINGERICHTET, NICHT_BESTAETIGT
	 */
	public function sichern(string $ausloeser, bool $voll = false): int {
		if (!$this->dienst->eingerichtet()) {
			throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
		}
		if (!$this->dienst->bestaetigt()) {
			throw new LaufFehler(LaufFehler::NICHT_BESTAETIGT);
		}
		return $this->anlegen(Laufablage::SICHERN, $ausloeser, Sicherungslauf::VORBEREITEN, Sicherungslauf::anfang($voll));
	}

	/**
	 * Rückholung von Dateien vormerken.
	 *
	 * @param list<string> $pfade wie aus Stoebern::blaettern(): Wurzel/…, z. B. „daten/alice/files/Fotos“
	 * @param 'neu'|'ort' $wohin neu = neuer Ordner bei $nutzer (oder dem Eigentümer), ort = an den alten Platz
	 * @throws LaufFehler
	 * @throws \InvalidArgumentException Pfad oder Ziel nicht erlaubt
	 */
	public function holen(string $stand, array $pfade, string $wohin, ?string $nutzer, string $ausloeser): int {
		$daten = $this->rueckholung->anfang($stand, $pfade, $wohin, $nutzer);
		return $this->anlegen(Laufablage::HOLEN, $ausloeser, Rueckhollauf::HOLEN, $daten);
	}

	/**
	 * Den offenen Lauf abbrechen. Er hört beim nächsten Sicherungspunkt auf.
	 *
	 * @psalm-api Oberfläche
	 */
	public function abbrechen(): bool {
		$offen = $this->laeufe->offen();
		if ($offen === null) {
			return false;
		}
		$this->laeufe->abbruchWuenschen($offen['id']);
		return true;
	}

	/**
	 * Am offenen Lauf weiterarbeiten, höchstens so lange wie das Zeitbudget.
	 *
	 * @return bool false = nichts zu tun, ein anderer arbeitet, oder es ist noch Pause nach einem Fehler
	 */
	public function weiter(Zeitbudget $budget): bool {
		$offen = $this->laeufe->offen();
		if ($offen === null || ($this->pause($offen['naechster']) && !$offen['abbruch']) || !$this->miete->nehmen()) {
			return false;
		}
		try {
			// Erst jetzt gehört er uns: noch einmal lesen
			$lauf = $this->laeufe->offen();
			if ($lauf === null) {
				return false;
			}
			$puls = function () use ($lauf): void {
				$this->miete->verlaengern();
				if ($lauf['aufgabe'] === Laufablage::SICHERN) {
					$this->sperre->erneuern();
				}
			};
			$this->senke->pulsSetzen($puls);
			$this->verweise->pulsSetzen($puls);
			$this->wiederholer->begrenzen($budget->rest(...));
			$this->arbeiten($lauf, $budget);
			return true;
		} catch (LaufFehler $e) {
			if ($e->getMessage() !== LaufFehler::VERMIETUNG_VERLOREN) {
				throw $e;
			}
			// Ein anderer Prozess hat übernommen: nichts mehr anfassen, auch nicht die Dateien im Arbeitsordner
			return false;
		} finally {
			$this->senke->pulsSetzen(null);
			$this->verweise->pulsSetzen(null);
			$this->wiederholer->begrenzen(null);
			$this->miete->freigeben();
			$this->dienst->schliessen();
		}
	}

	/** Länger als erlaubt ist keine Pause: Dann ging die Uhr vor, als der Fehler kam, und der Lauf stünde sonst für Tage und mit ihm der Zeitplan */
	private function pause(int $bis): bool {
		$rest = $bis - $this->zeit->getTime();
		return $rest > 0 && $rest <= self::PAUSE_HOECHSTENS;
	}

	/** @param Lauf $lauf */
	private function arbeiten(array $lauf, Zeitbudget $budget): void {
		$id = $lauf['id'];
		if ($lauf['abbruch']) {
			$this->beenden($lauf, Laufablage::ABGEBROCHEN, LaufFehler::ABGEBROCHEN, []);
			return;
		}
		if ($lauf['abstuerze'] >= self::ABSTUERZE) {
			$this->beenden($lauf, Laufablage::FEHLER, LaufFehler::ABSTUERZE, []);
			return;
		}
		$this->laeufe->begonnen($id);
		$punkt = new Laufpunkt($id, $lauf['versuche'] > 0 ? new Stoppuhr() : null, $this->laeufe, $this->miete, $this->zeit);
		try {
			$daten = $this->laeufe->daten($id);
			$ergebnis = $lauf['aufgabe'] === Laufablage::HOLEN
				? $this->rueckholung->ausfuehren($id, $lauf['zustand'], $daten, $budget, $punkt)
				: $this->sicherung->ausfuehren($id, $lauf['ausloeser'], $lauf['zustand'], $daten, $budget, $punkt);
			if ($ergebnis === null) {
				$this->laeufe->angehalten($id);
				if ($lauf['versuche'] > 0) {
					$this->laeufe->fehlerVorbei($id);
				}
				return;
			}
			$this->beenden($lauf, Laufablage::FERTIG, null, $ergebnis);
		} catch (LaufFehler $e) {
			if ($e->getMessage() === LaufFehler::VERMIETUNG_VERLOREN) {
				throw $e;
			}
			if ($e->getMessage() === LaufFehler::VERZEICHNIS) {
				// Kein Fehlversuch: Was geladen ist, bleibt, und beim nächsten Mal geht es dort weiter
				$this->laeufe->angehalten($id);
				return;
			}
			$this->beenden($lauf, $e->getMessage() === LaufFehler::ABGEBROCHEN ? Laufablage::ABGEBROCHEN : Laufablage::FEHLER, $e->getMessage(), []);
		} catch (ZielFehler $e) {
			$ereignis = new Speicherfehler($e->getMessage(), $e->voruebergehend() && $this->versuche($lauf) <= self::VERSUCHE);
			$this->bote->schicken($ereignis);
			$grund = $ereignis->grund();
			$this->fehler($lauf, $grund ?? $e->getMessage(), $grund === null && $e->voruebergehend());
		} catch (AblageFehler $e) {
			// Fremde Sperre am Ziel läuft von selbst ab. Ein Block, der eben noch da war, ist kein Grund, es nicht noch einmal zu versuchen
			$this->fehler($lauf, $e->getMessage(), $e->getMessage() === AblageFehler::BELEGT && $e->stelle() === Namen::SPERRE);
		} catch (DatenbankFehler $e) {
			// Code und Stelle nennen höchstens Tabelle, Spalte und Fehlernummer
			$this->log->error('Datenbank nicht gesichert: {code} {stelle}', ['app' => 'komplettsicherung', 'code' => $e->getMessage(), 'stelle' => $e->stelle()]);
			$this->fehler($lauf, $e->getMessage(), $e->voruebergehend());
		} catch (\Throwable $e) {
			// Die Meldung selbst kann Pfade enthalten und kommt nicht ins Log
			$this->log->error('Lauf unterbrochen: {art} (Code {code}) in {datei}:{zeile}', ['app' => 'komplettsicherung',
				'art' => $e::class, 'code' => (string)$e->getCode(), 'datei' => basename($e->getFile()), 'zeile' => $e->getLine()]);
			$this->fehler($lauf, LaufFehler::INTERN, true);
		}
	}

	/** @param Lauf $lauf */
	private function fehler(array $lauf, string $code, bool $voruebergehend): void {
		$versuche = $this->versuche($lauf);
		if (!$voruebergehend || $versuche > self::VERSUCHE) {
			$this->beenden($lauf, Laufablage::FEHLER, $code, []);
			return;
		}
		$this->laeufe->spaeter($lauf['id'], $code, $versuche, $this->zeit->getTime() + min(self::PAUSE_HOECHSTENS, self::PAUSE << min(10, $versuche - 1)));
	}

	/**
	 * Der wievielte Versuch gerade gescheitert ist
	 *
	 * @param Lauf $lauf
	 */
	private function versuche(array $lauf): int {
		return ($this->laeufe->lesen($lauf['id'])['versuche'] ?? 0) + 1;
	}

	/**
	 * @param Lauf $lauf
	 * @param 'fertig'|'fehler'|'abgebrochen' $zustand
	 * @param array<string, mixed> $ergebnis
	 */
	private function beenden(array $lauf, string $zustand, ?string $code, array $ergebnis): void {
		$sichern = $lauf['aufgabe'] === Laufablage::SICHERN;
		if ($sichern) {
			try {
				$this->sicherung->loslassen();
			} catch (ZielFehler|AblageFehler|LaufFehler $e) {
				// Ziel nicht erreichbar oder lässt kein Löschen zu: Die Sperre dort läuft von selbst ab
				if ($e->getMessage() === ZielFehler::VOLL) {
					$ergebnis['hinweise'] = array_values(array_unique([...Zeile::texte($ergebnis, 'hinweise'), Sicherungslauf::SPERRE_ALT]));
				}
			}
		} else {
			$ergebnis = $this->rueckholung->ergebnis($lauf['id'], $this->laeufe->daten($lauf['id']), $ergebnis);
		}
		$this->laeufe->beenden($lauf['id'], $zustand, $code, $ergebnis, $this->zeit->getTime());
		$this->sicherung->vergessen($lauf['id']);
		if (!$sichern) {
			return;
		}
		if ($zustand === Laufablage::FERTIG) {
			$this->melder->gelungen();
			if (($ergebnis['vollstaendig'] ?? false) === true) {
				$this->melder->nichtUeberfaellig();
			}
			$this->laeufe->ausduennen($this->zeit->getTime() - 31622400);
		} elseif ($zustand === Laufablage::FEHLER) {
			$this->log->error('Sicherung gescheitert: {code}', ['app' => 'komplettsicherung', 'code' => $code]);
			if ($code === AblageFehler::ANDERER_SERVER) {
				$b = $this->anderer() ?? ['name' => '', 'getrennt' => true];
				$this->melder->andererServer($b['name'], $b['getrennt']);
			} elseif ($code === ZielFehler::GESPERRT) {
				$this->melder->gesperrt();
			} elseif (($this->laeufe->letzte(2, Laufablage::SICHERN)[1]['zustand'] ?? '') === Laufablage::FEHLER) {
				$this->melder->gescheitert($code ?? LaufFehler::INTERN);
			}
		}
	}

	/**
	 * Führt eine andere Nextcloud die Sicherungen weiter? Das steht in kopf.json, oder der letzte Lauf hat es erfahren, zum Beispiel vom Anbieter.
	 *
	 * @return array{name: string, getrennt: bool}|null name leer = unbekannt; getrennt = kopf.json nennt noch diesen Server, er kommt aber nicht mehr heran
	 */
	public function anderer(): ?array {
		try {
			$b = $this->dienst->besitzer();
		} catch (LaufFehler|AblageFehler) {
			// Der Lauf selbst sagt genauer, was los ist
			return null;
		}
		if ($b === null) {
			return null;
		}
		if (!$b['hier']) {
			return ['name' => $b['name'], 'getrennt' => false];
		}
		$letzter = $this->laeufe->letzte(1, Laufablage::SICHERN)[0] ?? null;
		return $letzter !== null && $letzter['fehler'] === AblageFehler::ANDERER_SERVER && $letzter['beendet'] !== null && $letzter['begonnen'] >= $b['seit']
			? ['name' => '', 'getrennt' => true] : null;
	}

	/** Ist nach dem Zeitplan eine Sicherung dran? Nicht auf einem Server, der die Ablage erst übernehmen müsste. */
	public function faellig(): bool {
		return $this->konfig->zeitplanAn() && $this->dienst->eingerichtet() && $this->dienst->bestaetigt() && ($this->anderer()['getrennt'] ?? true) && Zeitplan::faellig($this->zeit->getTime(),
			$this->laeufe->letzterBeginn('zeitplan'), $this->konfig->merker('zeitplan_seit'), $this->konfig->uhrzeit(), $this->konfig->zeitzone());
	}

	/**
	 * Wann war die jüngste vollständige Sicherung, von der nicht bekannt ist, dass ihr am Ziel etwas fehlt? 0 = keine. Nur für die Anzeige: Ob
	 * lange nicht gesichert wurde, sagt weiter der Merker „letzte_gute“, denn dafür zählt, dass der Lauf stattfand.
	 */
	private function letzteHeile(): int {
		$gut = $this->konfig->merker('letzte_gute');
		if ($gut === 0) {
			return 0;
		}
		$erster = true;
		$kaputt = false;
		foreach ($this->laeufe->gesicherte() as $l) {
			// Der jüngste kann noch beim Aufräumen sein, dann fehlt sein Ergebnis. Fällt der Merker in seine Zeit, war er vollständig
			$voll = Zeile::bool($l['ergebnis'], 'vollstaendig') || ($erster && $gut >= $l['begonnen']);
			$erster = false;
			if (!$voll) {
				continue;
			}
			if ($this->konfig->standBeschaedigt($l['stand']) !== true) {
				return min($gut, $l['beendet'] ?? $gut);
			}
			$kaputt = true;
		}
		// Ohne Verlauf, etwa nach einer Rückholung, bleibt der Merker
		return $kaputt ? 0 : $gut;
	}

	/**
	 * Alles für die Übersicht, ohne das Ziel zu fragen. letzte_gute = letzteHeile().
	 *
	 * @psalm-api Oberfläche
	 * @return array{offen: Lauf|null, arbeitet: bool, laeufe: list<Lauf>, naechster: ?int, letzte_gute: int, pruefung: array<array-key, mixed>, speicher: array<array-key, mixed>}
	 */
	public function uebersicht(int $laeufe = 20): array {
		return [
			'offen' => $this->laeufe->offen(),
			'arbeitet' => $this->miete->belegt(),
			'laeufe' => $this->laeufe->letzte($laeufe),
			'naechster' => $this->konfig->zeitplanAn() ? Zeitplan::naechsterTermin($this->zeit->getTime(), $this->konfig->uhrzeit(), $this->konfig->zeitzone()) : null,
			'letzte_gute' => $this->letzteHeile(),
			'pruefung' => $this->konfig->pruefung(),
			'speicher' => $this->konfig->feld('speicher_stand'),
		];
	}

	/**
	 * Fortschritt des offenen Laufs: zaehler (dateien, bytes, gelesen, gelesen_bytes, unveraendert), neu_bytes.
	 *
	 * @psalm-api Oberfläche
	 * @return array<array-key, mixed>
	 */
	public function fortschritt(): array {
		$offen = $this->laeufe->offen();
		if ($offen === null) {
			return [];
		}
		$d = $this->laeufe->daten($offen['id']);
		return ['id' => $offen['id'], 'aufgabe' => $offen['aufgabe'], 'zustand' => $offen['zustand'], 'fehler' => $offen['fehler'], 'naechster' => $offen['naechster'],
			'zaehler' => Zeile::feld(Zeile::feld($d, 'gang'), 'zaehler') + Zeile::feld($d, 'zaehler'), 'neu_bytes' => Zeile::int($d, 'neu_bytes')];
	}

	private function anlegen(string $aufgabe, string $ausloeser, string $zustand, array $daten): int {
		if (!$this->miete->nehmen()) {
			throw new LaufFehler(LaufFehler::BELEGT);
		}
		try {
			if ($this->laeufe->offen() !== null) {
				throw new LaufFehler(LaufFehler::BELEGT);
			}
			return $this->laeufe->anlegen($aufgabe, $ausloeser, $zustand, $this->zeit->getTime(), $daten);
		} finally {
			$this->miete->freigeben();
		}
	}
}
