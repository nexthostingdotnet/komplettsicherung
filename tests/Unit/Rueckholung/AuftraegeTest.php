<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\BackgroundJob\WiederherstellenJob;
use OCA\Komplettsicherung\Rueckholung\Ganz\Auftraege;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Nachlauf;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Tests\Ordner;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Aufträge der Verwaltungsseite: Was darf wann vorgemerkt werden? */
final class AuftraegeTest extends TestCase {
	use Ordner;

	/** @var list<mixed> Argumente der wartenden Aufträge */
	private array $wartend = [];
	private bool $cron = true;
	/** @var list<array{code: string, stelle: string}> */
	private array $probleme = [];
	private bool $beschaedigt = false;

	private function protokoll(): Protokoll {
		return new Protokoll($this->ordner());
	}

	private function zustand(string $zustand): void {
		$p = $this->protokoll();
		$p->sperren();
		$p->anfangen(['zustand' => $zustand, 'fehler' => 'alt', 'luecken' => 3]);
		$p->freigeben();
	}

	private function auftraege(): Auftraege {
		$jobs = $this->createStub(IJobList::class);
		$jobs->method('add')->willReturnCallback(function (string $_klasse, mixed $argument): void {
			$this->wartend[] = $argument;
		});
		$jobs->method('getJobsIterator')->willReturnCallback(function (): array {
			return array_map(function (mixed $a): IJob {
				$j = $this->createStub(IJob::class);
				$j->method('getArgument')->willReturn($a);
				return $j;
			}, $this->wartend);
		});
		$jobs->method('removeById')->willReturnCallback(function (): void {
			array_pop($this->wartend);
		});
		$ganz = $this->createStub(GanzRueckholung::class);
		$ganz->method('protokoll')->willReturnCallback($this->protokoll(...));
		$ganz->method('vorschau')->willReturnCallback(fn (): array => ['probleme' => $this->probleme, 'beschaedigt' => $this->beschaedigt]);
		$nachlauf = $this->createStub(Nachlauf::class);
		$nachlauf->method('cronAktiv')->willReturnCallback(fn (): bool => $this->cron);
		return new Auftraege($jobs, $ganz, $nachlauf);
	}

	private function code(callable $f): string {
		try {
			$f();
		} catch (GanzFehler $e) {
			return $e->getMessage();
		}
		return '';
	}

	/** @return iterable<string, array{string, string, string, string, string}> Zustand, dann Fehler für anlegen, fortsetzen, zurueck, aufraeumen */
	public static function zustaende(): iterable {
		$keine = GanzFehler::KEINE_OFFEN;
		yield 'nie' => ['', '', $keine, $keine, $keine];
		yield 'beim Vorbereiten abgebrochen' => [Umschalter::VORBEREITEN, GanzFehler::OFFEN, '', '', GanzFehler::OFFEN];
		yield 'fertig' => [Umschalter::FERTIG, '', $keine, '', ''];
		yield 'beim Zurücknehmen abgebrochen' => [Umschalter::ZURUECK, GanzFehler::OFFEN, '', '', GanzFehler::OFFEN];
		yield 'zurückgenommen' => [Umschalter::ZURUECKGENOMMEN, '', $keine, $keine, $keine];
	}

	#[DataProvider('zustaende')]
	public function testWasGeht(string $zustand, string $anlegen, string $fortsetzen, string $zurueck, string $aufraeumen): void {
		$this->zustand($zustand);
		$a = $this->auftraege();
		foreach (['anlegen' => $anlegen, 'fortsetzen' => $fortsetzen, 'zurueck' => $zurueck, 'aufraeumen' => $aufraeumen] as $was => $soll) {
			$this->wartend = [];
			self::assertSame($soll, $this->code(static fn () => $was === 'anlegen' ? $a->anlegen('s') : $a->$was()), $was);
			self::assertCount($soll === '' ? 1 : 0, $this->wartend, $was);
			$lage = $a->lage();
			self::assertSame([$soll === '', $soll === '' ? ($was === 'anlegen' ? 'starten' : $was) : ''], [$lage['wartet'], $lage['auftrag']]);
			if ($soll === '') {
				self::assertSame('', $lage['fehler'], 'alter Fehler weg');
				self::assertSame(GanzFehler::LAEUFT, $this->code($a->zurueck(...)), 'immer nur einer');
			}
			self::assertSame(3, $lage['luecken']);
		}
	}

	public function testNenntDenOrdnerDerNachDemZuruecknehmenBleibt(): void {
		$rest = $this->ordner();
		$p = $this->protokoll();
		foreach ([[Umschalter::ZURUECKGENOMMEN, [$rest, '/gibt/es/nicht'], $rest], [Umschalter::ZURUECKGENOMMEN, ['/gibt/es/nicht'], ''], [Umschalter::ZURUECKGENOMMEN, [], ''], [Umschalter::FERTIG, [$rest], '']] as [$zustand, $neu, $soll]) {
			$p->sperren();
			$p->anfangen(['zustand' => $zustand, 'ordner_neu' => $neu]);
			$p->freigeben();
			self::assertSame($soll, $this->auftraege()->lage()['rest']);
		}
	}

	public function testNurMitCronOhneProblemeUndRueckziehbar(): void {
		$a = $this->auftraege();
		$this->cron = false;
		self::assertSame(GanzFehler::NUR_CRON, $this->code(static fn () => $a->anlegen('s')));
		$this->zustand(Umschalter::FERTIG);
		self::assertSame(GanzFehler::NUR_CRON, $this->code($a->zurueck(...)));
		$this->cron = true;
		$this->probleme = [['code' => GanzFehler::PLATZ, 'stelle' => '']];
		self::assertSame(GanzFehler::PLATZ, $this->code(static fn () => $a->anlegen('s')));
		$this->probleme = [];
		$a->anlegen('s');
		self::assertSame([['stand' => 's', 'alle_abmelden' => false, 'trotz_schaden' => false]], $this->wartend);
		$a->abbrechen();
		self::assertFalse($a->lage()['wartet']);
		$a->anlegen('s', true);
		self::assertSame([['stand' => 's', 'alle_abmelden' => true, 'trotz_schaden' => false]], $this->wartend);
	}

	public function testBeschaedigterStandNurMitZustimmung(): void {
		$a = $this->auftraege();
		// Ins Blaue zugestimmt: Findet eine Prüfung den Schaden erst danach, muss die Ausführung trotzdem anhalten
		$a->anlegen('s', false, true);
		self::assertSame([['stand' => 's', 'alle_abmelden' => false, 'trotz_schaden' => false]], $this->wartend);
		$a->abbrechen();
		$this->beschaedigt = true;
		self::assertSame(GanzFehler::SCHADEN, $this->code(static fn () => $a->anlegen('s')));
		self::assertSame([], $this->wartend);
		$a->anlegen('s', false, true);
		self::assertSame([['stand' => 's', 'alle_abmelden' => false, 'trotz_schaden' => true]], $this->wartend);
	}

	public function testUnbekannterAuftragIstEineRueckholung(): void {
		self::assertSame('starten', WiederherstellenJob::was(null));
		self::assertSame('starten', WiederherstellenJob::was(['stand' => 's', 'was' => 'loeschen']));
		self::assertSame('zurueck', WiederherstellenJob::was(['was' => 'zurueck']));
	}
}
