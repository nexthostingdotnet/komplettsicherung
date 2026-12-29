<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\BackgroundJob;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * Passt auf den anderen Job auf. Wird der mitten in der Arbeit beendet, hält Nextcloud ihn zwölf Stunden für laufend; hier wird
 * er wieder freigegeben. Meldet außerdem, wenn es zu lange keine gute Sicherung gab.
 *
 * @psalm-api
 */
class WachJob extends TimedJob {
	private const ZU_LANGE = 172800;

	public function __construct(
		ITimeFactory $time,
		private IJobList $jobs,
		private Laufdienst $dienst,
		private Laufablage $laeufe,
		private Vermietung $miete,
		private Konfig $konfig,
		private Melder $melder,
		private AblageDienst $ablage,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		$faellig = $this->dienst->faellig();
		if (!$this->miete->belegt() && ($this->laeufe->offen() !== null || $faellig)) {
			$this->jobs->add(SicherungJob::class);
		}
		if (!$this->konfig->zeitplanAn() || !$this->ablage->eingerichtet()) {
			$this->melder->nichtUeberfaellig();
			return;
		}
		$anderer = $this->dienst->anderer();
		if ($anderer !== null) {
			// „Zu lange keine Sicherung“ wäre hier die falsche Auskunft
			$this->melder->nichtUeberfaellig();
			$this->melder->andererServer($anderer['name'], $anderer['getrennt']);
			return;
		}
		$start = max($this->konfig->merker('letzte_gute'), $this->konfig->merker('zeitplan_seit'));
		if ($start === 0) {
			// Neuer Speicher bei laufendem Zeitplan: Die Merker sind mit dem alten gegangen. Die Frist beginnt jetzt, außer die
			// erste Sicherung ist gerade dran: „zeitplan_seit“ würde sie auf den nächsten Tag schieben.
			$start = $this->time->getTime();
			if (!$faellig) {
				$this->konfig->merken('zeitplan_seit', $start);
			}
		}
		$letzter = array_values(array_filter($this->laeufe->letzte(2, Laufablage::SICHERN), static fn (array $l): bool => $l['beendet'] !== null))[0] ?? null;
		if ($letzter !== null && $letzter['fehler'] === ZielFehler::GESPERRT && $letzter['begonnen'] >= $start) {
			// Der Anbieter hat den Speicher gesperrt, oder der Vertrag ist zu Ende: Das steht schon in einer Benachrichtigung
			$this->melder->nichtUeberfaellig();
			return;
		}
		$seit = $this->time->getTime() - $start;
		if ($seit > self::ZU_LANGE) {
			$this->melder->ueberfaellig(intdiv($seit, 3600));
		} else {
			$this->melder->nichtUeberfaellig();
		}
	}
}
