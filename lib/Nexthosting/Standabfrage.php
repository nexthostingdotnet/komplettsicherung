<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Holt einmal am Tag Belegung und Vertrag. Antwortet der Server nicht, bleibt der alte Stand; „getrennt“ heißt nur, was
 * nexthosting.net ausdrücklich so meldet.
 *
 * @psalm-import-type Verbindung from Merker
 * @psalm-import-type Standdaten from Antworten
 * @psalm-api
 */
class Standabfrage {
	/** 22 bis 26 Stunden: So wandert die Uhrzeit, und nicht alle fragen gleichzeitig */
	private const TAG = [79200, 93600];
	/** Gesperrt oder beendet: Bezahlt oder fortgesetzt soll die Meldung noch am selben Tag verschwinden */
	private const NICHT_AKTIV = [10800, 14400];
	private const NACH_FEHLER = 3600;
	/** Von Hand höchstens einmal je Minute; die Schnittstelle erlaubt 60 je Stunde */
	private const VON_HAND = 60;

	public function __construct(
		private Client $client,
		private Antworten $antworten,
		private Merker $merker,
		private Meldungen $meldungen,
		private Sperre $sperre,
		private ITimeFactory $zeit,
		private LoggerInterface $logger,
	) {
	}

	/** Für den Hintergrundjob: fragt nur, wenn verbunden und wieder an der Reihe. */
	public function wennFaellig(): void {
		$v = $this->merker->verbindung();
		if ($v !== null && $this->merker->stand()['naechster'] <= $this->zeit->getTime()) {
			$this->abfragen($v);
		}
	}

	/**
	 * Auf Klick des Admins. Kurz nach der letzten Abfrage wird nichts gesendet.
	 *
	 * @throws NexthostingFehler NICHT_VERBUNDEN
	 */
	public function vonHand(): void {
		$v = $this->merker->verbindung() ?? throw new NexthostingFehler(NexthostingFehler::NICHT_VERBUNDEN);
		if ($this->merker->stand()['versucht'] <= $this->zeit->getTime() - self::VON_HAND) {
			$this->abfragen($v);
		}
	}

	/**
	 * Eine Sicherung zu Nexthosting ist gescheitert: vielleicht ist der Vertrag gesperrt. Höchstens einmal je Stunde.
	 *
	 * @param bool $abgelehnt der Speicher dort nimmt den Schlüssel nicht mehr: gleich nachsehen, höchstens einmal je Minute und nur, solange der Grund nicht schon bekannt ist
	 */
	public function nachFehler(bool $abgelehnt = false): void {
		$v = $this->merker->verbindung();
		$s = $this->merker->stand();
		$abstand = $abgelehnt && ($s['daten']['status'] ?? '') !== 'getrennt' ? self::VON_HAND : self::NACH_FEHLER;
		if ($v !== null && $s['versucht'] <= $this->zeit->getTime() - $abstand) {
			$this->abfragen($v);
		}
	}

	/** @param Verbindung $v */
	private function abfragen(array $v): void {
		$daten = null;
		$fehler = null;
		$token = $this->merker->token($v);
		// Ohne Sperre fragen: Ein Rücksprung mit kurzlebigem Code soll nicht auf diese Antwort warten müssen
		try {
			if ($token === null) {
				throw new NexthostingFehler(NexthostingFehler::UNLESBAR);
			}
			$daten = $this->antworten->stand($this->client->rufen('stand', [], $token));
		} catch (NexthostingFehler $e) {
			$fehler = $e;
			$this->logger->info('Nexthosting: Stand nicht abrufbar ({fehler}, {technik})', ['app' => 'komplettsicherung', 'fehler' => $e->getMessage(), 'technik' => $e->technik()]);
		}
		try {
			$this->sperre->allein(fn () => $this->ablegen($v, $daten, $fehler), 15);
		} catch (NexthostingFehler) {
			// Gerade wird verbunden oder getrennt; beim nächsten Lauf wieder
		}
	}

	/**
	 * @param Verbindung $v
	 * @param Standdaten|null $daten
	 */
	private function ablegen(array $v, ?array $daten, ?NexthostingFehler $fehler): void {
		$jetzige = $this->merker->verbindung();
		if ($jetzige === null || $jetzige['id'] !== $v['id']) {
			return;
		}
		$konto = $daten['konto'] ?? null;
		if ($konto !== null && $konto !== $jetzige['konto']) {
			// Dasselbe Konto, nur mit neuer Mailadresse: Das Token gehört fest zu einem Konto
			$this->merker->verbindungMerken(['konto' => $konto] + $jetzige);
		}
		$jetzt = $this->zeit->getTime();
		$s = $this->merker->stand();
		$s['versucht'] = $jetzt;
		if ($daten !== null) {
			$s['daten'] = $daten;
			$s['abgerufen'] = $jetzt;
			$s['fehler'] = '';
			$s['fehler_seit'] = 0;
			$s['naechster'] = $jetzt + random_int(...($daten['vertrag'] === 'gesperrt' || $daten['vertrag'] === 'beendet' ? self::NICHT_AKTIV : self::TAG));
		} elseif ($fehler !== null) {
			$s['fehler_seit'] = $s['fehler'] === '' ? $jetzt : $s['fehler_seit'];
			$s['fehler'] = $fehler->getMessage();
			$s['naechster'] = $jetzt + max(self::NACH_FEHLER, $fehler->warten() ?? 0) + random_int(0, 1800);
			if ($fehler->getMessage() === NexthostingFehler::TOKEN_UNGUELTIG) {
				$s['naechster'] = $jetzt + random_int(...self::TAG);
			}
		}
		$this->merker->standMerken($s);
		$ungueltig = $s['fehler'] === NexthostingFehler::TOKEN_UNGUELTIG;
		if ($daten !== null || $ungueltig) {
			$this->meldungen->aktualisieren($daten, $ungueltig);
		}
	}
}
