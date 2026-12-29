<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigDatei;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Rueckholung\Ganz\Rettung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Tests\Ordner;
use PHPUnit\Framework\TestCase;

/** Abgebrochen, und Nextcloud steht im Wartungsmodus: Ohne Vorwissen muss es einen Ausweg geben, und was dasteht, muss stimmen. */
final class RettungTest extends TestCase {
	use Ordner { tearDown as ordnerWeg; }

	private Protokoll $protokoll;
	private KonfigDatei $konfig;

	protected function setUp(): void {
		$o = $this->ordner();
		mkdir($o . '/daten');
		mkdir($o . '/config');
		file_put_contents($o . '/config/config.php', KonfigDatei::text(['instanceid' => 'oc1', 'maintenance' => true]));
		$this->konfig = new KonfigDatei($o . '/config');
		$this->protokoll = new Protokoll($o . '/daten');
		$this->protokoll->sperren();
	}

	protected function tearDown(): void {
		$this->protokoll->freigeben();
		$this->ordnerWeg();
	}

	private function rettung(array $protokoll): Rettung {
		$this->protokoll->anfangen($protokoll);
		$u = new Umschalter($this->createStub(VerbindungFabrik::class), $this->konfig, $this->protokoll, static function (string $_): void {
		}, static function (): void {
		});
		return new Rettung($this->protokoll, $this->konfig, $u, '/srv/nc');
	}

	/** Wer mit rettung.php arbeitet, hat gerade keine Nextcloud: Ein Code allein hilft ihm nicht */
	public function testFehlerAlsSatz(): void {
		self::assertSame('A backup or another task of this app is still running. Wait until it is finished or cancel it, then try again. [rueckholung_sicherung_laeuft]', Rettung::fehler(new GanzFehler(GanzFehler::SICHERUNG_LAEUFT)));
		self::assertSame('The restored table "oc_x" does not match the backup. [zeilenzahl_abweichend oc_x]', Rettung::fehler(new DatenbankFehler(DatenbankFehler::ZEILENZAHL, 'oc_x')));
	}

	private function wartung(): bool {
		return $this->konfig->lesen()['maintenance'] === true;
	}

	public function testInDerVorbereitungAbgebrochen(): void {
		$a = $this->rettung(['zustand' => Umschalter::VORBEREITEN])->fortsetzen();
		self::assertSame([0, true, false], [$a['ende'], $a['weiter'], $this->wartung()], 'Wartungsmodus aus, und mit occ geht es weiter');
		self::assertStringContainsString('unchanged', $a['text']);
		self::assertStringNotContainsString('upgrade', $a['text']);
	}

	/** Bricht das Zurück gleich am Anfang ab, muss es weitergehen: „already finished“ und Wartungsmodus an wäre eine Sackgasse. */
	public function testZurueckGleichAmAnfangAbgebrochen(): void {
		$r = $this->rettung(['zustand' => Umschalter::FERTIG, 'db_neu' => []]);
		$this->konfig->wartung(false);
		$this->protokoll->ablegen('config-vorher.php', KonfigDatei::text(['instanceid' => 'vorher', 'maintenance' => false]));
		chmod($this->ordner() . '/config', 0500);
		chmod($this->ordner() . '/config/config.php', 0400);
		try {
			$r->zurueck();
			self::fail('nicht abgebrochen');
		} catch (GanzFehler $e) {
			self::assertSame(GanzFehler::KONFIG_SCHREIBEN, $e->getMessage());
		} finally {
			chmod($this->ordner() . '/config', 0700);
			chmod($this->ordner() . '/config/config.php', 0600);
		}
		self::assertSame([Umschalter::ZURUECK, true], [$this->protokoll->text('zustand'), $this->protokoll->alles()['benutzt']]);
		self::assertSame('The previous Nextcloud is back.', $r->fortsetzen()['text']);
		self::assertSame(['instanceid' => 'vorher', 'maintenance' => false], $this->konfig->lesen());
	}

	/** Das Protokoll einer neueren App-Version könnte anders gemeint sein */
	public function testFremdesProtokoll(): void {
		$this->rettung(['format' => 2, 'zustand' => Umschalter::UMSCHALTEN]);
		$this->protokoll->freigeben();
		try {
			$this->protokoll->sperren();
			self::fail('nicht abgelehnt');
		} catch (GanzFehler $e) {
			self::assertSame(GanzFehler::PROTOKOLL, $e->getMessage());
		}
		$this->protokoll->anfangen(['format' => Protokoll::FORMAT, 'zustand' => Umschalter::UMSCHALTEN]);
		$this->protokoll->laden();
		self::assertSame(Umschalter::UMSCHALTEN, $this->protokoll->text('zustand'));
	}

	public function testUpgradeNurWennNoetig(): void {
		foreach ([[[], false, false], [['upgrade' => false], false, false], [['upgrade' => true], true, false], [['abgleichen' => ['alice']], false, true]] as [$feld, $upgrade, $scan]) {
			$a = $this->rettung(['zustand' => Umschalter::UMGESCHALTET] + $feld)->fortsetzen();
			self::assertSame([0, false], [$a['ende'], $a['weiter']]);
			self::assertStringContainsString('The backup is restored.', $a['text']);
			self::assertSame([$upgrade, $scan], [str_contains($a['text'], "'/srv/nc/occ' upgrade"), str_contains($a['text'], 'files:scan')]);
			self::assertSame(Umschalter::FERTIG, $this->protokoll->text('zustand'));
		}
	}

	public function testSchritteInWorten(): void {
		self::assertSame("Swapping files …\n", Rettung::schritt('tausch_ordner_0'));
		self::assertSame('', Rettung::schritt('tausch_ordner_1') . Rettung::schritt('fertig'));
	}

	public function testNichtsOffenSagtNichtFalsches(): void {
		foreach (['', Umschalter::ZURUECKGENOMMEN] as $zustand) {
			foreach (['fortsetzen', 'zurueck'] as $was) {
				$a = $this->rettung(['zustand' => $zustand])->$was();
				self::assertSame([1, false, true], [$a['ende'], $a['weiter'], $this->wartung()], 'fremder Wartungsmodus bleibt an');
				self::assertStringContainsString('no interrupted restore', $a['text']);
				self::assertStringContainsString('maintenance:mode --off', $a['text']);
			}
		}
		$a = $this->rettung(['zustand' => Umschalter::FERTIG])->fortsetzen();
		self::assertStringContainsString('already finished', $a['text']);
		self::assertStringNotContainsString('swapped', $a['text']);
	}
}
