<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Controller;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * Eintrag im App-Menü. Die Oberfläche selbst liegt in den Verwaltungseinstellungen.
 *
 * @psalm-api
 */
class SeiteController extends Controller {
	public function __construct(
		IRequest $request,
		private IURLGenerator $url,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Ohne CSRF-Schutz, weil es ein Link ist; er ändert nichts. */
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): RedirectResponse {
		return new RedirectResponse($this->url->linkToRoute('settings.AdminSettings.index', ['section' => Application::APP_ID]));
	}
}
