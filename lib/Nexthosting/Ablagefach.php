<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\IAppConfig;
use OCP\Security\ICrypto;

/**
 * Ein JSON-Wert in den App-Einstellungen, als sensibel markiert und auf Wunsch zusätzlich mit ICrypto verschlüsselt.
 *
 * @psalm-api
 */
class Ablagefach {
	public function __construct(
		private IAppConfig $config,
		private ICrypto $crypto,
	) {
	}

	/** @return array<array-key, mixed>|null null = leer oder nicht lesbar */
	public function lesen(string $fach, bool $geheim = false): ?array {
		$text = $this->config->getValueString(Application::APP_ID, $fach, '', true);
		if ($text === '') {
			return null;
		}
		if ($geheim) {
			$text = $this->entschluesseln($text) ?? '';
		}
		/** @var mixed $daten */
		$daten = json_decode($text, true);
		return is_array($daten) ? $daten : null;
	}

	/** @param array<array-key, mixed> $daten */
	public function schreiben(string $fach, #[\SensitiveParameter] array $daten, bool $geheim = false): void {
		$text = json_encode($daten, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$this->config->setValueString(Application::APP_ID, $fach, $geheim ? $this->verschluesseln($text) : $text, true, true);
	}

	public function loeschen(string $fach): void {
		$this->config->deleteKey(Application::APP_ID, $fach);
	}

	public function verschluesseln(#[\SensitiveParameter] string $text): string {
		return $this->crypto->encrypt($text);
	}

	/** @return string|null null = „secret“ in config.php hat sich geändert */
	public function entschluesseln(string $text): ?string {
		try {
			return $this->crypto->decrypt($text);
		} catch (\Throwable) {
			return null;
		}
	}
}
