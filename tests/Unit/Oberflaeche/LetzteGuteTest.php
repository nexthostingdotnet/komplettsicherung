<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Oberflaeche;

use OCA\Komplettsicherung\Ablage\Schaden;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

/** „Letzte vollständige Sicherung“ nennt keine, von der bekannt ist, dass ihr etwas fehlt. */
final class LetzteGuteTest extends Kerntest {
	/** @var list<array{stand: string, zeit: int}> */
	private array $staende = [];

	protected function setUp(): void {
		parent::setUp();
		$this->einrichten();
		for ($i = 0; $i < 3; $i++) {
			$this->datei("alice/files/$i.txt", "Tag $i");
			$this->jetzt += 86400;
			$this->neuerProzess();
			$stand = $this->sichere()['stand'];
			$this->staende[] = ['stand' => $stand, 'zeit' => $this->dienst(Konfig::class)->merker('letzte_gute')];
		}
	}

	private function gezeigt(): int {
		$this->neuerProzess();
		return $this->dienst(Laufdienst::class)->uebersicht()['letzte_gute'];
	}

	/** @param list<int> $welche */
	private function beschaedigt(array $welche): void {
		$this->dienst(Konfig::class)->beschaedigteStaendeMerken(array_map(fn (int $i): string => $this->staende[$i]['stand'], $welche));
	}

	public function testBeschaedigteZaehltNicht(): void {
		self::assertSame($this->staende[2]['zeit'], $this->gezeigt());
		$this->beschaedigt([2]);
		self::assertEqualsWithDelta($this->staende[1]['zeit'], $this->gezeigt(), 60);
		$this->beschaedigt([1, 2]);
		self::assertEqualsWithDelta($this->staende[0]['zeit'], $this->gezeigt(), 60);
		$this->beschaedigt([0]);
		self::assertSame($this->staende[2]['zeit'], $this->gezeigt());
		$this->beschaedigt([0, 1, 2]);
		self::assertSame(0, $this->gezeigt(), 'keine mehr übrig');
	}

	/** Etwas fehlt, aber noch weiß niemand, wem: Das ist kein bekannter Schaden, dafür gibt es einen eigenen Hinweis. Einzeln nachgesehen zählt. */
	public function testUngeklaertUndEinzelnNachgesehen(): void {
		$this->dienst(Schaden::class)->melden();
		self::assertSame($this->staende[2]['zeit'], $this->gezeigt());
		$this->dienst(Konfig::class)->standBeschaedigtMerken($this->staende[2]['stand'], true);
		self::assertEqualsWithDelta($this->staende[1]['zeit'], $this->gezeigt(), 60);
	}

	/** Gelöschte Stände und solche mit Lücken sind kein Ersatz */
	public function testNurVorhandeneUndVollstaendige(): void {
		$this->dienst(Laufablage::class)->standWeg([$this->staende[1]['stand']]);
		$this->beschaedigt([2]);
		self::assertEqualsWithDelta($this->staende[0]['zeit'], $this->gezeigt(), 60);
		$this->pdo->exec("UPDATE ks_lauf SET ergebnis = REPLACE(ergebnis, '\"vollstaendig\":true', '\"vollstaendig\":false') WHERE stand_name = '" . $this->staende[0]['stand'] . "'");
		self::assertSame(0, $this->gezeigt());
	}

	/** Für die Warnung „zu lange nicht gesichert“ zählt weiter, wann der letzte Lauf war */
	public function testMerkerDerWacheBleibt(): void {
		$this->beschaedigt([0, 1, 2]);
		$this->gezeigt();
		self::assertSame($this->staende[2]['zeit'], $this->dienst(Konfig::class)->merker('letzte_gute'));
	}

	/** Ohne Verlauf bleibt nur der Merker */
	public function testOhneVerlauf(): void {
		$this->dienst(Laufablage::class)->leeren();
		self::assertSame($this->staende[2]['zeit'], $this->gezeigt());
	}
}
