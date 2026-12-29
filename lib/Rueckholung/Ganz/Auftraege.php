<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\BackgroundJob\WiederherstellenJob;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\Feld;
use OCP\BackgroundJob\IJobList;

/**
 * Rückholung von der Verwaltungsseite aus, auch Fortsetzen, Zurücknehmen und Aufräumen: als einmaliger Hintergrundauftrag, den
 * der nächste Cron-Lauf ausführt. Passwort und Bestätigung prüft die Seite vorher.
 *
 * @psalm-api
 * @psalm-import-type Hinweis from GanzRueckholung
 */
class Auftraege {
	public function __construct(
		private IJobList $jobs,
		private GanzRueckholung $rueckholung,
		private Nachlauf $nachlauf,
	) {
	}

	/**
	 * @param bool $alleAbmelden siehe GanzRueckholung::starten()
	 * @param bool $trotzSchaden siehe GanzRueckholung::starten(); gilt nur, wenn der Schaden jetzt schon bekannt ist
	 * @throws GanzFehler|DatenbankFehler wenn etwas im Weg steht; SCHADEN, wenn der Stand beschädigt ist und $trotzSchaden fehlt
	 */
	public function anlegen(string $stand, bool $alleAbmelden = false, bool $trotzSchaden = false): void {
		$lage = $this->frei();
		if (Umschalter::offen($lage['zustand'])) {
			throw new GanzFehler(GanzFehler::OFFEN);
		}
		$v = $this->rueckholung->vorschau($stand);
		if ($v['probleme'] !== []) {
			throw new GanzFehler($v['probleme'][0]['code'], $v['probleme'][0]['stelle']);
		}
		if ($v['beschaedigt'] && !$trotzSchaden) {
			throw new GanzFehler(GanzFehler::SCHADEN);
		}
		// Eine Zustimmung ins Blaue zählt nicht: Findet sich der Schaden erst danach, hält die Ausführung an
		$this->vormerken(['stand' => $stand, 'alle_abmelden' => $alleAbmelden, 'trotz_schaden' => $v['beschaedigt']]);
	}

	/**
	 * Unterbrochene Rückholung zu Ende bringen
	 *
	 * @param bool $trotzSchaden siehe GanzRueckholung::fortsetzen()
	 * @throws GanzFehler
	 */
	public function fortsetzen(bool $trotzSchaden = false): void {
		if (!Umschalter::offen($this->frei()['zustand'])) {
			throw new GanzFehler(GanzFehler::KEINE_OFFEN);
		}
		$this->vormerken(['was' => WiederherstellenJob::FORTSETZEN, 'trotz_schaden' => $trotzSchaden]);
	}

	/**
	 * Die Nextcloud von vor der Rückholung wieder herstellen
	 *
	 * @throws GanzFehler
	 */
	public function zurueck(): void {
		if (in_array($this->frei()['zustand'], ['', Umschalter::ZURUECKGENOMMEN], true)) {
			throw new GanzFehler(GanzFehler::KEINE_OFFEN);
		}
		$this->vormerken(['was' => WiederherstellenJob::ZURUECK]);
	}

	/**
	 * Sicherheitskopie der vorigen Nextcloud löschen
	 *
	 * @throws GanzFehler
	 */
	public function aufraeumen(): void {
		$zustand = $this->frei()['zustand'];
		if ($zustand !== Umschalter::FERTIG) {
			throw new GanzFehler(Umschalter::offen($zustand) ? GanzFehler::OFFEN : GanzFehler::KEINE_OFFEN);
		}
		$this->vormerken(['was' => WiederherstellenJob::AUFRAEUMEN]);
	}

	/**
	 * @return array{zustand: string, ...}
	 * @throws GanzFehler wenn schon etwas wartet oder läuft oder Cron nicht über die Kommandozeile läuft
	 */
	private function frei(): array {
		if (!$this->nachlauf->cronAktiv()) {
			throw new GanzFehler(GanzFehler::NUR_CRON);
		}
		$lage = $this->lage();
		if ($lage['wartet'] || $lage['arbeitet']) {
			throw new GanzFehler(GanzFehler::LAEUFT);
		}
		return $lage;
	}

	/** @param array<string, string|bool> $auftrag */
	private function vormerken(array $auftrag): void {
		$p = $this->rueckholung->protokoll();
		$p->sperren();
		try {
			$p->merken(['fehler' => null]);
		} finally {
			$p->freigeben();
		}
		$this->jobs->add(WiederherstellenJob::class, $auftrag);
	}

	/** Was wartet auf den nächsten Cron-Lauf? leer = nichts */
	private function wartend(): string {
		foreach ($this->jobs->getJobsIterator(WiederherstellenJob::class, 1, 0) as $job) {
			return WiederherstellenJob::was($job->getArgument());
		}
		return '';
	}

	/** Noch nicht begonnenen Auftrag zurückziehen */
	public function abbrechen(): void {
		foreach ($this->jobs->getJobsIterator(WiederherstellenJob::class, null, 0) as $job) {
			$this->jobs->removeById($job->getId());
		}
	}

	/**
	 * @return array{wartet: bool, auftrag: string, arbeitet: bool, zustand: string, schritt: string, stand: string, fortschritt: array<array-key, mixed>, fehler: string, luecken: int, rest: string, sitzungen: int, abgemeldet: bool, begonnen: int, besitz: bool, hinweise: list<Hinweis>} besitz = die zurückgeholte Nextcloud führt die Ablage weiter
	 */
	public function lage(): array {
		$p = $this->rueckholung->protokoll();
		$p->laden();
		$auftrag = $this->wartend();
		/** @var list<Hinweis> $hinweise */
		$hinweise = $p->feld('hinweise');
		return [
			'wartet' => $auftrag !== '',
			'auftrag' => $auftrag,
			'arbeitet' => $p->inArbeit(),
			'zustand' => $p->text('zustand'),
			'schritt' => $p->text('schritt'),
			'stand' => $p->text('stand'),
			'fortschritt' => $p->feld('fortschritt'),
			'fehler' => $p->text('fehler'),
			'luecken' => Feld::zahlOderNull($p->alles(), 'luecken') ?? 0,
			'rest' => $this->rest($p),
			'sitzungen' => Feld::zahlOderNull($p->alles(), 'sitzungen') ?? 0,
			'abgemeldet' => ($p->alles()['alle_abmelden'] ?? false) === true,
			'begonnen' => Feld::zahlOderNull($p->alles(), 'begonnen') ?? 0,
			'besitz' => ($p->alles()['besitz'] ?? false) === true,
			'hinweise' => $hinweise,
		];
	}

	/** Nach dem Zurücknehmen: Ordner mit den Dateien, an denen seit der Rückholung gearbeitet wurde; leer = keiner */
	private function rest(Protokoll $p): string {
		$ordner = $p->text('zustand') === Umschalter::ZURUECKGENOMMEN ? $p->texte('ordner_neu')[0] ?? '' : '';
		return $ordner !== '' && is_dir($ordner) ? $ordner : '';
	}
}
