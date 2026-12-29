<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\BackgroundJob;

use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Notification\Melder;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Bei jedem Cron-Lauf: offenen Lauf fortsetzen oder nach Zeitplan einen neuen beginnen.
 *
 * @psalm-api
 */
class SicherungJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Laufdienst $dienst,
		private Konfig $konfig,
		private Melder $melder,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		if ($this->dienst->faellig()) {
			try {
				$this->dienst->sichern('zeitplan');
			} catch (LaufFehler $e) {
				// Es läuft schon etwas: Der Termin bleibt fällig, bis das vorbei ist
				if ($e->getMessage() !== LaufFehler::BELEGT) {
					$this->melder->gescheitert($e->getMessage());
					return;
				}
			}
		}
		$this->dienst->weiter(Zeitbudget::fuerJob($this->konfig->cronAktiv()));
	}
}
