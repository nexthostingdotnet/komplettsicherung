<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Einheitlicher Fehler aller Speicherziele. getMessage() ist einer der Codes unten; die Antwort des Servers steht getrennt,
 * gekürzt und ohne Zugangsdaten, damit sie dem Admin gezeigt werden darf.
 *
 * @psalm-api
 */
class ZielFehler extends \RuntimeException {
	public const VERBINDUNG = 'verbindung';
	public const ANMELDUNG = 'anmeldung';
	public const RECHTE = 'rechte';
	public const VOLL = 'voll';
	/** Speicher wegen offener Rechnung oder Vertragsende gesperrt */
	public const GESPERRT = 'gesperrt';
	public const FEHLT = 'fehlt';
	public const DROSSELUNG = 'drosselung';
	public const SERVER = 'server';
	/** Einstellungen unvollständig oder unzulässig */
	public const EINSTELLUNG = 'einstellung';

	/** @param self::* $code */
	public function __construct(
		string $code,
		private string $serverText = '',
		?\Throwable $vorher = null,
	) {
		parent::__construct($code, 0, $vorher);
	}

	/** @psalm-api */
	public function serverText(): string {
		return $this->serverText;
	}

	/** Lohnt ein weiterer Versuch nach einer Pause? */
	public function voruebergehend(): bool {
		return in_array($this->getMessage(), [self::VERBINDUNG, self::DROSSELUNG, self::SERVER], true);
	}
}
