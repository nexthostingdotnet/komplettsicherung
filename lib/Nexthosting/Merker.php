<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

/**
 * Was die App über die Verbindung weiß: die laufende Verbindung, Zugangsdaten, die noch auf ein Ja warten, der letzte Stand und
 * das Ergebnis der letzten Aktion.
 *
 * @psalm-import-type Standdaten from Antworten
 * @psalm-import-type Speicherplatz from Antworten
 * @psalm-import-type ZugangDaten from Zugang
 * @psalm-type Verbindung = array{
 *     id: string,
 *     seit: int,
 *     nutzer: string,
 *     neuer_bereich: bool,
 *     konto: string|null,
 *     zugang: ZugangDaten,
 *     token: string
 * }
 * @psalm-type Schritte = list<array{schritt: string, titel: string, ergebnis: string, code: string, text: string, server: string}>
 * @psalm-type Wartend = array{
 *     verbindung: Verbindung,
 *     geheim: string,
 *     browser: string,
 *     gruende: list<string>,
 *     schritte: Schritte,
 *     speicher: Speicherplatz|null
 * }
 * @psalm-type Stand = array{daten: Standdaten|null, abgerufen: int, versucht: int, naechster: int, fehler: string, fehler_seit: int}
 * @psalm-type Ergebnis = array{code: string, zeit: int, warten: int|null, technik: string, schritte: Schritte}
 * @psalm-api
 */
class Merker {
	private const VERBINDUNG = 'nexthosting_verbindung';
	private const WARTEND = 'nexthosting_wartend';
	private const STAND = 'nexthosting_stand';
	private const ERGEBNIS = 'nexthosting_ergebnis';
	private const GEMELDET = 'nexthosting_gemeldet';

	public function __construct(
		private Ablagefach $fach,
	) {
	}

	/** @return Verbindung|null Das Token darin ist verschlüsselt, siehe token() */
	public function verbindung(): ?array {
		/** @var Verbindung|null $v */
		$v = $this->fach->lesen(self::VERBINDUNG);
		return $v;
	}

	/** @param Verbindung $verbindung */
	public function verbindungMerken(array $verbindung): void {
		$this->fach->schreiben(self::VERBINDUNG, $verbindung);
	}

	public function verbindungLoeschen(): void {
		$this->fach->loeschen(self::VERBINDUNG);
		$this->fach->loeschen(self::STAND);
	}

	/**
	 * @param Verbindung $verbindung
	 * @return string|null null = nicht mehr lesbar
	 */
	public function token(array $verbindung): ?string {
		return $this->fach->entschluesseln($verbindung['token']);
	}

	public function tokenVerschluesseln(#[\SensitiveParameter] string $token): string {
		return $this->fach->verschluesseln($token);
	}

	/** @return Wartend|null */
	public function wartend(): ?array {
		/** @var Wartend|null $w */
		$w = $this->fach->lesen(self::WARTEND, true);
		return $w;
	}

	/** @param Wartend $wartend */
	public function wartendMerken(#[\SensitiveParameter] array $wartend): void {
		$this->fach->schreiben(self::WARTEND, $wartend, true);
	}

	public function wartendLoeschen(): void {
		$this->fach->loeschen(self::WARTEND);
	}

	/** @return Stand */
	public function stand(): array {
		/** @var Stand|null $s */
		$s = $this->fach->lesen(self::STAND);
		return $s ?? ['daten' => null, 'abgerufen' => 0, 'versucht' => 0, 'naechster' => 0, 'fehler' => '', 'fehler_seit' => 0];
	}

	/** @param Stand $stand */
	public function standMerken(array $stand): void {
		$this->fach->schreiben(self::STAND, $stand);
	}

	public function standLoeschen(): void {
		$this->fach->loeschen(self::STAND);
	}

	/** @return Ergebnis|null */
	public function ergebnis(): ?array {
		/** @var Ergebnis|null $e */
		$e = $this->fach->lesen(self::ERGEBNIS);
		return $e;
	}

	/** @param Ergebnis $ergebnis */
	public function ergebnisMerken(array $ergebnis): void {
		$this->fach->schreiben(self::ERGEBNIS, $ergebnis);
	}

	public function ergebnisLoeschen(): void {
		$this->fach->loeschen(self::ERGEBNIS);
	}

	/** @return array<string, string> Art der Benachrichtigung => Stufe */
	public function gemeldet(): array {
		/** @var array<string, string> $g */
		$g = $this->fach->lesen(self::GEMELDET) ?? [];
		return $g;
	}

	/** @param array<string, string> $gemeldet */
	public function gemeldetMerken(array $gemeldet): void {
		if ($gemeldet === []) {
			$this->fach->loeschen(self::GEMELDET);
			return;
		}
		$this->fach->schreiben(self::GEMELDET, $gemeldet);
	}
}
