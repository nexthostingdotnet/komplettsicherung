<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCP\AppFramework\Utility\ITimeFactory;

/** Sicherungspunkte eines Laufs in ks_lauf. */
final class Laufpunkt implements Punkt {
	/** Läuft es so viele Sekunden am Stück, gilt der letzte Fehler als überstanden */
	private const ERHOLT = 600;

	/** @param Stoppuhr|null $nachFehler seit wann es nach einem Fehler wieder läuft */
	public function __construct(
		private int $lauf,
		private ?Stoppuhr $nachFehler,
		private Laufablage $laeufe,
		private Vermietung $miete,
		private ITimeFactory $zeit,
	) {
	}

	#[\Override]
	public function setzen(string $zustand, array $daten): void {
		// Erst die Vermietung: Wer sie verloren hat, darf den Stand des Nachfolgers nicht überschreiben
		$this->miete->verlaengern();
		$this->laeufe->sichern($this->lauf, $zustand, $daten, $this->zeit->getTime());
		if ($this->nachFehler !== null && $this->nachFehler->vergangen() >= self::ERHOLT) {
			$this->laeufe->fehlerVorbei($this->lauf);
			$this->nachFehler = null;
		}
		if ($this->laeufe->abbruchGewuenscht($this->lauf)) {
			throw new LaufFehler(LaufFehler::ABGEBROCHEN);
		}
	}
}
