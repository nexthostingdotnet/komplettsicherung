<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Defaults;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * „Mit Nexthosting verbinden“: vom Klick bis zu den Zugangsdaten.
 *
 * Schutz gegen untergeschobene Kopplungen, ohne PHP-Sitzung (zwischen Klick und Rücksprung können Wochen liegen):
 *  - Eine Kopplung entsteht nur durch einen Admin mit CSRF-Schutz und Passwortbestätigung. Ein Rücksprung ohne passenden,
 *    hier gemerkten state löst nichts aus, auch keine Anfrage an uns. Ein Fremder kann also keine eigene Kopplung unterschieben.
 *  - Eingelöst wird mit Kopplungsnummer und Prüfwert von hier (PKCE). Ein Code aus einer anderen Kopplung passt nie dazu.
 *  - Der Rücksprung zählt nur für einen angemeldeten Admin und nur einmal.
 *  - Vor dem ersten Benutzen bestätigt ein Admin das Kundenkonto, dem der Speicher gehört. So fällt auf, wenn jemand anders mit
 *    seinem Konto zugestimmt und den Rücksprung hierher geschoben hat. Zugestimmt wird immer genau dem, was angezeigt wurde.
 *  - Der Browser, in dem geklickt wurde, trägt ein eigenes, langes Cookie; gemerkt ist nur dessen Prüfsumme. Kommt der
 *    Rücksprung in einem anderen Browser oder bei einem anderen Admin an (etwa über den Link aus einer Mail), werden die
 *    Zugangsdaten zwar abgeholt, weil der Code nur Minuten gilt, aber die Zustimmung braucht dann zusätzlich das
 *    Passwort. Dasselbe gilt, wenn schon ein anderes Ziel eingerichtet ist.
 *
 * @psalm-import-type Kopplung from Kopplungen
 * @psalm-import-type Schritte from Merker
 * @psalm-import-type Wartend from Merker
 * @psalm-api
 */
class Verbinden {
	private const SPRACHEN = ['de', 'en', 'fr', 'es', 'it', 'pl', 'nl', 'da'];
	/** Derselbe Code darf noch einmal eingelöst werden */
	private const NOCHMAL = [
		NexthostingFehler::SPEICHER_NICHT_ERREICHBAR, NexthostingFehler::NICHT_ERREICHBAR, NexthostingFehler::ZU_OFT, NexthostingFehler::INTERN,
	];
	/** Der Code ist hin, die Kopplung nicht: Adresse noch einmal öffnen und erneut zustimmen */
	private const NEU_ZUSTIMMEN = [
		NexthostingFehler::CODE_ABGELAUFEN, NexthostingFehler::KEIN_SPEICHER, NexthostingFehler::GESPERRT,
		NexthostingFehler::ZU_VIELE_BEREICHE, NexthostingFehler::AUSGESCHALTET,
	];

	public function __construct(
		private Client $client,
		private Antworten $antworten,
		private Kopplungen $kopplungen,
		private Merker $merker,
		private Uebernahme $uebernahme,
		private Sperre $sperre,
		private IURLGenerator $url,
		private Defaults $defaults,
		private IAppManager $apps,
		private IFactory $sprachen,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Kopplung beginnen.
	 *
	 * @param int|null $groesse geschätzte Größe der Sicherung in Bytes, wenn sie schon bekannt ist
	 * @param string $browser Geheimnis aus dem Cookie dieses Browsers; leer = es muss später bestätigt werden
	 * @return string Adresse auf nexthosting.net, die der Browser öffnen soll
	 * @throws NexthostingFehler
	 */
	public function starten(string $nutzer, #[\SensitiveParameter] string $browser, ?int $groesse = null): string {
		$pruefwert = self::zufall(48);
		$state = self::zufall(32);
		$felder = [
			'rueckadresse' => $this->rueckadresse(),
			'pruefsumme' => rtrim(strtr(base64_encode(hash('sha256', $pruefwert, true)), '+/', '-_'), '='),
			'methode' => 'S256',
			'state' => $state,
			'name' => mb_substr(trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $this->defaults->getName())), 0, 100),
			'version' => $this->apps->getAppVersion(Application::APP_ID),
			'sprache' => $this->sprache(),
		];
		if ($groesse !== null && $groesse > 0) {
			$felder['groesse_bytes'] = $groesse;
		}
		return $this->sperre->allein(function () use ($felder, $state, $pruefwert, $nutzer, $browser): string {
			$a = $this->antworten->anfrage($this->client->rufen('anfrage', $felder));
			$this->kopplungen->anlegen($a['kopplung'], $state, $pruefwert, $a['adresse'], $nutzer, $browser);
			$this->merker->ergebnisLoeschen();
			return $a['adresse'];
		});
	}

	/**
	 * Rücksprung vom Shop. Wirft nie: Was dabei herauskam, steht danach im Merker, denn der Browser wird sofort auf eine Adresse
	 * ohne code weitergeleitet. Hier wird auch nichts protokolliert, weil Nextcloud die Adresse der Anfrage dazuschreibt.
	 *
	 * @return bool false = der state gehört zu keiner Kopplung dieser Nextcloud; es ist nichts passiert
	 */
	public function zurueck(#[\SensitiveParameter] string $state, #[\SensitiveParameter] string $code, string $nutzer, #[\SensitiveParameter] string $browser): bool {
		if (preg_match('/\A[A-Za-z0-9._~-]{16,200}\z/', $state) !== 1 || preg_match('/\A[A-Za-z0-9_-]{20,200}\z/', $code) !== 1) {
			return false;
		}
		try {
			// Lieber warten als ablehnen: Der Code gilt nur wenige Minuten
			return $this->sperre->allein(function () use ($state, $code, $nutzer, $browser): bool {
				$k = $this->kopplungen->mitState($state);
				if ($k === null) {
					return $this->kopplungen->geradeVerbraucht($state);
				}
				$gruende = [];
				if ($k['browser'] === '' || !hash_equals($k['browser'], Kopplungen::summe($browser))) {
					$gruende[] = 'anderer_browser';
				}
				if ($k['nutzer'] !== '' && $k['nutzer'] !== $nutzer) {
					$gruende[] = 'anderer_nutzer';
				}
				$this->einloesen($k, $code, $nutzer, $gruende);
				return true;
			}, 45);
		} catch (\Throwable $e) {
			$this->festhalten($e instanceof NexthostingFehler ? $e : self::unerwartet($e));
			return true;
		}
	}

	/**
	 * Denselben Code nach einem Ausfall noch einmal einlösen. Offene Rückfragen aus dem Rücksprung bleiben offen.
	 *
	 * @throws NexthostingFehler UNBEKANNT, wenn kein Code mehr da ist; sonst, was beim Einlösen schiefging
	 */
	public function nochmal(string $nutzer): void {
		$this->sperre->allein(function () use ($nutzer): void {
			$k = $this->kopplungen->mitCode() ?? throw new NexthostingFehler(NexthostingFehler::UNBEKANNT);
			$rest = $k['nochmal_ab'] - $this->zeit->getTime();
			if ($rest > 0) {
				throw new NexthostingFehler(NexthostingFehler::WARTEN, $rest);
			}
			$fehler = $this->einloesen($k, $k['code'], $nutzer, $k['gruende']);
			if ($fehler !== null) {
				throw $fehler;
			}
		});
	}

	/**
	 * Das Kundenkonto mit einem Klick bestätigen, ohne Passwort.
	 *
	 * @param string $id Kennung dessen, was der Admin gesehen hat
	 * @throws NexthostingFehler PASSWORT, wenn der Klick nicht reicht; sonst wie uebernehmen()
	 */
	public function bestaetigen(string $id, string $nutzer, #[\SensitiveParameter] string $browser): void {
		$this->sperre->allein(function () use ($id, $nutzer, $browser): void {
			if (!$this->uebernahme->klickReicht($this->wartend($id), $nutzer, $browser)) {
				throw new NexthostingFehler(NexthostingFehler::PASSWORT);
			}
			$this->zustimmen(false);
		});
	}

	/**
	 * Wartende Zugangsdaten nach Rückfrage übernehmen. Der Aufrufer hat das Passwort bestätigen lassen.
	 *
	 * @param string $id Kennung dessen, was der Admin gesehen hat
	 * @throws NexthostingFehler ANDERES_ZIEL ohne $ersetzen, PRUEFUNG, GEAENDERT, UNBEKANNT, BELEGT
	 */
	public function uebernehmen(string $id, bool $ersetzen): void {
		$this->sperre->allein(function () use ($id, $ersetzen): void {
			$this->wartend($id);
			$this->zustimmen($ersetzen);
		});
	}

	/**
	 * @return Wartend
	 * @throws NexthostingFehler
	 */
	private function wartend(string $id): array {
		$w = $this->merker->wartend() ?? throw new NexthostingFehler(NexthostingFehler::UNBEKANNT);
		return $w['verbindung']['id'] === $id ? $w : throw new NexthostingFehler(NexthostingFehler::GEAENDERT);
	}

	/** @throws NexthostingFehler */
	private function zustimmen(bool $ersetzen): void {
		$e = $this->uebernahme->versuchen(true, $ersetzen);
		$this->merken($e['code'], null, '', $e['schritte']);
		if ($e['code'] !== 'verbunden') {
			throw new NexthostingFehler($e['code'] === NexthostingFehler::ANDERES_ZIEL ? NexthostingFehler::ANDERES_ZIEL : NexthostingFehler::PRUEFUNG);
		}
	}

	/** Wartende Zugangsdaten ablehnen: hier löschen und den Schlüssel widerrufen lassen. */
	public function verwerfen(): void {
		$this->sperre->allein(function (): void {
			$w = $this->merker->wartend();
			if ($w !== null) {
				$this->merker->wartendLoeschen();
				$this->uebernahme->abmelden($w['verbindung']);
			}
			$this->merker->ergebnisLoeschen();
		});
	}

	/** Begonnene, nicht beendete Kopplungen vergessen. */
	public function abbrechen(): void {
		$this->sperre->allein(function (): void {
			$this->kopplungen->verwerfen();
			$this->merker->ergebnisLoeschen();
		});
	}

	/** Adresse des Rücksprungs, wie sie der Browser sieht; nur ASCII. */
	public function rueckadresse(): string {
		$adresse = $this->url->linkToRouteAbsolute(Application::APP_ID . '.nexthosting.zurueck');
		if (preg_match('~\A(https?://)([^/:]+)(.*)\z~s', $adresse, $t) !== 1) {
			return $adresse;
		}
		$host = preg_match('/[^\x00-\x7f]/', $t[2]) === 1 ? idn_to_ascii($t[2]) : $t[2];
		$rest = (string)preg_replace_callback('/[^\x21-\x7e]/', static fn (array $z): string => rawurlencode($z[0]), $t[3]);
		return $t[1] . ($host === false ? $t[2] : $host) . $rest;
	}

	/**
	 * @param Kopplung $k
	 * @param list<string> $gruende
	 */
	private function einloesen(#[\SensitiveParameter] array $k, #[\SensitiveParameter] string $code, string $nutzer, array $gruende): ?NexthostingFehler {
		// Vor dem Aufruf merken: Stirbt dieser Prozess, kann der Admin es mit demselben Code noch einmal versuchen
		$k = $this->kopplungen->codeMerken($k, $code, $gruende);
		try {
			$a = $this->antworten->abholen($this->client->rufen('abholen', ['kopplung' => $k['kopplung'], 'code' => $code, 'pruefwert' => $k['pruefwert']]));
		} catch (NexthostingFehler $e) {
			if (in_array($e->getMessage(), self::NOCHMAL, true)) {
				$this->kopplungen->codeMerken($k, $code, $gruende, $this->zeit->getTime() + ($e->warten() ?? 30));
			} elseif (in_array($e->getMessage(), self::NEU_ZUSTIMMEN, true)) {
				$this->kopplungen->codeMerken($k, '');
			} else {
				$this->kopplungen->verbrauchen($k);
			}
			$this->festhalten($e);
			return $e;
		}
		if ($this->uebernahme->kontoOffen($a['zugang']->daten(), $a['konto'])) {
			$gruende[] = $a['konto'] === null ? 'konto_fehlt' : 'konto';
		}
		$this->uebernahme->ablegen($a['token'], $a['zugang'], $a['neuer_bereich'], $a['konto'], $nutzer, $k['browser'], $gruende, $a['speicher']);
		$this->kopplungen->verbrauchen($k);
		try {
			$e = $this->uebernahme->versuchen(false, false);
		} catch (NexthostingFehler $e) {
			// Der Code ist eingelöst, die Zugangsdaten warten: Der Admin kann sie übernehmen, sobald nichts mehr läuft
			$this->festhalten($e);
			return $e;
		}
		$this->merken($e['code'], null, '', $e['schritte']);
		return null;
	}

	private function festhalten(NexthostingFehler $e): void {
		$this->merken($e->getMessage(), $e->warten(), $e->technik(), []);
	}

	/** @param Schritte $schritte */
	private function merken(string $code, ?int $warten, string $technik, array $schritte): void {
		$this->merker->ergebnisMerken(['code' => $code, 'zeit' => $this->zeit->getTime(), 'warten' => $warten, 'technik' => $technik, 'schritte' => $schritte]);
	}

	/** Nur Art und Ort: Meldungen fremder Ausnahmen können Werte aus der Anfrage tragen. */
	public static function unerwartet(\Throwable $e): NexthostingFehler {
		return new NexthostingFehler(NexthostingFehler::INTERN, null, $e::class . ' ' . basename($e->getFile()) . ':' . (string)$e->getLine());
	}

	private function sprache(): string {
		$sprache = strtolower(substr($this->sprachen->findLanguage(Application::APP_ID), 0, 2));
		return in_array($sprache, self::SPRACHEN, true) ? $sprache : 'en';
	}

	/**
	 * Zufall als base64url.
	 *
	 * @param int<1, max> $bytes
	 */
	public static function zufall(int $bytes): string {
		return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
	}
}
