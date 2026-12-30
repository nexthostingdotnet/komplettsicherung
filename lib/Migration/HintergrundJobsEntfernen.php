<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Migration;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\BackgroundJob\SicherungJob;
use OCA\Komplettsicherung\BackgroundJob\WachJob;
use OCA\Komplettsicherung\BackgroundJob\WiederherstellenJob;
use OCA\Komplettsicherung\Nexthosting\StandJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Nimmt die Hintergrundaufträge der App heraus. Nextcloud führt diesen Schritt schon beim Deaktivieren aus und trägt die
 * Aufträge aus info.xml beim Aktivieren wieder ein. Schlüssel, Zugangsdaten und Verlauf bleiben absichtlich stehen, damit
 * niemand durch das Entfernen der App seine Sicherungen verliert; dafür gibt es komplettsicherung:entfernen.
 *
 * @psalm-api
 */
class HintergrundJobsEntfernen implements IRepairStep {
	public const JOBS = [SicherungJob::class, WachJob::class, WiederherstellenJob::class, StandJob::class];

	public function __construct(
		private IJobList $jobList,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Remove background jobs of ' . Application::APP_ID;
	}

	#[\Override]
	public function run(IOutput $output): void {
		foreach (self::JOBS as $klasse) {
			$this->jobList->remove($klasse);
		}
	}
}
