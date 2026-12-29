<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit;

use OCA\Komplettsicherung\Ablage\Serverkennung;
use OCA\Komplettsicherung\Quelle\Handort;
use OCA\Komplettsicherung\Rueckholung\Ganz\DateiHolung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Laufsperre;
use OCA\Komplettsicherung\Rueckholung\Ganz\Ordnertausch;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Tests\Echt\TestAblage;
use OCA\Komplettsicherung\Tests\Echt\TestStaende;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

/** Mit „debug“ schreibt Nextcloud auch mit @ unterdrückte Warnungen ins Protokoll. Dass es etwas noch nicht gibt, ist aber der Normalfall. */
final class KeineWarnungTest extends Kerntest {
	/** @var list<string> */
	private array $warnungen = [];

	protected function setUp(): void {
		parent::setUp();
		$this->warnungen = [];
	}

	private function hoeren(\Closure $tun): mixed {
		set_error_handler(function (int $_, string $text, string $datei, int $zeile): bool {
			$this->warnungen[] = basename($datei) . '#' . $zeile . ' ' . $text;
			return true;
		});
		try {
			return $tun();
		} finally {
			restore_error_handler();
		}
	}

	public function testServerkennungVorDemAnlegen(): void {
		$k = $this->dienst(Serverkennung::class);
		self::assertNull($this->hoeren($k->wert(...)));
		$wert = $this->hoeren($k->sicherstellen(...));
		self::assertSame($wert, $this->hoeren($k->wert(...)));
		self::assertSame([], $this->warnungen);
	}

	/** Die gemerkte Nummer ist inzwischen zu, und in der Liste steht auch die von scandir() selbst */
	public function testHandort(): void {
		$pfad = (string)realpath($this->wurzel) . '/eine.txt';
		file_put_contents($pfad, 'x');
		$halten = [];
		for ($i = 0; $i < 20; $i++) {
			$halten[] = fopen('/dev/null', 'r');
		}
		$h = fopen($pfad, 'r');
		self::assertNotFalse($h);
		self::assertTrue($this->hoeren(static fn (): bool => Handort::stimmt($pfad, fstat($h) ?: null)));
		fclose($h);
		unset($halten);
		$h = fopen($pfad, 'r');
		self::assertNotFalse($h);
		self::assertTrue($this->hoeren(static fn (): bool => Handort::stimmt($pfad, fstat($h) ?: null)));
		self::assertFalse($this->hoeren(static fn (): bool => Handort::stimmt($pfad . '-anders', fstat($h) ?: null)));
		fclose($h);
		self::assertSame([], $this->warnungen);
	}

	public function testOrdnertausch(): void {
		symlink($this->wurzel . '/nirgendwo', $this->wurzel . '/ins-leere');
		self::assertSame([false, true, true], $this->hoeren(fn (): array => [Ordnertausch::gibt($this->wurzel . '/nichts'), Ordnertausch::gibt($this->wurzel . '/ins-leere'), Ordnertausch::gibt($this->daten)]));
		self::assertSame([], $this->warnungen);
	}

	/** Aufräumen, wo nichts liegt */
	public function testNichtsZuLoeschen(): void {
		$this->hoeren(function (): void {
			$o = $this->wurzel . '/nichts';
			$p = new Protokoll($this->daten);
			$p->sperren();
			$p->entfernen('luecken.txt');
			$p->freigeben();
			Ordnertausch::loeschen($o);
			Ordnertausch::zurueck(['ziel' => $this->daten, 'neu' => $o . '-neu', 'vorher' => $o . '-vorher', 'namen_alt' => [], 'namen_neu' => []]);
			(new Laufsperre())->nehmen($this->wurzel, 'gibtesnicht');
			$this->dienst(Serverkennung::class)->uebergeben($this->wurzel . '/neu', 'gibtesnicht', false);
		});
		self::assertSame([], $this->warnungen);
	}

	public function testDateiHolung(): void {
		$ablage = new TestAblage($this->wurzel . '/ablage');
		$b = $ablage->ablegen('d', 'Hallo');
		$baum = $ablage->ablegen('b', json_encode([['name' => base64_encode('a.txt'), 'art' => 'datei', 'groesse' => 5, 'mtime' => 1000, 'rechte' => 0644, 'bloecke' => [$b], 'baum' => null]], JSON_THROW_ON_ERROR));
		$holen = new DateiHolung($ablage, new TestStaende($this->wurzel . '/ablage', $ablage), static fn (): never => self::fail('Lücke'), static function (): void {
		});
		// Ein Verweis ins Leere, wo die Datei hin soll, wird ersetzt und nicht verfolgt
		mkdir($this->wurzel . '/ziel');
		symlink($this->wurzel . '/nirgendwo', $this->wurzel . '/ziel/a.txt');
		foreach (['ziel', 'ziel', 'neu'] as $ziel) {
			$this->hoeren(fn () => $holen->holen($baum, $this->wurzel . '/' . $ziel, 'data', static fn (): bool => true));
			self::assertSame('Hallo', file_get_contents($this->wurzel . '/' . $ziel . '/a.txt'));
			self::assertFalse(is_link($this->wurzel . '/' . $ziel . '/a.txt'));
		}
		self::assertFileDoesNotExist($this->wurzel . '/nirgendwo');
		self::assertSame([], $this->warnungen);
	}
}
