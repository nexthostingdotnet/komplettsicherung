<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Nur eine Änderung an der Verbindung zur Zeit: Rücksprung, Übernehmen, Erneuern, Trennen und das Ablegen des Standes.
 *
 * @psalm-api
 */
class Sperre {
	private const NAME = 'komplettsicherung/nexthosting';
	private const PAUSE = 200000;

	public function __construct(
		private ILockingProvider $sperren,
		private IAppConfig $config,
	) {
	}

	/**
	 * @template T
	 * @param \Closure(): T $tun
	 * @param int $geduld so viele Sekunden auf eine laufende Aktion warten
	 * @return T
	 * @throws NexthostingFehler LAEUFT
	 */
	public function allein(\Closure $tun, int $geduld = 5): mixed {
		$versuche = max(1, intdiv($geduld * 1000000, self::PAUSE));
		for ($i = 1; ; $i++) {
			try {
				$this->sperren->acquireLock(self::NAME, ILockingProvider::LOCK_EXCLUSIVE, 'Complete Backup: Nexthosting');
				break;
			} catch (LockedException) {
				if ($i >= $versuche) {
					throw new NexthostingFehler(NexthostingFehler::LAEUFT, 10);
				}
				usleep(self::PAUSE);
			}
		}
		try {
			// Was vor der Sperre gelesen wurde, kann eine andere Anfrage inzwischen geändert haben
			$this->config->clearCache();
			return $tun();
		} finally {
			$this->sperren->releaseLock(self::NAME, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
