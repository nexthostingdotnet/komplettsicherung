<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Oberflaeche\Alleingang;
use OCA\Komplettsicherung\Ziel\EingabeFehler;
use OCA\Komplettsicherung\Ziel\Fehlertexte as Zieltexte;
use OCA\Komplettsicherung\Ziel\Zielarten;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\Zielpruefung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * Macht aus Zugangsdaten das Speicherziel dieser Nextcloud, über dieselbe Einrichtung und Probe wie jedes andere S3-Ziel.
 *
 * Die Daten gibt es nur in einer einzigen Antwort. Darum werden sie zuerst verschlüsselt abgelegt („wartend“) und erst danach
 * geprüft und übernommen: Ein Abbruch, eine misslungene Probe oder eine offene Rückfrage kostet sie nicht.
 * Alle Methoden laufen unter Sperre::allein().
 *
 * @psalm-import-type Verbindung from Merker
 * @psalm-import-type Wartend from Merker
 * @psalm-import-type Schritte from Merker
 * @psalm-import-type Speicherplatz from Antworten
 * @psalm-import-type ZugangDaten from Zugang
 * @psalm-api
 */
class Uebernahme {
	/** Fester Ordner im Bereich: Eine andere Nextcloud, die die Sicherung weiterführt, muss sie dort finden */
	private const ORDNER = 'nextcloud-backup';

	public function __construct(
		private Merker $merker,
		private ZielFabrik $ziele,
		private Zielpruefung $pruefung,
		private Zieltexte $zieltexte,
		private Client $client,
		private Basis $basis,
		private Meldungen $meldungen,
		private Alleingang $alleingang,
		private IAppConfig $config,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Solange $tun läuft, beginnt keine Sicherung oder Rückholung. Das Speicherziel wird nur hierin geändert.
	 *
	 * @template T
	 * @param \Closure(): T $tun
	 * @return T
	 * @throws NexthostingFehler BELEGT, wenn gerade eine läuft oder wartet
	 */
	public function allein(\Closure $tun): mixed {
		try {
			return $this->alleingang->tun($tun);
		} catch (LaufFehler $e) {
			throw $e->getMessage() === LaufFehler::BELEGT ? new NexthostingFehler(NexthostingFehler::BELEGT) : new NexthostingFehler(NexthostingFehler::INTERN, null, $e->getMessage());
		}
	}

	/**
	 * Zugangsdaten sichern, bevor irgendetwas anderes passiert.
	 *
	 * @param string|null $konto gekürzte Mailadresse des Kundenkontos, null = nicht genannt
	 * @param string $browser Prüfsumme des Browsers, in dem verbunden wurde; leer = Zustimmung nur mit Passwort
	 * @param list<string> $gruende warum der Admin noch zustimmen muss
	 * @param Speicherplatz|null $speicher
	 */
	public function ablegen(#[\SensitiveParameter] string $token, Zugang $zugang, bool $neuerBereich, ?string $konto, string $nutzer, string $browser, array $gruende, ?array $speicher): void {
		$alt = $this->merker->wartend();
		$this->merker->wartendMerken([
			'verbindung' => [
				'id' => bin2hex(random_bytes(8)),
				'seit' => $this->zeit->getTime(),
				'nutzer' => $nutzer,
				'neuer_bereich' => $neuerBereich,
				'konto' => $konto,
				'zugang' => $zugang->daten(),
				'token' => $this->merker->tokenVerschluesseln($token),
			],
			'geheim' => $zugang->geheim(),
			'browser' => $browser,
			'gruende' => $gruende,
			'schritte' => [],
			'speicher' => $speicher,
		]);
		if ($alt !== null && $alt['verbindung']['zugang']['bereich'] !== $zugang->bereich) {
			// Eine nie übernommene Verbindung davor: ihren Schlüssel nicht gültig liegen lassen
			$this->abmelden($alt['verbindung']);
		}
	}

	/**
	 * Wartende Zugangsdaten prüfen und als Speicherziel eintragen.
	 *
	 * @param bool $bestaetigt der Admin hat gerade ausdrücklich zugestimmt
	 * @param bool $ersetzen der Admin will das vorhandene andere Ziel ersetzen
	 * @return array{code: string, schritte: Schritte} code: verbunden, bestaetigen, anderes_ziel oder pruefung
	 * @throws NexthostingFehler UNBEKANNT, wenn nichts wartet; BELEGT, wenn gerade gesichert oder zurückgeholt wird. Die Daten warten dann weiter
	 */
	public function versuchen(bool $bestaetigt, bool $ersetzen): array {
		$w = $this->merker->wartend() ?? throw new NexthostingFehler(NexthostingFehler::UNBEKANNT);
		if ($w['gruende'] !== [] && !$bestaetigt) {
			return ['code' => 'bestaetigen', 'schritte' => []];
		}
		if ($this->anderesZiel($w['verbindung']['zugang']) && !$ersetzen) {
			return ['code' => NexthostingFehler::ANDERES_ZIEL, 'schritte' => []];
		}
		return $this->allein(fn (): array => $this->uebernehmen($w, $ersetzen));
	}

	/**
	 * @param Wartend $w
	 * @return array{code: string, schritte: Schritte}
	 */
	private function uebernehmen(#[\SensitiveParameter] array $w, bool $ersetzen): array {
		$zugang = $w['verbindung']['zugang'];
		$jetziges = $this->jetziges();
		$gleicherOrt = $jetziges !== null && self::gleicherOrt($jetziges, $zugang);
		$eingaben = [
			'endpunkt' => $zugang['endpunkt'],
			'region' => $zugang['region'],
			'bucket' => $zugang['bereich'],
			'ordner' => $gleicherOrt ? $jetziges['ordner'] : self::ORDNER,
			'schluessel_id' => $zugang['schluessel_id'],
			'geheimer_schluessel' => $w['geheim'],
			'pfadstil' => $zugang['pfad_stil'],
			'eigenes_netz' => $this->basis->test(),
			'ohne_tls' => $this->basis->test(),
		];
		// Derselbe Bereich mit neuem Schlüssel: Der alte gilt schon nicht mehr, also erst eintragen und dann prüfen
		$ergebnis = $gleicherOrt ? null : $this->pruefen($eingaben);
		if ($ergebnis !== null && !$ergebnis['gut']) {
			$w['schritte'] = $ergebnis['schritte'];
			// Zugestimmt ist zugestimmt: Der nächste Versuch fragt nur noch nach dem, was dann im Weg steht
			$w['gruende'] = [];
			$this->merker->wartendMerken($w);
			return ['code' => NexthostingFehler::PRUEFUNG, 'schritte' => $ergebnis['schritte']];
		}
		// Die Probe kann Minuten dauern: noch einmal frisch nachsehen, damit kein Ziel ersetzt wird, nach dem niemand gefragt wurde
		$this->config->clearCache();
		if ($this->anderesZiel($zugang) && !$ersetzen) {
			return ['code' => NexthostingFehler::ANDERES_ZIEL, 'schritte' => []];
		}
		$this->eintragen($eingaben, $w);
		return ['code' => 'verbunden', 'schritte' => ($ergebnis ?? $this->pruefen($eingaben))['schritte']];
	}

	/**
	 * Muss der Admin das Kundenkonto noch bestätigen? Immer, außer derselbe Bereich desselben Kontos ist schon das Ziel und nur
	 * der Schlüssel ist neu. Hat inzwischen eine andere Nextcloud übernommen, fragt derselbe Schritt, ob diese hier weiterführen soll.
	 *
	 * @param ZugangDaten $zugang
	 */
	public function kontoOffen(array $zugang, ?string $konto): bool {
		$v = $this->merker->verbindung();
		$jetziges = $this->jetziges();
		return $v === null || $jetziges === null || $konto === null || $konto !== $v['konto']
			|| $v['zugang']['bereich'] !== $zugang['bereich'] || !self::gleicherOrt($jetziges, $zugang) || $this->ersetzt();
	}

	/**
	 * Reicht für diese Zustimmung ein Klick? Nur im selben Browser und beim selben Admin, und nur wenn allein das Konto offen ist.
	 *
	 * @param Wartend $w
	 */
	public function klickReicht(array $w, string $nutzer, #[\SensitiveParameter] string $browser): bool {
		return $w['gruende'] !== [] && array_diff($w['gruende'], ['konto', 'konto_fehlt']) === [] && $w['schritte'] === []
			&& $nutzer !== '' && $nutzer === $w['verbindung']['nutzer']
			&& $w['browser'] !== '' && hash_equals($w['browser'], Kopplungen::summe($browser))
			&& !$this->anderesZiel($w['verbindung']['zugang']);
	}

	/**
	 * Ist ein Ziel eingerichtet, das nicht dieser Bereich ist?
	 *
	 * @param ZugangDaten $zugang
	 */
	public function anderesZiel(array $zugang): bool {
		$jetziges = $this->jetziges();
		return $jetziges !== null && !self::gleicherOrt($jetziges, $zugang);
	}

	/** Führt im Shop inzwischen eine andere Nextcloud diese Sicherung weiter? Der Schlüssel hier gilt dann nicht mehr. */
	public function ersetzt(): bool {
		$v = $this->merker->verbindung();
		$s = $this->merker->stand()['daten'];
		return $v !== null && $s !== null && $s['status'] === 'getrennt' && $s['grund'] === 'ersetzt' && !$this->anderesZiel($v['zugang']);
	}

	/** Ist der Vertrag zu dem Speicher, in den hier gesichert wird, beendet, und wissen es die Admins? */
	public function endeGenannt(): bool {
		return $this->verbunden() && str_starts_with($this->merker->gemeldet()[Meldungen::VERTRAG] ?? '', 'beendet');
	}

	/** Sind die Sicherungen dieser Nextcloud im verbundenen Bereich? Im Shop hat dort immer nur eine Nextcloud Zugang. */
	public function verbunden(): bool {
		$v = $this->merker->verbindung();
		return $v !== null && $this->aktiv($v['zugang']);
	}

	/**
	 * Sichert diese Nextcloud gerade mit genau diesem Zugang?
	 *
	 * @param ZugangDaten $zugang
	 */
	public function aktiv(array $zugang): bool {
		$jetziges = $this->jetziges();
		return $jetziges !== null && self::gleicherOrt($jetziges, $zugang) && $jetziges['schluessel_id'] === $zugang['schluessel_id'];
	}

	/**
	 * Ziel vergessen, wenn es zu diesem Zugang gehört. Ein anderes Ziel bleibt. Nur in allein() aufrufen.
	 *
	 * @param ZugangDaten $zugang
	 */
	public function zielEntfernen(array $zugang): bool {
		if (!$this->aktiv($zugang)) {
			return false;
		}
		$this->ziele->vergessen();
		return true;
	}

	/**
	 * Bei Nexthosting abmelden. Der Schlüssel wird widerrufen, Sicherungen und Vertrag bleiben.
	 *
	 * @param Verbindung $verbindung
	 * @return NexthostingFehler|null null = abgemeldet oder dort schon beendet
	 */
	public function abmelden(array $verbindung): ?NexthostingFehler {
		$token = $this->merker->token($verbindung);
		if ($token === null) {
			return new NexthostingFehler(NexthostingFehler::UNLESBAR);
		}
		try {
			$this->client->rufen('trennen', [], $token);
			return null;
		} catch (NexthostingFehler $e) {
			return in_array($e->getMessage(), [NexthostingFehler::TOKEN_UNGUELTIG, NexthostingFehler::GETRENNT], true) ? null : $e;
		}
	}

	/**
	 * @param array<string, string|bool> $eingaben
	 * @param Wartend $w
	 */
	private function eintragen(#[\SensitiveParameter] array $eingaben, #[\SensitiveParameter] array $w): void {
		$this->ziele->speichern(Zielarten::S3, $eingaben);
		$alt = $this->merker->verbindung();
		$neu = $w['verbindung'];
		$this->merker->verbindungMerken($neu);
		$this->merker->wartendLoeschen();
		$this->merker->standLoeschen();
		$bekannt = $alt !== null && $alt['konto'] === $neu['konto'] && $alt['zugang']['bereich'] === $neu['zugang']['bereich'];
		$this->meldungen->zuruecknehmen(!$bekannt);
		if (!$bekannt) {
			$this->meldungen->verbunden($neu['konto']);
		}
		if ($alt !== null && $alt['id'] !== $neu['id'] && $alt['zugang']['bereich'] !== $neu['zugang']['bereich']) {
			$this->abmelden($alt);
		}
	}

	/**
	 * @param array<string, string|bool> $eingaben
	 * @return array{gut: bool, schritte: Schritte}
	 */
	private function pruefen(#[\SensitiveParameter] array $eingaben): array {
		try {
			return $this->pruefung->pruefen($this->ziele->entwurf(Zielarten::S3, $eingaben));
		} catch (ZielFehler $e) {
			$text = $e instanceof EingabeFehler ? $e->serverText() : $this->zieltexte->text($e);
			return ['gut' => false, 'schritte' => [['schritt' => 'einstellung', 'titel' => '', 'ergebnis' => 'fehler', 'code' => $e->getMessage(), 'text' => $text, 'server' => $e instanceof EingabeFehler ? '' : $e->serverText()]]];
		}
	}

	/** @return array{art: string, endpunkt: string, bereich: string, ordner: string, schluessel_id: string}|null */
	private function jetziges(): ?array {
		$ziel = $this->ziele->gespeichert();
		if ($ziel === null) {
			return null;
		}
		$wert = static function (string $name) use ($ziel): string {
			$w = $ziel['werte'][$name] ?? '';
			return is_string($w) ? $w : '';
		};
		return ['art' => $ziel['art'], 'endpunkt' => $wert('endpunkt'), 'bereich' => $wert('bucket'), 'ordner' => $wert('ordner'), 'schluessel_id' => $wert('schluessel_id')];
	}

	/**
	 * @param array{art: string, endpunkt: string, bereich: string, ...} $ziel
	 * @param ZugangDaten $zugang
	 */
	private static function gleicherOrt(array $ziel, array $zugang): bool {
		return $ziel['art'] === Zielarten::S3 && $ziel['endpunkt'] === $zugang['endpunkt'] && $ziel['bereich'] === $zugang['bereich'];
	}
}
