<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Controller;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Nexthosting\Fehlertexte;
use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;
use OCA\Komplettsicherung\Nexthosting\Standabfrage;
use OCA\Komplettsicherung\Nexthosting\Uebersicht;
use OCA\Komplettsicherung\Nexthosting\Verbinden;
use OCA\Komplettsicherung\Nexthosting\Verwaltung;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * „Mit Nexthosting verbinden“ für die Oberfläche. Ohne NoAdminRequired und ohne delegierte Verwaltung: nur echte Admins.
 * Jede Antwort enthält unter „stand“ die ganze Übersicht, Fehler dazu „fehler“ und „text“ mit Status 409.
 *
 * @psalm-api
 */
class NexthostingController extends Controller {
	private const COOKIE = 'komplettsicherung_nexthosting';
	/** wie lange eine Kopplung gemerkt wird */
	private const COOKIE_TAGE = 60;

	public function __construct(
		IRequest $request,
		private Verbinden $verbinden,
		private Verwaltung $verwaltung,
		private Standabfrage $standabfrage,
		private Uebersicht $uebersicht,
		private Fehlertexte $texte,
		private IUserSession $session,
		private IURLGenerator $url,
		private ITimeFactory $zeit,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/nexthosting/stand')]
	public function stand(): JSONResponse {
		return new JSONResponse(['stand' => $this->uebersicht->daten($this->nutzer(), $this->cookie())]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/stand')]
	public function aktualisieren(): JSONResponse {
		return $this->tun(function (): array {
			$this->standabfrage->vonHand();
			return [];
		});
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/starten')]
	public function starten(): JSONResponse {
		$cookie = $this->cookie();
		$geheimnis = $cookie !== '' ? $cookie : Verbinden::zufall(32);
		$antwort = $this->tun(function () use ($geheimnis): array {
			/** @var mixed $groesse */
			$groesse = $this->request->getParam('groesse_bytes');
			if ($groesse !== null && !is_int($groesse)) {
				throw new NexthostingFehler(NexthostingFehler::EINGABE);
			}
			return ['adresse' => $this->verbinden->starten($this->nutzer(), $geheimnis, $groesse)];
		});
		if ($antwort->getStatus() === Http::STATUS_OK) {
			// HttpOnly, Secure (bei https) und der Pfad kommen von Nextcloud
			$antwort->addCookie(self::COOKIE, $geheimnis, $this->zeit->getDateTime('+' . (string)self::COOKIE_TAGE . ' days'), 'Lax');
		}
		return $antwort;
	}

	/**
	 * Rücksprung von nexthosting.net. Leitet immer sofort weiter, damit der Code nicht in Adresszeile und Verlauf bleibt.
	 *
	 * Ohne CSRF-Schutz, weil der Aufruf von einer fremden Seite kommen muss; den Schutz übernimmt der state (siehe Verbinden).
	 */
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/nexthosting/zurueck')]
	public function zurueck(): RedirectResponse {
		/** @var mixed $state */
		$state = $this->request->getParam('state');
		/** @var mixed $code */
		$code = $this->request->getParam('code');
		$bekannt = is_string($state) && is_string($code) && $this->verbinden->zurueck($state, $code, $this->nutzer(), $this->cookie());
		$antwort = new RedirectResponse($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID, 'nexthosting' => $bekannt ? 'zurueck' : 'unbekannt']));
		$antwort->addHeader('Referrer-Policy', 'no-referrer');
		$antwort->addHeader('Cache-Control', 'no-store');
		return $antwort;
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/nochmal')]
	public function nochmal(): JSONResponse {
		return $this->tun(function (): array {
			$this->verbinden->nochmal($this->nutzer());
			return [];
		});
	}

	/** Ohne Passwort: Verbinden prüft, dass es derselbe Browser und Admin ist und allein das Kundenkonto offen ist. */
	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/bestaetigen')]
	public function bestaetigen(): JSONResponse {
		return $this->tun(function (): array {
			$this->verbinden->bestaetigen($this->kennung(), $this->nutzer(), $this->cookie());
			return [];
		});
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/uebernehmen')]
	public function uebernehmen(): JSONResponse {
		return $this->tun(function (): array {
			$this->verbinden->uebernehmen($this->kennung(), $this->request->getParam('ziel_ersetzen') === true);
			return [];
		});
	}

	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/verwerfen')]
	public function verwerfen(): JSONResponse {
		return $this->tun(function (): array {
			$this->verbinden->verwerfen();
			return [];
		});
	}

	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/abbrechen')]
	public function abbrechen(): JSONResponse {
		return $this->tun(function (): array {
			$this->verbinden->abbrechen();
			return [];
		});
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/erneuern')]
	public function erneuern(): JSONResponse {
		return $this->tun(function (): array {
			$this->verwaltung->erneuern();
			return [];
		});
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/nexthosting/trennen')]
	public function trennen(): JSONResponse {
		return $this->tun(fn (): array => ['getrennt' => $this->verwaltung->trennen()]);
	}

	/** @param \Closure(): array<string, mixed> $tun */
	private function tun(\Closure $tun): JSONResponse {
		try {
			$mehr = $tun();
			return new JSONResponse($mehr + ['stand' => $this->uebersicht->daten($this->nutzer(), $this->cookie())]);
		} catch (\Throwable $e) {
			// Nicht weiterwerfen: Nextcloud schriebe die Aufrufwerte der Ausnahme mit ins Protokoll
			$fehler = $e instanceof NexthostingFehler ? $e : Verbinden::unerwartet($e);
		}
		if ($fehler->technik() !== '') {
			$this->logger->warning('Nexthosting: {fehler} ({technik})', ['app' => Application::APP_ID, 'fehler' => $fehler->getMessage(), 'technik' => $fehler->technik()]);
		}
		return new JSONResponse([
			'fehler' => $fehler->getMessage(),
			'text' => $this->texte->text($fehler->getMessage()),
			'warten' => $fehler->warten(),
			'stand' => $this->uebersicht->daten($this->nutzer(), $this->cookie()),
		], Http::STATUS_CONFLICT);
	}

	private function nutzer(): string {
		return $this->session->getUser()?->getUID() ?? '';
	}

	/** Kennung der wartenden Verbindung, die der Admin auf dem Bildschirm hat */
	private function kennung(): string {
		/** @var mixed $id */
		$id = $this->request->getParam('id');
		return is_string($id) ? $id : '';
	}

	private function cookie(): string {
		/** @var mixed $wert */
		$wert = $this->request->getCookie(self::COOKIE);
		return is_string($wert) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $wert) === 1 ? $wert : '';
	}
}
