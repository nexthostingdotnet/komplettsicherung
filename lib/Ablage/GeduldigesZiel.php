<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Ziel\RaeumtReste;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Speicherziel mit Wiederholungen. Alles in der Ablage läuft hierüber. */
final class GeduldigesZiel implements Speicherziel, RaeumtReste {
	/**
	 * So viele Namen nimmt eine Auflistung höchstens an. Alle liegen weit über dem, was entstehen kann (Stände: stündlich über ein Jahr);
	 * ein Ziel, das ohne Ende Namen liefert, soll den Speicher nicht füllen.
	 */
	private const NAMEN = [Namen::STAENDE => 10000, Namen::INDEX => 100000, Namen::LOESCHEN => 100000, Namen::SCHAEDEN => 100000];
	private const NAMEN_SONST = 20000000;

	public function __construct(
		private Speicherziel $ziel,
		private Wiederholer $wiederholer,
	) {
	}

	#[\Override]
	public function schreiben(string $name, string $inhalt): void {
		try {
			$this->wiederholer->mit(fn () => $this->ziel->schreiben($name, $inhalt));
		} catch (ZielFehler $e) {
			// Lehnt das Ziel nur das Überschreiben ab (Papierkorb voll) und liegt genau dieser Inhalt schon dort, etwa weil die Antwort
			// auf den ersten Versuch verloren ging, ist alles gut
			if ($e->getMessage() !== ZielFehler::VOLL || $this->groesse($name) !== strlen($inhalt) || $this->lesenTeil($name, 0, strlen($inhalt)) !== $inhalt) {
				throw $e;
			}
		}
	}

	#[\Override]
	public function lesen(string $name): string {
		return $this->wiederholer->mit(fn (): string => $this->ziel->lesen($name));
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		return $this->wiederholer->mit(function () use ($name, $ab, $laenge): string {
			$t = $this->ziel->lesenTeil($name, $ab, $laenge);
			if (strlen($t) !== $laenge) {
				throw new ZielFehler(ZielFehler::SERVER);
			}
			return $t;
		});
	}

	#[\Override]
	public function groesse(string $name): ?int {
		return $this->wiederholer->mit(fn (): ?int => $this->ziel->groesse($name));
	}

	/** Bricht die Auflistung ab, beginnt sie von vorn: Namen können dann doppelt kommen, fehlen aber nie. */
	#[\Override]
	public function auflisten(string $ordner): \Generator {
		$hoechstens = self::NAMEN[$ordner] ?? self::NAMEN_SONST;
		for ($versuch = 1; ; $versuch++) {
			$zahl = 0;
			try {
				foreach ($this->ziel->auflisten($ordner) as $name => $groesse) {
					if (++$zahl > $hoechstens) {
						throw new ZielFehler(ZielFehler::SERVER, 'Too many files');
					}
					yield $name => $groesse;
				}
				return;
			} catch (ZielFehler $e) {
				if ($zahl > $hoechstens) {
					// Beim nächsten Versuch wären es nicht weniger
					throw $e;
				}
				$this->wiederholer->warten($e, $versuch);
			}
		}
	}

	#[\Override]
	public function loeschen(string $name): void {
		$this->wiederholer->mit(fn () => $this->ziel->loeschen($name));
	}

	#[\Override]
	public function resteLoeschen(int $aelterAlsSekunden = 86400): int {
		return $this->ziel instanceof RaeumtReste ? $this->ziel->resteLoeschen($aelterAlsSekunden) : 0;
	}

	#[\Override]
	public function platz(): array {
		return $this->wiederholer->mit(fn (): array => $this->ziel->platz());
	}

	#[\Override]
	public function schliessen(): void {
		$this->ziel->schliessen();
	}
}
