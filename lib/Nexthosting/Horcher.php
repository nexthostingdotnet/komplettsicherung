<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Event\AblageVergessen;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Verbindet den Sicherungslauf mit der Kopplung: Scheitert der Speicher, wird der Vertrag nachgesehen; wird die Ablage auf diesem
 * Server entfernt, verschwinden auch Token und offene Kopplungen.
 *
 * @template-implements IEventListener<Speicherfehler|AblageVergessen>
 */
class Horcher implements IEventListener {
	public function __construct(
		private Standabfrage $stand,
		private Verwaltung $verwaltung,
		private Uebernahme $uebernahme,
		private Melder $melder,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof Speicherfehler) {
			$abgelehnt = in_array($event->code(), [ZielFehler::ANMELDUNG, ZielFehler::RECHTE], true);
			$this->stand->nachFehler($abgelehnt && $this->uebernahme->verbunden());
			if ($this->uebernahme->ersetzt()) {
				$event->begruenden(AblageFehler::ANDERER_SERVER);
			}
			$this->melder->sperreGenannt($this->uebernahme->endeGenannt());
		} else {
			$this->verwaltung->vergessen();
		}
	}
}
