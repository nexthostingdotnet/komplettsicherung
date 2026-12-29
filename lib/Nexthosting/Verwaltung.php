<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Laufende Verbindung: Schlüssel erneuern, trennen, alles vergessen.
 *
 * @psalm-import-type Verbindung from Merker
 * @psalm-api
 */
class Verwaltung {
	public function __construct(
		private Client $client,
		private Antworten $antworten,
		private Merker $merker,
		private Kopplungen $kopplungen,
		private Uebernahme $uebernahme,
		private Meldungen $meldungen,
		private Sperre $sperre,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Neuer Schlüssel für denselben Bereich; der alte gilt danach nicht mehr. Sichert diese Nextcloud inzwischen woandershin,
	 * wartet der neue Zugang auf eine Bestätigung, statt das andere Ziel zu ersetzen.
	 *
	 * @throws NexthostingFehler BELEGT, bevor der alte Schlüssel ungültig wird
	 */
	public function erneuern(): void {
		$this->sperre->allein(fn () => $this->uebernahme->allein(function (): void {
			$v = $this->merker->verbindung() ?? throw new NexthostingFehler(NexthostingFehler::NICHT_VERBUNDEN);
			$token = $this->merker->token($v) ?? throw new NexthostingFehler(NexthostingFehler::UNLESBAR);
			$zugang = $this->antworten->zugang($this->client->rufen('erneuern', [], $token));
			if ($zugang->bereich !== $v['zugang']['bereich']) {
				throw new NexthostingFehler(NexthostingFehler::INTERN, null, 'anderer_bereich');
			}
			$this->uebernahme->ablegen($token, $zugang, $v['neuer_bereich'], $v['konto'], $v['nutzer'], '', [], null);
			$e = $this->uebernahme->versuchen(true, false);
			$this->merker->ergebnisMerken(['code' => $e['code'] === 'verbunden' ? 'erneuert' : $e['code'], 'zeit' => $this->zeit->getTime(), 'warten' => null, 'technik' => '', 'schritte' => $e['schritte']]);
		}));
	}

	/**
	 * Verbindung beenden. Hier geht das immer, auch wenn nexthosting.net nicht antwortet; Sicherungen und Vertrag bleiben. Ist der
	 * Vertrag schon beendet, verspricht das niemand mehr.
	 *
	 * @return array{abgemeldet: bool, ziel_entfernt: bool, verbindungen: string|null} abgemeldet: Nexthosting hat den Schlüssel
	 *                                                                                 widerrufen. verbindungen: Seite im Kundenbereich, auf der sich ein übrig gebliebener Eintrag trennen lässt
	 * @throws NexthostingFehler BELEGT, solange gesichert oder zurückgeholt wird; sonst wäre dem Lauf mittendrin das Ziel weg
	 */
	public function trennen(): array {
		return $this->sperre->allein(fn (): array => $this->uebernahme->allein(function (): array {
			$v = $this->merker->verbindung() ?? throw new NexthostingFehler(NexthostingFehler::NICHT_VERBUNDEN);
			$daten = $this->merker->stand()['daten'];
			$adresse = $daten['adressen']['verbindungen'] ?? null;
			$beendet = ($daten['vertrag'] ?? '') === 'beendet';
			$fehler = $this->uebernahme->abmelden($v);
			$entfernt = $this->uebernahme->zielEntfernen($v['zugang']);
			$this->merker->verbindungLoeschen();
			$this->meldungen->zuruecknehmen();
			$this->merker->ergebnisMerken(['code' => $fehler === null ? ($beendet ? 'abgemeldet_beendet' : 'abgemeldet') : ($beendet ? 'nur_hier_beendet' : 'nur_hier_getrennt'), 'zeit' => $this->zeit->getTime(), 'warten' => null, 'technik' => $fehler?->technik() ?? '', 'schritte' => []]);
			return ['abgemeldet' => $fehler === null, 'ziel_entfernt' => $entfernt, 'verbindungen' => $fehler === null ? null : $adresse];
		}));
	}

	/** @return Verbindung|null Zugang, der noch auf ein Ja wartet */
	public function wartend(): ?array {
		return $this->merker->wartend()['verbindung'] ?? null;
	}

	/**
	 * Einen Zugang widerrufen, den diese Nextcloud schon vergessen hat. Misslingt es, sagt die Seite, wo er sich entfernen lässt.
	 *
	 * @param Verbindung $verbindung aus wartend()
	 */
	public function widerrufen(array $verbindung): void {
		$fehler = $this->uebernahme->abmelden($verbindung);
		if ($fehler !== null) {
			$this->merker->ergebnisMerken(['code' => 'nur_hier_getrennt', 'zeit' => $this->zeit->getTime(), 'warten' => null, 'technik' => $fehler->technik(), 'schritte' => []]);
		}
	}

	/** Alles vergessen, ohne etwas zu senden (für „occ komplettsicherung:entfernen“). Das Speicherziel bleibt. */
	public function vergessen(): void {
		$this->sperre->allein(function (): void {
			$this->meldungen->zuruecknehmen();
			$this->kopplungen->leeren();
			$this->merker->wartendLoeschen();
			$this->merker->verbindungLoeschen();
			$this->merker->ergebnisLoeschen();
		});
	}
}
