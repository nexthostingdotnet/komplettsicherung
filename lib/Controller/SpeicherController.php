<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Controller;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Oberflaeche\Antworter;
use OCA\Komplettsicherung\Oberflaeche\Einrichtung;
use OCA\Komplettsicherung\Oberflaeche\Lage;
use OCA\Komplettsicherung\Oberflaeche\Speicherwechsel;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\Zielpruefung;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Speicher und Notfallschlüssel. Ohne NoAdminRequired und ohne delegierte Verwaltung: nur echte Admins. Alles, was Speicher oder
 * Schlüssel ändert oder zeigt, verlangt bei jedem Aufruf das Passwort.
 *
 * @psalm-api
 */
class SpeicherController extends Controller {
	private const LADEN = 20;
	private const RATEN = 'komplettsicherung_schluessel';

	public function __construct(
		IRequest $request,
		private ZielFabrik $ziele,
		private Zielpruefung $pruefung,
		private Speicherwechsel $wechsel,
		private Verzeichnis $verzeichnis,
		private Besitzwechsel $besitz,
		private Einrichtung $einrichtung,
		private Lage $lage,
		private Antworter $antworter,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/speicher/arten')]
	public function arten(): JSONResponse {
		return $this->antworter->antworten(fn (): array => ['arten' => $this->ziele->arten()]);
	}

	/** Fingerabdruck eines SFTP-Servers holen, ohne sich anzumelden. Begrenzt: Sonst ließe sich damit das interne Netz absuchen. */
	#[UserRateLimit(limit: 10, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/hostschluessel')]
	public function hostschluessel(string $server = '', int $port = 22, bool $eigenes_netz = false): JSONResponse {
		return $this->antworter->antworten(fn (): array => ['host' => $this->ziele->hostSchluessel($server, $port, $eigenes_netz)]);
	}

	/** Antwort siehe Speicherwechsel::einrichten() */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/einrichten')]
	public function einrichten(string $art = '', #[\SensitiveParameter] array $werte = [], bool $neu = false): JSONResponse {
		return $this->geheim(fn (): array => $this->wechsel->einrichten($art, $werte, $neu));
	}

	/** Was liegt im gespeicherten Speicher? */
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/erkennen')]
	public function erkennen(): JSONResponse {
		return $this->antworter->kurz(fn (): array => $this->wechsel->erkennen() + ['lage' => $this->lage->daten()]);
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/anlegen')]
	public function anlegen(): JSONResponse {
		return $this->geheim(fn (): array => ['schluessel' => $this->wechsel->anlegen()]);
	}

	/** Vorhandene Sicherung mit Notfallschlüssel oder Passwort öffnen */
	#[PasswordConfirmationRequired(strict: true)]
	#[BruteForceProtection(action: self::RATEN)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/verbinden')]
	public function verbinden(#[\SensitiveParameter] string $geheim = '', bool $passwort = false, ?string $art = null, #[\SensitiveParameter] ?array $werte = null): JSONResponse {
		$antwort = $this->mitLage(function () use ($geheim, $passwort, $art, $werte): array {
			$this->wechsel->verbinden($geheim, $passwort, $art, $werte);
			return [];
		});
		return self::drosseln($antwort, AblageFehler::SCHLUESSEL);
	}

	/** Verzeichnis einer verbundenen Sicherung laden; mehrmals aufrufen, bis „fertig“ kommt */
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/laden')]
	public function laden(): JSONResponse {
		return $this->antworter->kurz(fn (): array => ['fertig' => $this->verzeichnis->laden(new Zeitbudget(self::LADEN))], self::LADEN);
	}

	/**
	 * Ab jetzt sichert dieser Server in die Ablage; der bisherige hört auf
	 *
	 * @param string $besitzstand „fuehrung.besitzstand“ aus der Lage, die der Admin vor sich hatte
	 */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/weiterfuehren')]
	public function weiterfuehren(string $besitzstand = ''): JSONResponse {
		return $this->mitLage(function () use ($besitzstand): array {
			if ($besitzstand === '') {
				throw new \InvalidArgumentException('besitzstand_fehlt');
			}
			$this->besitz->bestaetigen($besitzstand);
			return [];
		});
	}

	/** Schreibt und liest im gespeicherten Speicher, deshalb begrenzt */
	#[UserRateLimit(limit: 20, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/pruefen')]
	public function pruefen(): JSONResponse {
		return $this->antworter->antworten(fn (): array => $this->pruefung->pruefen($this->ziele->oeffnen()));
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/speicher/trennen')]
	public function trennen(): JSONResponse {
		return $this->mitLage(function (): array {
			$this->wechsel->trennen();
			return [];
		});
	}

	/** @param array<array-key, mixed> $gruppen Nummer => Eingabe */
	#[BruteForceProtection(action: self::RATEN)]
	#[FrontpageRoute(verb: 'POST', url: '/api/schluessel/bestaetigen')]
	public function bestaetigen(#[\SensitiveParameter] array $gruppen = []): JSONResponse {
		$gut = false;
		$antwort = $this->mitLage(function () use ($gruppen, &$gut): array {
			$gut = $this->einrichtung->bestaetigen($gruppen);
			return ['richtig' => $gut];
		});
		if (!$gut) {
			$antwort->throttle();
		}
		return $antwort;
	}

	/** Neuer Notfallschlüssel; der alte gilt danach nicht mehr */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/schluessel/neu')]
	public function neu(): JSONResponse {
		return $this->geheim(fn (): array => ['schluessel' => $this->wechsel->schluesselNeu()]);
	}

	/** @param string|null $passwort null = entfernen */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/schluessel/passwort')]
	public function passwort(#[\SensitiveParameter] ?string $passwort = null): JSONResponse {
		return $this->mitLage(function () use ($passwort): array {
			$this->wechsel->passwort($passwort);
			return [];
		});
	}

	/** @param \Closure(): array<string, mixed> $tun */
	private function mitLage(\Closure $tun): JSONResponse {
		return $this->antworter->antworten(fn (): array => $tun() + ['lage' => $this->lage->daten()]);
	}

	/**
	 * Antwort kann den Notfallschlüssel enthalten und darf nirgends liegen bleiben.
	 *
	 * @param \Closure(): array<string, mixed> $tun
	 */
	private function geheim(\Closure $tun): JSONResponse {
		$antwort = $this->mitLage($tun);
		$antwort->addHeader('Cache-Control', 'no-store');
		return $antwort;
	}

	private static function drosseln(JSONResponse $antwort, string $code): JSONResponse {
		/** @var mixed $daten */
		$daten = $antwort->getData();
		if (is_array($daten) && ($daten['fehler'] ?? null) === $code) {
			$antwort->throttle();
		}
		return $antwort;
	}
}
