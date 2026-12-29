<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Krypto\Hauptschluessel;
use OCP\IAppConfig;
use OCP\Security\ICrypto;

/**
 * Hauptschlüssel und kopf.json auf diesem Server. Der Hauptschlüssel ist mit ICrypto verschlüsselt (Schlüssel aus „secret“
 * in config.php), damit nachts niemand etwas eingeben muss.
 */
class Schluesselspeicher {
	private const SCHLUESSEL = 'hauptschluessel';
	private const KOPF = 'kopf';
	private const FRAGE = 'notfall_frage';
	private const NUMMER = 'kopf_nummer';

	public function __construct(
		private IAppConfig $appConfig,
		private ICrypto $crypto,
	) {
	}

	/** @throws AblageFehler SCHLUESSEL, wenn er sich mit dem „secret“ dieses Servers nicht öffnen lässt */
	public function haupt(): ?Hauptschluessel {
		$v = $this->appConfig->getValueString(Application::APP_ID, self::SCHLUESSEL, '', true);
		if ($v === '') {
			return null;
		}
		try {
			$bytes = base64_decode($this->crypto->decrypt($v), true);
		} catch (\Exception) {
			$bytes = false;
		}
		return Hauptschluessel::ausBytes($bytes === false ? '' : $bytes);
	}

	public function kopf(): ?Kopf {
		$v = $this->appConfig->getValueString(Application::APP_ID, self::KOPF, '', true);
		return $v === '' ? null : Kopf::lesen($v);
	}

	public function kopfMerken(Kopf $kopf): void {
		$this->appConfig->setValueString(Application::APP_ID, self::KOPF, $kopf->text(), true);
		$nummer = max($kopf->nummer(), $this->hoechsteNummer($kopf->ablageId()));
		$this->appConfig->setValueString(Application::APP_ID, self::NUMMER, $kopf->ablageId() . ':' . $nummer);
	}

	/**
	 * Höchste Nummer von kopf.json, die dieser Server von einer Ablage gesehen hat, 0 = noch keine. Sie bleibt nach dem Trennen
	 * gemerkt, damit eine alte Fassung auch beim erneuten Verbinden auffällt.
	 */
	public function hoechsteNummer(string $ablageId): int {
		$t = explode(':', $this->appConfig->getValueString(Application::APP_ID, self::NUMMER), 2);
		return $t[0] === $ablageId ? (int)($t[1] ?? 0) : 0;
	}

	public function merken(Kopf $kopf, Hauptschluessel $haupt): void {
		$this->appConfig->setValueString(Application::APP_ID, self::SCHLUESSEL, $this->crypto->encrypt(base64_encode($haupt->bytes())), true, true);
		$this->kopfMerken($kopf);
	}

	/** Eine zufällige Gruppe des neuen Notfallschlüssels verschlüsselt merken, bis der Admin sie eingibt. */
	public function frageMerken(int $gruppe, #[\SensitiveParameter] string $antwort): void {
		$this->appConfig->setValueString(Application::APP_ID, self::FRAGE, $this->crypto->encrypt($gruppe . ':' . $antwort), true, true);
	}

	/** @return array{gruppe: int, antwort: string}|null null = bestätigt */
	public function frage(): ?array {
		$v = $this->appConfig->getValueString(Application::APP_ID, self::FRAGE, '', true);
		if ($v === '') {
			return null;
		}
		try {
			$t = explode(':', $this->crypto->decrypt($v), 2);
		} catch (\Exception) {
			$t = [];
		}
		return ['gruppe' => (int)($t[0] ?? 0), 'antwort' => $t[1] ?? ''];
	}

	public function frageLoeschen(): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::FRAGE);
	}

	public function leeren(): void {
		foreach ([self::SCHLUESSEL, self::KOPF, self::FRAGE] as $k) {
			$this->appConfig->deleteKey(Application::APP_ID, $k);
		}
	}
}
