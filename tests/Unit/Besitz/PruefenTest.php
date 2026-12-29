<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Besitz;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Serverkennung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Command\Pruefen;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Nach dem Wechsel des Servers: Was fehlt, muss auffallen, was der andere mit Absicht gelöscht hat, nicht. */
final class PruefenTest extends Mehrserver {
	private string $schluessel = '';

	protected function setUp(): void {
		parent::setUp();
		$this->schluessel = $this->einrichten();
		$this->regeln(9);
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$this->zweiter('b', 'ocanders');
		$this->ist('a');
	}

	private function zweiter(string $wer, string $instanz): void {
		$this->andere[$this->wer] = $this->zustand();
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->einstellungen = [];
		$this->daten = $this->wurzel . '/daten-' . $wer;
		mkdir($this->daten);
		touch($this->daten . '/.ncdata');
		$this->system = ['datadirectory' => $this->daten, 'instanceid' => $instanz] + $this->system;
		$this->neuerProzess();
		$this->wer = $wer;
		$this->dienst(AblageDienst::class)->verbinden($this->schluessel);
		$this->regeln(9);
		$this->datei('bob/files/bleibt.txt', 'bleibt auch');
	}

	/** Eine Sicherung mit einer großen Datei, die es danach nicht mehr gibt. @return array{stand: string, pack: string} */
	private function mitGrosser(): array {
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/nur-heute.bin', random_bytes(3000000));
		$stand = $this->sichere()['stand'];
		unlink($this->daten . '/alice/files/nur-heute.bin');
		$neu = array_values(array_diff($this->ziel->namen('packs'), $vorher));
		usort($neu, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		$this->morgen();
		return ['stand' => $stand, 'pack' => $neu[0]];
	}

	private function morgen(): void {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
	}

	private function pruefen(): int {
		$this->neuerProzess();
		$sprachen = $this->createStub(IFactory::class);
		$sprachen->method('get')->willReturn($this->createStub(IL10N::class));
		$this->setzen(IFactory::class, $sprachen);
		return $this->dienst(Pruefen::class)->run(new ArrayInput([]), new BufferedOutput());
	}

	/** @return int was die Übersicht als Schaden zählt */
	private function angezeigt(): int {
		$this->neuerProzess();
		$p = $this->dienst(Laufdienst::class)->uebersicht()['pruefung'];
		return ($p['auflistung']['fehlend'] ?? 0) + ($p['auflistung']['falsch'] ?? 0) + ($p['lesen']['fehler'] ?? 0) + ($p['probe']['fehler'] ?? 0);
	}

	/** @return list<string> */
	private function beschaedigt(): array {
		return array_column(array_filter($this->dienst(Staende::class)->liste(), static fn (array $s): bool => $s['beschaedigt']), 'id');
	}

	public function testFehlenderPackFaelltGleichNachDerUebernahmeAuf(): void {
		$g = $this->mitGrosser();
		$this->sichere();
		self::assertSame(0, $this->pruefen());
		unset($this->ziel->dateien[$g['pack']]);
		$this->uebernehmen('b');
		self::assertSame(1, $this->pruefen());
		// Der Index nennt ihn, also fehlt er schon in der Auflistung
		self::assertSame(1, $this->einstellungen['komplettsicherung/pruefung']['auflistung']['fehlend']);
		self::assertContains($g['stand'], $this->beschaedigt());
		self::assertGreaterThan(0, $this->angezeigt());
	}

	/** Der Vorgänger hat den fehlenden Pack schon aus dem Index genommen: Der neue Server kann ihn in keinem Verzeichnis mehr vermissen. */
	public function testSchadenBleibtSichtbarWennIhnKeinVerzeichnisMehrNennt(): void {
		$g = $this->mitGrosser();
		unset($this->ziel->dateien[$g['pack']]);
		$this->sichere();
		$this->morgen();
		$this->sichere();
		$this->morgen();
		$index = $this->dienst(Index::class);
		for ($s = []; !($r = $index->neuSchreiben($s))['fertig'];) {
			$s = $r['stand'];
		}
		$index->alteLoeschen();
		self::assertSame([$g['stand']], $this->beschaedigt());
		$this->uebernehmen('b');
		self::assertNull($this->versuche());
		foreach (['Lauf', 'Befehl', 'noch einmal'] as $was) {
			self::assertSame(0, $this->einstellungen['komplettsicherung/pruefung']['auflistung']['fehlend'], $was);
			self::assertSame([$g['stand']], $this->beschaedigt(), $was);
			self::assertSame(1, $this->angezeigt(), $was);
			self::assertSame(1, $this->dienst(Laufdienst::class)->uebersicht()['pruefung']['staende']['beschaedigt'], $was);
			self::assertSame(1, $this->pruefen(), $was);
		}
	}

	/** Auf einen Stand, dem etwas fehlt, baut die nächste Sicherung nicht auf: Sie liest alles und ist selbst wieder heil. */
	public function testNachUnerwartetemFundWirdAllesGelesen(): void {
		$this->mitGrosser();
		$this->uebernehmen('b');
		$this->datei('bob/files/gross.bin', random_bytes(3000000));
		$this->sichere();
		$this->morgen();
		self::assertFalse($this->sichere()['voll']);
		$this->morgen();
		$this->dienst(Konfig::class)->beschaedigteStaendeMerken([$this->dienst(Staende::class)->namen()[0]]);
		self::assertTrue($this->sichere()['voll']);
		$this->morgen();
		self::assertFalse($this->sichere()['voll'], 'einmal genügt');
	}

	/** Hat der nächste Lauf alles ersetzt, ist die Anzeige wieder ruhig */
	public function testErsetzterSchadenVerschwindetAusDerAnzeige(): void {
		$this->datei('alice/files/gross.bin', random_bytes(3000000));
		$this->sichere();
		foreach ($this->ziel->namen('packs') as $p) {
			unset($this->ziel->dateien[$p]);
		}
		self::assertSame(1, $this->pruefen());
		self::assertGreaterThan(0, $this->einstellungen['komplettsicherung/pruefung']['probe']['fehler']);
		for ($i = 0; $i < 2; $i++) {
			$this->morgen();
			$this->sichere();
		}
		self::assertSame([], $this->beschaedigt());
		self::assertSame(0, $this->angezeigt());
		self::assertSame(0, $this->pruefen());
	}

	public function testVerschwundeneSicherungDesVorgaengersFaelltAuf(): void {
		$g = $this->mitGrosser();
		$this->sichere();
		$this->uebernehmen('b');
		$this->morgen();
		self::assertSame(0, $this->sichere()['pruefung_fehler']);
		unset($this->ziel->dateien[Namen::STAENDE . '/' . $g['stand']]);
		$vorher = $this->ziel->namen('packs');
		for ($i = 0; $i < 20; $i++) {
			$this->morgen();
			self::assertSame(1, $this->sichere()['pruefung_fehler'], (string)$i);
		}
		self::assertSame([], array_diff($vorher, $this->ziel->namen('packs')), 'solange er fehlt, wird nichts gelöscht');
		self::assertSame(1, $this->pruefen());
		self::assertSame(1, $this->einstellungen['komplettsicherung/pruefung']['auflistung']['stand_fehlt']);
	}

	/** Der neue Besitzer dünnt aus und packt um: weder bei ihm noch beim alten Server ein Schaden */
	public function testAufgeraeumtesIstNichtVerschwunden(): void {
		for ($i = 0; $i < 6; $i++) {
			$this->mitGrosser();
		}
		$this->uebernehmen('b');
		$this->regeln(1);
		for ($i = 0; $i < 20; $i++) {
			$this->morgen();
			self::assertSame(0, $this->sichere()['pruefung_fehler'], (string)$i);
		}
		self::assertSame(['ocanders' => 3], $this->zahl());
		self::assertSame(0, $this->pruefen());
		$this->ist('a');
		self::assertSame(0, $this->pruefen());
		self::assertSame(0, $this->angezeigt());
		self::assertNotNull($this->dienst(Besitzwechsel::class)->noetig(), 'prüfen übernimmt nichts');
	}

	/** Auch eine zurückgeholte Nextcloud mit derselben instanceid ist ein anderer Server */
	public function testHerkunftDerStaende(): void {
		$a = $this->sichere()['stand'];
		$this->uebernehmen('b');
		$this->morgen();
		$b = $this->sichere()['stand'];
		$this->zweiter('c', 'octest');
		$fremd = fn (): array => array_column($this->dienst(Staende::class)->liste(), 'fremd', 'id');
		self::assertEquals([$a => true, $b => true], $fremd());
		$this->ist('b');
		self::assertEquals([$a => true, $b => false], $fremd());
		$this->ist('a');
		self::assertEquals([$a => false, $b => true], $fremd());
		self::assertArrayNotHasKey('instanceid', $this->dienst(Staende::class)->liste()[0]);
		self::assertNotContains($this->dienst(Serverkennung::class)->wert(), $this->dienst(Staende::class)->liste()[1]);
	}

	/** Lehnt der Speicher das Auflisten ab, nennt der Anbieter den Grund; ohne ihn bleibt es beim Fehler des Speichers */
	public function testAbgelehntesAuflistenFragtNachDemGrund(): void {
		$this->sichere();
		$weiss = new class implements IEventDispatcher {
			public ?string $grund = null;
			public int $gefragt = 0;
			public function dispatchTyped(Event $event): void {
				if ($event instanceof Speicherfehler) {
					$this->gefragt++;
					if ($this->grund !== null) {
						$event->begruenden($this->grund);
					}
				}
			}
			public function addListener(string $eventName, callable $listener, int $priority = 0): void {
			}
			public function removeListener(string $eventName, callable $listener): void {
			}
			public function addServiceListener(string $eventName, string $className, int $priority = 0): void {
			}
			public function hasListeners(string $eventName): bool {
				return true;
			}
			public function dispatch(string $eventName, Event $event): void {
			}
		};
		$versuch = function (string $code, ?string $grund) use ($weiss): string {
			$this->neuerProzess();
			$this->setzen(IEventDispatcher::class, $weiss);
			$weiss->grund = $grund;
			$this->ziel->beiAufruf = [1, static function () use ($code): void {
				throw new ZielFehler($code);
			}];
			try {
				$this->dienst(Staende::class)->liste();
				return '';
			} catch (ZielFehler|AblageFehler $e) {
				return $e::class . ' ' . $e->getMessage();
			} finally {
				$this->ziel->beiAufruf = null;
			}
		};
		self::assertSame(ZielFehler::class . ' rechte', $versuch(ZielFehler::RECHTE, null));
		self::assertSame(AblageFehler::class . ' anderer_server', $versuch(ZielFehler::RECHTE, AblageFehler::ANDERER_SERVER));
		self::assertSame(AblageFehler::class . ' anderer_server', $versuch(ZielFehler::ANMELDUNG, AblageFehler::ANDERER_SERVER));
		self::assertSame(3, $weiss->gefragt);
		self::assertSame(ZielFehler::class . ' gesperrt', $versuch(ZielFehler::GESPERRT, AblageFehler::ANDERER_SERVER));
		self::assertSame(3, $weiss->gefragt, 'nur bei einer Ablehnung');
	}
}
