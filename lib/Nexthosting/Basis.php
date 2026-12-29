<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\IConfig;

/**
 * Wohin gesendet wird. Nur „komplettsicherung_nexthosting_url“ in config.php kann die Adresse ändern (Testumgebungen); in der
 * Oberfläche gibt es dafür nichts.
 *
 * @psalm-api
 */
class Basis {
	public const SERVER = 'https://nexthosting.net';
	public const EINSTELLUNG = 'komplettsicherung_nexthosting_url';

	public function __construct(
		private IConfig $config,
	) {
	}

	/** Ohne Schrägstrich am Ende */
	public function adresse(): string {
		$test = $this->config->getSystemValueString(self::EINSTELLUNG, '');
		return preg_match('~\Ahttps?://[A-Za-z0-9.-]+(?::\d{1,5})?\z~', $test) === 1 ? $test : self::SERVER;
	}

	/** Testumgebung: Adressen im eigenen Netz und ohne TLS sind erlaubt. */
	public function test(): bool {
		return $this->adresse() !== self::SERVER;
	}

	/** Adresse von uns, die der Browser öffnen darf; alles andere wird null. */
	public function link(?string $adresse): ?string {
		return $adresse !== null
			&& strlen($adresse) <= 2048
			&& str_starts_with($adresse, $this->adresse() . '/')
			&& preg_match('~\A[A-Za-z0-9/:?#@!$&()*+,;=._\~%\[\]-]+\z~', $adresse) === 1
			? $adresse : null;
	}

	/** Endpunkt des Speichers: nur https, nur Rechner und höchstens Port und Pfad. Vereinheitlicht wie in der Eingabeprüfung. */
	public function endpunkt(?string $adresse): ?string {
		if ($adresse === null || strlen($adresse) > 255
			|| preg_match('~\A(https?)://([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)(:\d{1,5})?((?:/[A-Za-z0-9._-]+)*)/?\z~', $adresse, $t) !== 1) {
			return null;
		}
		if (($t[1] !== 'https' && !$this->test()) || preg_match('~/\.\.?(?:/|\z)~', $t[4]) === 1) {
			return null;
		}
		return $t[1] . '://' . strtolower($t[2]) . $t[3] . $t[4];
	}
}
