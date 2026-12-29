<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Schaut stündlich, ob der tägliche Stand an der Reihe ist. Ohne Verbindung sendet er nichts.
 *
 * @psalm-api
 */
class StandJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Standabfrage $stand,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		$this->stand->wennFaellig();
	}
}
