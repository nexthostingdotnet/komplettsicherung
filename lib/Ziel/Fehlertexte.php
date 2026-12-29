<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Fehlercodes der Speicherziele als Satz für den Admin. Die Antwort des Servers steht getrennt in ZielFehler::serverText().
 *
 * @psalm-api
 */
class Fehlertexte {
	public function __construct(
		private IL10N $l,
	) {
	}

	public function text(ZielFehler $fehler): string {
		return match ($fehler->getMessage()) {
			ZielFehler::VERBINDUNG => $this->l->t('The storage cannot be reached.'),
			ZielFehler::ANMELDUNG => $this->l->t('The storage rejects the credentials.'),
			ZielFehler::RECHTE => $this->l->t('The credentials are correct but do not allow this action.'),
			ZielFehler::VOLL => $this->l->t('The storage is full.'),
			ZielFehler::GESPERRT => $this->l->t('The provider has locked the storage.'),
			ZielFehler::FEHLT => $this->l->t('The file or folder does not exist at the storage.'),
			ZielFehler::DROSSELUNG => $this->l->t('The storage is currently refusing further requests. Try again later.'),
			ZielFehler::EINSTELLUNG => $this->l->t('A setting is not correct.'),
			default => $this->l->t('The storage reports an error.'),
		};
	}
}
