<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\Konfig;
use OCP\IDBConnection;

/**
 * Am Ziel fehlt etwas oder ist kaputt. Das muss festgehalten sein, bevor das Verzeichnis den Pack als schadhaft führt: Wer ihn danach noch
 * einmal prüft, findet nichts Neues mehr. Bräche es dazwischen ab, wüsste niemand von dem Schaden.
 *
 * Gemeldet heißt: Die nächste Sicherung liest alle Dateien neu und ersetzt, was sich ersetzen lässt. Alle Stände werden wieder ganz
 * durchgegangen (neue Epoche), sonst gälten schon markierte Verzeichnisse weiter als heil. Und bis feststeht, welche Stände es trifft,
 * wird nichts gelöscht.
 */
class Schaden {
	public function __construct(
		private Blockregister $register,
		private Konfig $konfig,
		private IDBConnection $db,
	) {
	}

	/** @param Blockregister::FEHLT|Blockregister::BESCHAEDIGT $zustand */
	public function amPack(string $name, int $zustand): void {
		$this->db->beginTransaction();
		try {
			$this->melden();
			$this->register->packZustand($name, $zustand);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->konfig->auffrischen();
			throw $e;
		}
	}

	/**
	 * Beim Lesen eines Blocks aufgefallen. Der Pack, in dem er liegen soll, gilt ab jetzt als schadhaft, sonst hielte die nächste Sicherung
	 * den Block für vorhanden und ersetzte ihn nicht. War das schon bekannt, ändert sich nichts.
	 */
	public function beimLesen(AblageFehler $e): void {
		if (!in_array($e->getMessage(), [AblageFehler::BLOCK_FEHLT, AblageFehler::BESCHAEDIGT], true)) {
			return;
		}
		$pack = Namen::packId($e->stelle()) ?? (Namen::istId($e->stelle()) ? $this->register->finden($e->stelle())['pack'] ?? null : null);
		if ($pack !== null && $this->register->packLage($pack)['zustand'] === Blockregister::OK) {
			$this->amPack($pack, self::zustand($e));
		}
	}

	/** Etwas stimmt nicht, aber es lässt sich keinem Pack zuordnen */
	public function melden(): void {
		$this->konfig->merken('voll_noetig', 1);
		$this->konfig->schadenMelden();
		$this->konfig->neueEpoche();
	}

	/** @return Blockregister::FEHLT|Blockregister::BESCHAEDIGT */
	public static function zustand(AblageFehler $e): int {
		return $e->getMessage() === AblageFehler::BLOCK_FEHLT ? Blockregister::FEHLT : Blockregister::BESCHAEDIGT;
	}
}
