<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Lauf;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\BackgroundJob\SicherungJob;
use OCA\Komplettsicherung\BackgroundJob\WachJob;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Mehrere Tage ohne Sicherung: Der Zeitplan versucht es jeden Tag wieder, und der Admin erfährt davon. */
final class AusfallTest extends Kerntest {
	/** Alle fünf Minuten Cron, mit beiden Jobs */
	private function stunden(int $stunden, \Closure $davor): void {
		for ($i = 0; $i < $stunden * 12; $i++) {
			$this->jetzt += 300;
			$this->neuerProzess();
			$davor();
			foreach ([WachJob::class, SicherungJob::class] as $job) {
				(new \ReflectionMethod($job, 'run'))->invoke($this->dienst($job), null);
			}
		}
	}

	private function gemeldet(string $was): bool {
		return isset($this->einstellungen['komplettsicherung/gemeldet'][$was]);
	}

	/** @return list<array<string, mixed>> neueste zuerst */
	private function laeufe(): array {
		return $this->dienst(Laufablage::class)->letzte(20);
	}

	private function mitZeitplan(): void {
		$this->einrichten();
		$this->jetzt = (int)strtotime('2026-03-10 12:00 UTC');
		$this->einstellungen['komplettsicherung/zeitplan_an'] = true;
		$this->einstellungen['komplettsicherung/zeitplan_seit'] = $this->jetzt;
		$this->einstellungen['core/backgroundjobs_mode'] = 'cron';
	}

	public function testAblageTagelangBelegt(): void {
		$this->mitZeitplan();
		$belegt = function (): void {
			$this->ziel->dateien[Namen::SPERRE] = json_encode(['marke' => str_repeat('ab', 16), 'zeit' => $this->jetzt]);
		};
		$this->stunden(24, $belegt);
		$l = $this->laeufe();
		self::assertCount(1, $l);
		self::assertSame(['fehler', AblageFehler::BELEGT, 9], [$l[0]['zustand'], $l[0]['fehler'], $l[0]['versuche'] + 1]);
		self::assertFalse($this->gemeldet(Melder::GESCHEITERT));
		$this->stunden(24, $belegt);
		self::assertCount(2, $this->laeufe());
		self::assertTrue($this->gemeldet(Melder::GESCHEITERT));
		self::assertFalse($this->gemeldet(Melder::UEBERFAELLIG));
		$this->stunden(1, $belegt);
		self::assertTrue($this->gemeldet(Melder::UEBERFAELLIG));
		unset($this->ziel->dateien[Namen::SPERRE]);
		$this->stunden(24, static fn () => null);
		self::assertSame(['fertig', 'fehler', 'fehler'], array_column($this->laeufe(), 'zustand'));
		self::assertFalse($this->gemeldet(Melder::GESCHEITERT) || $this->gemeldet(Melder::UEBERFAELLIG));
	}

	/** Bei Nexthosting verliert der alte Server den Zugang schon im Shop: Er sagt, warum, statt „fehlende Rechte“. */
	public function testImShopUebergegangen(): void {
		$this->mitZeitplan();
		$this->stunden(24, static fn () => null);
		$this->ersetzt = true;
		$kaputt = function (): void {
			$this->ziel->fehler = ZielFehler::RECHTE;
			$this->ziel->fehlerZahl = 1000;
		};
		$this->stunden(24 * 4, $kaputt);
		$l = $this->laeufe();
		self::assertSame(['fehler', AblageFehler::ANDERER_SERVER], [$l[0]['zustand'], $l[0]['fehler']]);
		self::assertTrue($this->gemeldet(Melder::ANDERER_SERVER));
		self::assertFalse($this->gemeldet(Melder::GESCHEITERT) || $this->gemeldet(Melder::UEBERFAELLIG));
		self::assertSame(['name' => '', 'getrennt' => true], $this->dienst(Laufdienst::class)->anderer());
		// Wieder verbunden: Es geht von selbst weiter
		$this->ersetzt = false;
		$this->ziel->fehlerZahl = 0;
		$this->stunden(24, static fn () => null);
		self::assertSame('fertig', $this->laeufe()[0]['zustand']);
		self::assertFalse($this->gemeldet(Melder::ANDERER_SERVER));
	}
}
