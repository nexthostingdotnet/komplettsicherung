<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Controller;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Oberflaeche\Antworter;
use OCA\Komplettsicherung\Oberflaeche\Lage;
use OCA\Komplettsicherung\Rueckholung\Ganz\Auftraege;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzText;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Ganze Nextcloud zurückholen. Jede Aktion ist nur ein Auftrag für den nächsten Cron-Lauf. Ohne NoAdminRequired und ohne delegierte
 * Verwaltung: nur echte Admins.
 *
 * @psalm-api
 */
class GanzController extends Controller {
	public function __construct(
		IRequest $request,
		private GanzRueckholung $rueckholung,
		private Auftraege $auftraege,
		private Lage $lage,
		private Antworter $antworter,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Was würde geschehen, was steht im Weg? Ändert nichts. */
	#[FrontpageRoute(verb: 'GET', url: '/api/ganz/vorschau')]
	public function vorschau(string $stand = ''): JSONResponse {
		return $this->antworter->kurz(function () use ($stand): array {
			$v = $this->rueckholung->vorschau($stand);
			return ['vorschau' => ['probleme' => array_map(fn (array $p): array => ['code' => $p['code'], 'text' => GanzText::fehler($this->l, $p['code'], $p['stelle'])], $v['probleme'])] + $v];
		});
	}

	/**
	 * @param bool $abmelden alle Sitzungen und App-Passwörter aus der Sicherung verwerfen
	 * @param bool $trotz_schaden der Admin hat die Warnung „beschaedigt“ aus der Vorschau gesehen und will den Stand trotzdem
	 */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/ganz/starten')]
	public function starten(string $stand = '', bool $abmelden = false, bool $trotz_schaden = false): JSONResponse {
		return $this->auftrag(fn () => $this->auftraege->anlegen($stand, $abmelden, $trotz_schaden));
	}

	/** Noch nicht begonnenen Auftrag zurückziehen */
	#[FrontpageRoute(verb: 'POST', url: '/api/ganz/abbrechen')]
	public function abbrechen(): JSONResponse {
		return $this->auftrag(fn () => $this->auftraege->abbrechen());
	}

	/** @param bool $trotz_schaden wie bei starten(), nach dem Fehler „rueckholung_stand_beschaedigt“ */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/ganz/fortsetzen')]
	public function fortsetzen(bool $trotz_schaden = false): JSONResponse {
		return $this->auftrag(fn () => $this->auftraege->fortsetzen($trotz_schaden));
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/ganz/zurueck')]
	public function zurueck(): JSONResponse {
		return $this->auftrag(fn () => $this->auftraege->zurueck());
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/ganz/aufraeumen')]
	public function aufraeumen(): JSONResponse {
		return $this->auftrag(fn () => $this->auftraege->aufraeumen());
	}

	/** @param \Closure(): void $tun merkt nur vor; am Speicher liest höchstens die Vorprüfung */
	private function auftrag(\Closure $tun): JSONResponse {
		return $this->antworter->kurz(function () use ($tun): array {
			$tun();
			return ['lage' => $this->lage->daten()];
		});
	}
}
