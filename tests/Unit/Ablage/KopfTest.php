<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

/** Eine alte, echte kopf.json am Ziel: Ersetzte Schlüssel dürfen dadurch nicht wieder gelten. */
final class KopfTest extends Kerntest {
	/** Öffnet das Geheimnis die Ablage auf einem anderen Server? */
	private function oeffnet(string $geheim, bool $passwort = false): bool {
		$merk = $this->einstellungen;
		$this->einstellungen = [];
		$this->neuerProzess();
		try {
			$this->dienst(AblageDienst::class)->verbinden($geheim, $passwort);
			return true;
		} catch (AblageFehler $e) {
			self::assertSame(AblageFehler::SCHLUESSEL, $e->getMessage());
			return false;
		} finally {
			$this->einstellungen = $merk;
			$this->neuerProzess();
		}
	}

	private function gemeldet(): bool {
		return isset($this->einstellungen['komplettsicherung/gemeldet'][Melder::KOPF_ALT]);
	}

	public function testAlteFassungWirdErsetztUndGemeldet(): void {
		$alt = $this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		$d = $this->dienst(AblageDienst::class);
		$d->passwortSetzen('altes Passwort 123');
		$this->sichere();
		$alterKopf = $this->ziel->dateien[Namen::KOPF];
		$neu = $d->notfallNeu();
		$d->passwortSetzen(null);
		unset($this->einstellungen['komplettsicherung/notfall_frage']);
		$guterKopf = $this->ziel->dateien[Namen::KOPF];
		self::assertFalse($this->oeffnet($alt));

		$this->ziel->dateien[Namen::KOPF] = $alterKopf;
		$this->jetzt += 86400;
		$this->neuerProzess();
		self::assertFalse($this->gemeldet());
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		self::assertSame($guterKopf, $this->ziel->dateien[Namen::KOPF]);
		self::assertTrue($this->gemeldet());
		self::assertFalse($this->oeffnet($alt));
		self::assertFalse($this->oeffnet('altes Passwort 123', true));
		self::assertTrue($this->oeffnet($neu));
	}

	public function testVorDerErstenSicherungUndBeimSchluesselwechsel(): void {
		$this->einrichten();
		$alterKopf = $this->ziel->dateien[Namen::KOPF];
		$d = $this->dienst(AblageDienst::class);
		$d->notfallNeu();
		$this->ziel->dateien[Namen::KOPF] = $alterKopf;
		$neu = $d->notfallNeu();
		self::assertTrue($this->gemeldet());
		self::assertTrue($this->oeffnet($neu));
		self::assertSame('gut', $this->dienst(AblageDienst::class)->kopfPruefen());
	}

	public function testNeuereFassungVonAndererStelleGilt(): void {
		$alt = $this->einrichten();
		$hier = $this->einstellungen;
		$this->neuerProzess();
		$neu = $this->dienst(AblageDienst::class)->notfallNeu();
		$dort = $this->ziel->dateien[Namen::KOPF];
		$this->einstellungen = $hier;
		$this->neuerProzess();
		self::assertSame('gut', $this->dienst(AblageDienst::class)->kopfPruefen());
		self::assertFalse($this->gemeldet());
		self::assertSame($dort, $this->einstellungen['komplettsicherung/kopf']);
		self::assertFalse($this->oeffnet($alt));
		self::assertTrue($this->oeffnet($neu));
	}

	/** Am Besitzer lässt sich nichts ändern, ohne den Hauptschlüssel zu haben: Eine veränderte Datei gilt nicht und wird ersetzt. */
	public function testVeraenderterBesitzer(): void {
		$this->einrichten();
		$this->sichere();
		$gut = $this->ziel->dateien[Namen::KOPF];
		$d = json_decode($gut, true);
		foreach ([['besitzer' => str_repeat('a', 32)], ['besitzer' => ''], ['besitzer' => str_repeat('a', 32), 'nummer' => 900], ['angaben' => 'AAAA']] as $anders) {
			$this->ziel->dateien[Namen::KOPF] = json_encode($anders + $d);
			self::assertSame('erneuert', $this->dienst(AblageDienst::class)->kopfPruefen());
			self::assertSame($gut, $this->ziel->dateien[Namen::KOPF]);
		}
		self::assertSame(gethostname(), $this->dienst(AblageDienst::class)->besitzer()['name'] ?? null);
	}

	public function testSchluesselwechselBehaeltDenBesitzer(): void {
		$this->einrichten();
		$d = $this->dienst(AblageDienst::class);
		$vorher = $d->besitzer();
		$d->notfallNeu();
		$d->passwortSetzen('ein gutes Passwort 5');
		self::assertSame($vorher, $d->besitzer());
		self::assertTrue($vorher['hier'] ?? false);
	}

	/** Zwei Server wechseln gleichzeitig: Danach sind sich beide einig, statt sich täglich zu überschreiben. */
	public function testGleicheNummer(): void {
		$this->einrichten();
		$b = $this->einstellungen;
		$anfang = $this->ziel->dateien[Namen::KOPF];
		$this->neuerProzess();
		$this->dienst(AblageDienst::class)->notfallNeu();
		$a = $this->einstellungen;
		$this->ziel->dateien[Namen::KOPF] = $anfang;
		$this->einstellungen = $b;
		$this->neuerProzess();
		$vonB = $this->dienst(AblageDienst::class)->notfallNeu();
		$b = $this->einstellungen;

		$this->einstellungen = $a;
		$this->neuerProzess();
		$this->datei('alice/files/a.txt', 'a');
		self::assertSame('erneuert', $this->dienst(AblageDienst::class)->kopfPruefen());
		$fassung = $this->ziel->dateien[Namen::KOPF];
		$this->einstellungen = $b;
		$this->neuerProzess();
		self::assertSame('gut', $this->dienst(AblageDienst::class)->kopfPruefen());
		self::assertSame($fassung, $this->ziel->dateien[Namen::KOPF]);
		self::assertFalse($this->oeffnet($vonB));
	}

	public function testNeuVerbindenMitAlterFassung(): void {
		$alt = $this->einrichten();
		$alterKopf = $this->ziel->dateien[Namen::KOPF];
		$d = $this->dienst(AblageDienst::class);
		$d->notfallNeu();
		$d->vergessen();
		$this->ziel->dateien[Namen::KOPF] = $alterKopf;
		$this->neuerProzess();
		$this->dienst(AblageDienst::class)->verbinden($alt);
		self::assertTrue($this->dienst(AblageDienst::class)->eingerichtet());
		self::assertTrue($this->gemeldet());
	}
}
