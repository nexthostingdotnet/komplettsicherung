<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Krypto\Umschlag;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * schaeden/<id> am Ziel: welche Packs fehlen oder beschädigt sind. Im Index steht davon nichts. Wer die Ablage übernimmt oder sein Verzeichnis
 * neu aufbaut, hielte sie sonst für heil und sicherte auf sie auf.
 *
 * Es liegt immer eine da, auch wenn alles heil ist: Fehlt sie oder lässt sie sich nicht öffnen, weiß der Nächste, dass er nichts weiß, und
 * liest einmal alles („alles_lesen“). Geschrieben wird erst die neue, dann wird die alte gelöscht; es gilt die neueste. Passt die neue
 * nicht mehr hin, geht die alte trotzdem weg, denn keine Liste ist besser als eine falsche.
 */
class Schadensliste {
	private const HOECHSTENS = 33554432;
	/** Bei mehr schadhaften Packs hilft keine Liste mehr */
	private const PACKS = 100000;

	/** Diese Fassung passte nicht hin; nicht alle paar Sekunden wieder versuchen */
	private string $vergeblich = '';

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Was am Ziel steht, ins Register übernehmen. Aufrufen, bevor der Index geladen wird: Nur dann gewinnt bei jedem Block der heile Pack.
	 *
	 * @param bool $leer true = hier gibt es noch nichts, was beschädigt sein könnte
	 * @throws ZielFehler
	 */
	public function laden(bool $leer): void {
		$ablage = $this->zugang->ablage();
		$packs = null;
		$ids = $this->ids($ablage);
		if ($ids !== []) {
			$id = max($ids);
			try {
				$packs = Zeile::feld(Zeile::ausJson($ablage->oeffnen(Umschlag::SCHAEDEN, $id, $ablage->lesen(Namen::SCHAEDEN . '/' . $id, self::HOECHSTENS), 2 * self::HOECHSTENS), 4), 'packs');
			} catch (AblageFehler) {
				// Dann ist nichts bekannt
			}
		}
		if ($packs === null) {
			if (!$leer && $this->konfig->feld('schadensliste') === []) {
				$this->konfig->merken('alles_lesen', max(1, $this->zeit->getTime()));
			}
		} else {
			$schadhaft = [];
			/** @var mixed $zustand */
			foreach ($packs as $name => $zustand) {
				if (Namen::istId((string)$name) && ($zustand === Blockregister::FEHLT || $zustand === Blockregister::BESCHAEDIGT)) {
					$schadhaft[(string)$name] = $zustand;
				}
			}
			if ($schadhaft !== []) {
				$this->konfig->schadenMelden();
				$this->register->schadhaftMerken($schadhaft);
			}
		}
		if ($this->konfig->feld('schadensliste') === []) {
			$this->gilt('');
		}
	}

	/** Liegt die eigene Liste noch dort? Wenn nicht, schreibt schreiben() sie neu. @throws ZielFehler */
	public function nachsehen(): void {
		$id = Zeile::str($this->konfig->feld('schadensliste'), 'id');
		if ($id !== '' && $this->zugang->ablage()->ziel->groesse(Namen::SCHAEDEN . '/' . $id) === null) {
			$this->gilt('');
		}
	}

	/**
	 * Hat sich etwas geändert, eine neue Liste schreiben. Darf oft aufgerufen werden, aber nur, wenn dieser Server die Ablage führt. Solange er
	 * selbst noch nicht alles weiß, schreibt er nichts.
	 *
	 * @throws ZielFehler
	 */
	public function schreiben(): void {
		$stand = $this->konfig->feld('schadensliste');
		if ($stand === [] || $this->konfig->merker('alles_lesen') > 0) {
			return;
		}
		$packs = $this->register->schadhafte(self::PACKS + 1);
		ksort($packs, SORT_STRING);
		$text = json_encode(['packs' => $packs], JSON_THROW_ON_ERROR);
		$summe = hash('sha256', $text);
		if (Zeile::str($stand, 'summe') === $summe || $this->vergeblich === $summe) {
			return;
		}
		$ablage = $this->zugang->ablage();
		$alte = $this->ids($ablage);
		$id = '';
		if (count($packs) <= self::PACKS) {
			// Immer nach der bisherigen, auch in derselben Sekunde oder wenn die Uhr zurückgestellt wurde
			$id = Namen::neueIdNach($this->zeit->getTime(), $alte);
			$daten = $ablage->verschliessen(Umschlag::SCHAEDEN, $id, $text);
			try {
				$ablage->ziel->schreiben(Namen::SCHAEDEN . '/' . $id, $daten);
			} catch (ZielFehler $e) {
				if ($e->getMessage() !== ZielFehler::VOLL) {
					throw $e;
				}
				if (!$this->loeschen($ablage, $alte) || !$this->passt($ablage, $id, $daten)) {
					$this->vergeblich = $summe;
					return;
				}
				$alte = [];
			}
		}
		$this->gilt($summe, $id);
		$this->loeschen($ablage, $alte);
	}

	private function passt(Ablage $ablage, string $id, string $daten): bool {
		try {
			$ablage->ziel->schreiben(Namen::SCHAEDEN . '/' . $id, $daten);
			return true;
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return false;
		}
	}

	/**
	 * @param list<string> $ids
	 * @return bool false = hier darf oder kann gerade nichts gelöscht werden
	 */
	private function loeschen(Ablage $ablage, array $ids): bool {
		if ($this->konfig->nurAnhaengen()) {
			return false;
		}
		try {
			foreach ($ids as $id) {
				$ablage->ziel->loeschen(Namen::SCHAEDEN . '/' . $id);
			}
			return true;
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return false;
		}
	}

	/** Ab jetzt kennt dieser Server die Liste und führt sie. Leer: Die nächste schreibt er auf jeden Fall */
	private function gilt(string $summe, string $id = ''): void {
		$this->konfig->feldMerken('schadensliste', ['summe' => $summe, 'id' => $id]);
	}

	/** @return list<string> */
	private function ids(Ablage $ablage): array {
		$aus = [];
		foreach ($ablage->ziel->auflisten(Namen::SCHAEDEN) as $name => $_) {
			$id = Namen::idUnter(Namen::SCHAEDEN, $name);
			if ($id !== null) {
				$aus[] = $id;
			}
		}
		return $aus;
	}
}
