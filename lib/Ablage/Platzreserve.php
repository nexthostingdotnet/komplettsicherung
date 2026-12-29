<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Freigehaltener Platz zum Umpacken: ein paar Dateien ohne Inhalt von Wert, zusammen ein Vierzigstel der Ablage. Ohne sie stünde eine volle Ablage
 * für immer still, obwohl vieles darin keiner mehr braucht, denn neu schreiben kommt vor dem Löschen, und wo nichts mehr hinpasst, geht auch das nicht.
 *
 * Ist das Ziel voll, bekommt die Sicherung ein Drittel davon und alles, was sonst frei wird. Der Rest dient nach ihr dem Umpacken, auch wenn es ihr
 * nicht reichte: Dann fehlt sie an diesem Tag, und am nächsten ist mehr frei. Gibt es nichts umzupacken, bekommt sie alles.
 */
class Platzreserve {
	private const TEIL = 40;
	private const HOECHSTENS = 268435456;
	/** Größe einer der Dateien, es sind mindestens drei */
	private const STUECK_MINDESTENS = 1048576;
	private const STUECK_HOECHSTENS = 16777216;
	/** Bei kleineren Ablagen fiele sie ins Gewicht */
	private const AB = 134217728;
	/** Sagt das Ziel, wie viel frei ist, muss danach mindestens so viel übrig bleiben. Vielleicht liegt es auf derselben Festplatte wie die Nextcloud */
	private const ABSTAND = 268435456;

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Konfig $konfig,
	) {
	}

	/**
	 * Nach einer Sicherung, die ohne Weiteres hinpasste. Ist die Ablage kleiner geworden und braucht keine mehr, geht sie weg
	 *
	 * @return bool false = es fehlt schon an Platz dafür
	 * @throws ZielFehler
	 */
	public function auffuellen(): bool {
		if ($this->konfig->nurAnhaengen()) {
			return true;
		}
		$soll = $this->soll();
		if ($soll === 0) {
			$this->freigeben();
			return true;
		}
		$da = $this->da();
		if (count($da) >= $soll) {
			return true;
		}
		$platz = $this->zugang->ablage()->ziel->platz();
		if ($platz['belegt'] !== null && $platz['gesamt'] !== null && $soll * $this->stueck() + self::ABSTAND > $platz['gesamt'] - $platz['belegt']) {
			return false;
		}
		return $this->auf($soll, $da);
	}

	/**
	 * Am vollen Ziel: der Sicherung ihren Teil geben
	 *
	 * @param bool $nachlegen den anderen auffüllen, denn eben wurde etwas frei
	 * @return array{frei: int, bleibt: bool} Bytes, die dadurch frei wurden (negativ: belegt), und ob danach noch etwas davon da ist
	 * @throws ZielFehler
	 */
	public function teilen(bool $nachlegen): array {
		$da = $this->da();
		$vorher = array_sum($da);
		$soll = intdiv(2 * $this->soll(), 3);
		while (count($da) > $soll && $this->loeschen((string)array_key_last($da))) {
			array_pop($da);
		}
		if ($nachlegen && count($da) < $soll) {
			$this->auf($soll, $da);
			$da = $this->da();
		}
		return ['frei' => $vorher - array_sum($da), 'bleibt' => $da !== []];
	}

	/**
	 * Alles, zum Umpacken
	 *
	 * @return int so viele Bytes sind jetzt frei
	 * @throws ZielFehler
	 */
	public function freigeben(): int {
		$frei = 0;
		foreach ($this->da() as $name => $groesse) {
			$frei += $this->loeschen($name) ? $groesse : 0;
		}
		return $frei;
	}

	private function soll(): int {
		$bytes = $this->register->summe()['bytes'];
		return $bytes < self::AB ? 0 : max(3, intdiv(min(self::HOECHSTENS, intdiv($bytes, self::TEIL)), $this->stueck()));
	}

	/** @return int<1, max> */
	private function stueck(): int {
		return max(self::STUECK_MINDESTENS, min(self::STUECK_HOECHSTENS, intdiv($this->register->summe()['bytes'], 3 * self::TEIL)));
	}

	/** @return array<string, int> Name => Größe */
	private function da(): array {
		$aus = [];
		foreach ($this->zugang->ablage()->ziel->auflisten(Namen::RESERVE) as $name => $groesse) {
			if (Namen::idUnter(Namen::RESERVE, $name) !== null) {
				$aus[$name] = $groesse;
			}
		}
		return $aus;
	}

	/** @param array<string, int> $da */
	private function auf(int $soll, array $da): bool {
		for ($n = count($da); $n < $soll; $n++) {
			try {
				// Zufall: Nullen drückte manches Ziel zusammen, dann wäre nichts freigehalten
				$this->zugang->ablage()->ziel->schreiben(Namen::RESERVE . '/' . Namen::neueId(), random_bytes($this->stueck()));
			} catch (ZielFehler $e) {
				if ($e->getMessage() !== ZielFehler::VOLL) {
					throw $e;
				}
				return false;
			}
		}
		return true;
	}

	private function loeschen(string $name): bool {
		try {
			$this->zugang->ablage()->ziel->loeschen($name);
			return true;
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return false;
		}
	}
}
