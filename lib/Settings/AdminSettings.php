<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Settings;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * Einstellungsseite der App im eigenen Abschnitt. Nur Admins sehen sie (Nextcloud prüft das für Admin-Einstellungen).
 *
 * @psalm-api
 */
class AdminSettings implements ISettings {
	#[\Override]
	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-einstellungen');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-einstellungen');
		return new TemplateResponse(Application::APP_ID, 'einstellungen', [], TemplateResponse::RENDER_AS_BLANK);
	}

	#[\Override]
	public function getSection(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}
}
