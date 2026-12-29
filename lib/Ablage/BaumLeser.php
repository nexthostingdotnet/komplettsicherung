<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Liest Verzeichnisse eines Stands.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
class BaumLeser {
	/** Teile eines Verzeichnisses: 60.000 zu je 128 KiB sind weit mehr als jedes echte Verzeichnis */
	private const TEILE_HOECHSTENS = 60000;

	public function __construct(
		private BlockQuelle $quelle,
	) {
	}

	/**
	 * Einträge eines Verzeichnisses in Reihenfolge der Namen (Bytes). „bloecke“ ist immer vollständig, auch bei sehr großen
	 * Dateien (rund 100 Byte Speicher je 4 MiB Datei).
	 *
	 * @psalm-api
	 * @return \Generator<int, Eintrag>
	 * @throws AblageFehler|ZielFehler
	 */
	public function eintraege(string $baumId): \Generator {
		foreach ($this->roh($baumId) as $e) {
			if ($e['listen'] !== []) {
				$e['bloecke'] = iterator_to_array($this->dateiBloecke($e), false);
			}
			yield $e;
		}
	}

	/**
	 * Wie eintraege(), aber Listenblöcke großer Dateien bleiben ungelesen in „listen“ stehen.
	 *
	 * @return \Generator<int, Eintrag>
	 * @throws AblageFehler|ZielFehler
	 */
	public function roh(string $baumId): \Generator {
		$letzter = null;
		foreach ($this->teile($baumId) as $teil => $block) {
			foreach ($this->teilEintraege($block, $teil) as $e) {
				if ($letzter !== null && strcmp($e['name'], $letzter) <= 0) {
					throw new AblageFehler(AblageFehler::BESCHAEDIGT, $teil);
				}
				$letzter = $e['name'];
				yield $e;
			}
		}
	}

	/**
	 * Die Teilblöcke eines Verzeichnisses.
	 *
	 * @return \Generator<string, string> Block-ID => Inhalt
	 */
	private function teile(string $baumId): \Generator {
		$k = $this->oeffnen($baumId);
		if ($k['block'] !== null) {
			yield $baumId => $k['block'];
			return;
		}
		foreach ($k['teile'] as $id) {
			yield $id => $this->quelle->holen('b', $id);
		}
	}

	/**
	 * Kleines Verzeichnis: der Block selbst. Großes: die IDs seiner Teile.
	 *
	 * @return array{block: ?string, teile: list<string>}
	 */
	public function oeffnen(string $baumId): array {
		$block = $this->quelle->holen('b', $baumId);
		$z = Baumformat::zerlegen($block, 'baum', $baumId);
		if ($z['teile'] === 0) {
			return ['block' => $block, 'teile' => []];
		}
		$ids = [];
		foreach ($z['zeilen'] as $id) {
			if (!Namen::istId($id) || count($ids) >= self::TEILE_HOECHSTENS) {
				throw new AblageFehler(AblageFehler::BESCHAEDIGT, $baumId);
			}
			$ids[] = $id;
		}
		if (count($ids) !== $z['teile']) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $baumId);
		}
		return ['block' => null, 'teile' => $ids];
	}

	public function teilLesen(string $id): string {
		return $this->quelle->holen('b', $id);
	}

	/** @return \Generator<int, Eintrag> */
	public function teilEintraege(string $block, string $teil): \Generator {
		$z = Baumformat::zerlegen($block, 'baum', $teil);
		if ($z['teile'] !== 0) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $teil);
		}
		foreach ($z['zeilen'] as $zeile) {
			yield Baumformat::lesen($zeile, $teil);
		}
	}

	/**
	 * Block-IDs einer Datei, ohne alle auf einmal im Speicher zu halten.
	 *
	 * @param Eintrag $e
	 * @return \Generator<int, string>
	 */
	public function dateiBloecke(array $e): \Generator {
		if ($e['listen'] === []) {
			yield from $e['bloecke'];
			return;
		}
		if (count($e['listen']) > Baumformat::LISTEN_HOECHSTENS) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $e['listen'][0]);
		}
		foreach ($e['listen'] as $liste) {
			yield from $this->listenBloecke($liste);
		}
	}

	/** @return \Generator<int, string> */
	public function listenBloecke(string $liste): \Generator {
		foreach (Baumformat::zerlegen($this->quelle->holen('b', $liste), 'liste', $liste)['zeilen'] as $id) {
			if (!Namen::istId($id)) {
				throw new AblageFehler(AblageFehler::BESCHAEDIGT, $liste);
			}
			yield $id;
		}
	}

	/**
	 * Einen Eintrag über seinen Pfad finden.
	 *
	 * @param list<string> $teile Namen von oben nach unten
	 * @return Eintrag|null
	 */
	public function finden(string $baumId, array $teile): ?array {
		$gefunden = null;
		foreach ($teile as $i => $name) {
			if ($i > 0) {
				if ($gefunden === null || $gefunden['baum'] === null) {
					return null;
				}
				$baumId = $gefunden['baum'];
			}
			$gefunden = null;
			foreach ($this->roh($baumId) as $e) {
				$v = strcmp($e['name'], $name);
				if ($v === 0) {
					$gefunden = $e;
				}
				if ($v >= 0) {
					break;
				}
			}
			if ($gefunden === null) {
				return null;
			}
		}
		return $gefunden;
	}
}
