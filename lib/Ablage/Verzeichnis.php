<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Baut das Blockregister auf diesem Server aus dem Ziel auf, etwa nach dem Verbinden auf einem neuen Server. */
class Verzeichnis {
	public function __construct(
		private AblageZugang $zugang,
		private Index $index,
		private Blockregister $register,
	) {
	}

	/**
	 * Index vom Ziel laden. Sind Index-Dateien beschädigt, werden die Verzeichnisse in den Packs selbst gelesen. Mehrmals aufrufen, bis
	 * true kommt; schon Geladenes wird übersprungen. Von selbst geschieht dasselbe beim ersten Block, den das Register nicht kennt.
	 *
	 * @psalm-api Oberfläche, nach dem Verbinden
	 * @throws ZielFehler
	 */
	public function laden(Zeitbudget $budget): bool {
		$r = $this->index->abgleichen($budget, false);
		if (!$r['fertig']) {
			return false;
		}
		return $r['unlesbar'] === 0 || $this->ausPacks($budget);
	}

	/** Alle Packs auflisten und bei unbekannten das Verzeichnis im Pack lesen */
	public function ausPacks(Zeitbudget $budget): bool {
		$teil = [];
		foreach ($this->zugang->ablage()->ziel->auflisten(Namen::PACKS) as $name => $groesse) {
			$id = Namen::packId($name);
			if ($id !== null) {
				$teil[$id] = $groesse;
			}
			if (count($teil) >= 500) {
				if (!$this->eintragen($teil, $budget)) {
					return false;
				}
				$teil = [];
			}
		}
		return $this->eintragen($teil, $budget);
	}

	/** @param array<string, int> $teil */
	private function eintragen(array $teil, Zeitbudget $budget): bool {
		foreach ($this->register->unbekannte($teil) as $id => $groesse) {
			try {
				$this->register->packEintragen($id, $groesse, null, PackDatei::verzeichnisLesen($this->zugang->ablage(), $id, $groesse), false);
			} catch (AblageFehler) {
				// nicht von uns oder beschädigt
			}
			if ($budget->abgelaufen()) {
				return false;
			}
		}
		return true;
	}
}
