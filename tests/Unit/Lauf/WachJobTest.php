<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Lauf;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\BackgroundJob\WachJob;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Wann „zu lange keine Sicherung“ gemeldet wird */
final class WachJobTest extends Kerntest {
	/** @var list<int|null> Stunden je Durchgang, null = nichts zu melden */
	private array $gemeldet = [];

	private function wache(): ?int {
		$m = $this->createStub(Melder::class);
		$m->method('ueberfaellig')->willReturnCallback(function (int $stunden): void {
			$this->gemeldet[] = $stunden;
		});
		$m->method('nichtUeberfaellig')->willReturnCallback(function (): void {
			$this->gemeldet[] = null;
		});
		$this->setzen(Melder::class, $m);
		$this->gemeldet = [];
		(new \ReflectionMethod(WachJob::class, 'run'))->invoke($this->dienst(WachJob::class), null);
		self::assertCount(1, $this->gemeldet);
		return $this->gemeldet[0];
	}

	public function testFristBeginntMitDemZeitplanUndNachEinemWechselNeu(): void {
		$this->einrichten();
		$this->dienst(Konfig::class)->setzen(['zeitplan_an' => true], $this->jetzt);
		self::assertNull($this->wache());
		$this->jetzt += 3 * 86400;
		self::assertSame(72, $this->wache());

		// Neue Ablage: Die Merker sind weg, der Zeitplan läuft weiter
		$this->dienst(Konfig::class)->merkerLoeschen();
		$this->neuerProzess();
		self::assertTrue($this->dienst(Laufdienst::class)->faellig());
		self::assertNull($this->wache());
		self::assertTrue($this->dienst(Laufdienst::class)->faellig(), 'die erste Sicherung im neuen Speicher wartet nicht bis morgen');
		$this->sichere();
		$this->dienst(Konfig::class)->merkerLoeschen();
		$this->einstellungen['komplettsicherung/notfall_frage'] = 'noch nicht bestätigt';
		$this->neuerProzess();
		self::assertNull($this->wache());
		$this->jetzt += 49 * 3600;
		$this->neuerProzess();
		self::assertSame(49, $this->wache());
	}

	/** Gesperrt oder Vertrag zu Ende: Das steht schon in einer Benachrichtigung, „überfällig“ sagte dasselbe noch einmal */
	public function testGesperrtIstNichtAuchNochUeberfaellig(): void {
		$this->einrichten();
		$this->dienst(Konfig::class)->setzen(['zeitplan_an' => true], $this->jetzt);
		$this->sichere();
		$gescheitert = function (string $fehler): ?int {
			$this->jetzt += 3 * 86400;
			$this->neuerProzess();
			[$this->ziel->fehler, $this->ziel->fehlerZahl] = [$fehler, PHP_INT_MAX];
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			self::assertSame($fehler, $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null);
			$this->ziel->fehlerZahl = 0;
			$this->neuerProzess();
			return $this->wache();
		};
		self::assertNull($gescheitert(ZielFehler::GESPERRT));
		self::assertNotNull($gescheitert(ZielFehler::RECHTE), 'eine andere Ursache');
		self::assertNull($gescheitert(ZielFehler::GESPERRT));
		$this->sichere();
		self::assertNull($this->wache());
		$this->jetzt += 3 * 86400;
		$this->neuerProzess();
		self::assertSame(72, $this->wache(), 'wieder frei, und es läuft trotzdem nichts');
	}

	public function testOhneSpeicherOderZeitplanStill(): void {
		$this->dienst(Konfig::class)->setzen(['zeitplan_an' => true], $this->jetzt);
		$this->jetzt += 9 * 86400;
		self::assertNull($this->wache(), 'getrennt');
		$this->einrichten();
		$this->dienst(Konfig::class)->setzen(['zeitplan_an' => false], $this->jetzt);
		self::assertNull($this->wache(), 'abgeschaltet');
		self::assertTrue($this->dienst(AblageDienst::class)->eingerichtet());
	}
}
