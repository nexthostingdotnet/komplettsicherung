<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Controller;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Oberflaeche\Antworter;
use OCA\Komplettsicherung\Oberflaeche\Einrichtung;
use OCA\Komplettsicherung\Oberflaeche\Lage;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Lage für alle Seiten der Oberfläche und die Einstellungen. Ohne NoAdminRequired und ohne delegierte Verwaltung: nur echte Admins.
 *
 * @psalm-api
 */
class LageController extends Controller {
	public function __construct(
		IRequest $request,
		private Lage $lage,
		private Konfig $konfig,
		private Einrichtung $einrichtung,
		private Antworter $antworter,
		private Melder $melder,
		private IUserSession $session,
		private ITimeFactory $zeit,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/lage')]
	public function lage(): JSONResponse {
		return $this->antworter->antworten(fn (): array => ['lage' => $this->lage->daten()]);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/groesse')]
	public function groesse(): JSONResponse {
		return $this->antworter->antworten(fn (): array => ['bytes' => $this->lage->groesse()]);
	}

	/** Mit Passwort, aber nicht bei jeder Änderung. Was den Schutz senkt, lehnt dieser Weg ab, siehe senken(). */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/einstellungen')]
	public function einstellungen(): JSONResponse {
		return $this->antworter->antworten(function (): array {
			$werte = $this->request->getParams();
			if ($this->konfig->senktSchutz($werte)) {
				throw new \InvalidArgumentException('schutz_sinkt');
			}
			$this->konfig->setzen($werte, $this->zeit->getTime());
			return ['lage' => $this->lage->daten()];
		});
	}

	/** Einstellungen, die weniger schützen: jedes Mal mit Passwort, und alle Admins erfahren davon */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/einstellungen/senken')]
	public function senken(): JSONResponse {
		return $this->antworter->antworten(function (): array {
			$werte = $this->request->getParams();
			$sinkt = $this->konfig->senktSchutz($werte);
			$this->konfig->setzen($werte, $this->zeit->getTime());
			if ($sinkt) {
				$this->melder->schutzGesenkt($this->session->getUser()?->getDisplayName() ?? '');
			}
			return ['lage' => $this->lage->daten()];
		});
	}

	/** Letzter Schritt des geführten Starts erledigt */
	#[FrontpageRoute(verb: 'POST', url: '/api/fertig')]
	public function fertig(): JSONResponse {
		return $this->antworter->antworten(function (): array {
			$this->einrichtung->fertigSetzen(true);
			return ['lage' => $this->lage->daten()];
		});
	}
}
