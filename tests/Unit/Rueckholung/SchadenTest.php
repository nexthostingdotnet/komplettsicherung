<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Standpruefung;
use OCA\Komplettsicherung\BackgroundJob\WiederherstellenJob;
use OCA\Komplettsicherung\Command\Entfernen;
use OCA\Komplettsicherung\Command\Liste;
use OCA\Komplettsicherung\Command\Wiederherstellen;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Nachliste;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Oberflaeche\Einrichtung;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Rueckholung\Ganz\AblageStaende;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzText;
use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigDatei;
use OCA\Komplettsicherung\Rueckholung\Ganz\Nachlauf;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Rueckholung\Ganz\Server;
use OCA\Komplettsicherung\Rueckholung\Ganz\StandQuelle;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\RamZiel;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** Ein beschädigter Stand ersetzt die Nextcloud nur, wenn jemand den Schaden kennt und zugestimmt hat. */
final class SchadenTest extends Kerntest {
	private const WEITER = 'an der Prüfung vorbei';

	private string $stand = '';

	protected function setUp(): void {
		parent::setUp();
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		$this->stand = $this->sichere()['stand'];
		$this->neuerProzess();
	}

	/** Alles echt bis auf die Datenbank, die hier keine Rückholung trägt. Nach allen Prüfungen, vor dem ersten Eingriff ist Schluss, oder erst beim Schritt $bis. */
	private function rueckholung(string $bis = 'wartung'): GanzRueckholung {
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $k): object => match ($k) {
			StandQuelle::class => new AblageStaende($this->dienst(Staende::class), $this->dienst(BaumLeser::class)),
			default => $this->dienst($k),
		});
		$g = new class($container, $this->dienst(IConfig::class), $this->dienst(IAppManager::class), $this->dienst(ICrypto::class), new VerbindungFabrik($container, $this->dienst(IConfig::class)), $this->dienst(IDBConnection::class), $this->dienst(Konfig::class), $this->dienst(ICacheFactory::class), $this->dienst(LoggerInterface::class)) extends GanzRueckholung {
			protected function geduld(): int {
				return 1;
			}

			protected function server(): Server {
				return new Server((string)\OC::$SERVERROOT . '/../daten', (string)\OC::$configDir, (string)\OC::$SERVERROOT, '35.0.3.1', '1.0.0', null);
			}

			public function vorschau(string $id): array {
				return ['probleme' => []] + parent::vorschau($id);
			}
		};
		$g->beobachten(static fn (string $s) => $s === $bis ? throw new \RuntimeException(self::WEITER) : null);
		return $g;
	}

	private function protokoll(): Protokoll {
		$p = new Protokoll($this->daten);
		$p->laden();
		return $p;
	}

	private function schaden(bool $da = true): void {
		$this->dienst(Konfig::class)->beschaedigteStaendeMerken($da ? [$this->stand] : []);
		$this->neuerProzess();
	}

	/** Die vorige Rückholung ist zurückgenommen */
	private function verworfen(): void {
		$p = new Protokoll($this->daten);
		$p->sperren();
		$p->anfangen(['zustand' => '']);
		$p->freigeben();
		$this->neuerProzess();
	}

	/** @param array<string, string|bool> $argument */
	private function cron(array $argument, string $bis = 'wartung'): string {
		$job = new WiederherstellenJob($this->dienst(ITimeFactory::class), $this->rueckholung($bis), $this->createStub(Nachlauf::class), $this->dienst(LoggerInterface::class));
		(new \ReflectionMethod($job, 'run'))->invoke($job, $argument);
		$this->neuerProzess();
		return $this->protokoll()->text('fehler');
	}

	/** Die Verwaltungsseite sieht nur das Protokoll: worauf gewartet wird und warum es nicht weiterging, bei jedem Auftrag. */
	public function testLaufendeSicherungStehtImProtokoll(): void {
		foreach ([['stand' => $this->stand], ['was' => WiederherstellenJob::FORTSETZEN], ['was' => WiederherstellenJob::ZURUECK]] as $argument) {
			$p = new Protokoll($this->daten);
			$p->sperren();
			$p->anfangen(['zustand' => isset($argument['was']) ? Umschalter::VORBEREITEN : '', 'stand' => $this->stand, 'schritt' => 'datenbank', 'fortschritt' => ['tabellen' => 9]]);
			$p->freigeben();
			$sperre = fopen((glob($this->daten . '/appdata_*/komplettsicherung/arbeit') ?: [''])[0] . '/lauf.sperre', 'c');
			self::assertNotFalse($sperre);
			self::assertTrue(flock($sperre, LOCK_EX | LOCK_NB));
			self::assertSame(GanzFehler::SICHERUNG_LAEUFT, $this->cron($argument));
			self::assertSame(['warten', []], [$this->protokoll()->text('schritt'), $this->protokoll()->feld('fortschritt')]);
			fclose($sperre);
		}
	}

	public function testVorschauNenntDenSchaden(): void {
		self::assertFalse($this->rueckholung()->vorschau($this->stand)['beschaedigt']);
		$this->schaden();
		self::assertTrue($this->rueckholung()->vorschau($this->stand)['beschaedigt']);
		$this->dienst(Konfig::class)->beschaedigteStaendeMerken(['ein anderer']);
		self::assertFalse($this->rueckholung()->vorschau($this->stand)['beschaedigt']);
		self::assertFalse($this->rueckholung()->vorschau($this->stand)['ungeklaert']);
		// Gefunden, aber noch nicht zugeordnet: weder heil noch beschädigt
		$this->dienst(Konfig::class)->schadenMelden();
		$v = $this->rueckholung()->vorschau($this->stand);
		self::assertSame([false, true], [$v['beschaedigt'], $v['ungeklaert']]);
	}

	/** Zwei Stände, dem neueren fehlt ein Pack, und niemand hat bisher nachgesehen, welchem. So ist es auf jedem frisch verbundenen Server. */
	private function einerVonZweien(): string {
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/b.txt', random_bytes(5000));
		$this->jetzt += 86400;
		$neu = $this->sichere()['stand'];
		$pack = null;
		foreach (array_diff($this->ziel->namen('packs'), $vorher) as $p) {
			$pack ??= basename($p);
		}
		self::assertNotNull($pack);
		unset($this->ziel->dateien['packs/' . substr($pack, 0, 2) . '/' . $pack]);
		$this->dienst(Blockregister::class)->packZustand($pack, Blockregister::FEHLT);
		$this->dienst(Konfig::class)->schadenMelden();
		$this->neuerProzess();
		return $neu;
	}

	public function testUnbekannterSchadenWirdFuerDenGewaehltenStandGeklaert(): void {
		$neu = $this->einerVonZweien();
		self::assertNotSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand]), 'der heile kommt ohne Zustimmung zurück');
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
		$p = new Protokoll($this->daten);
		$p->sperren();
		$p->anfangen(['zustand' => '']);
		$p->freigeben();
		self::assertSame(GanzFehler::SCHADEN, $this->cron(['stand' => $neu]), 'der beschädigte nicht');
		self::assertSame('', $this->protokoll()->text('zustand'));
		// Danach ist es für diese beiden bekannt, bis wieder etwas auffällt
		$k = $this->dienst(Konfig::class);
		self::assertSame([false, true, null], [$k->standBeschaedigt($this->stand), $k->standBeschaedigt($neu), $k->standBeschaedigt('ein dritter')]);
		$k->schadenMelden();
		self::assertNull($k->standBeschaedigt($this->stand));
	}

	/** Ein aufgegebener Stand ist wieder da: Was unter ihm lag, kann inzwischen gelöscht sein, auch wenn sonst kein Schaden bekannt ist. */
	public function testWiedergekommenerAufgegebenerStandWirdErstNachgesehen(): void {
		$k = $this->dienst(Konfig::class);
		self::assertFalse($k->standBeschaedigt($this->stand));
		$this->dienst(IAppConfig::class)->setValueArray('komplettsicherung', 'unerreichbar', ['stellen' => [], 'staende' => [$this->stand => $this->jetzt - 1]]);
		$this->neuerProzess();
		$k = $this->dienst(Konfig::class);
		self::assertNull($k->standBeschaedigt($this->stand));
		self::assertTrue($this->dienst(Staende::class)->liste()[0]['beschaedigt']);
		self::assertFalse($this->rueckholung()->klaeren($this->stand), 'alles noch da');
		self::assertFalse($k->standBeschaedigt($this->stand));
		self::assertFalse($this->dienst(Staende::class)->liste()[0]['beschaedigt']);
	}

	public function testListeSagtDassEsNichtFeststeht(): void {
		$this->einerVonZweien();
		$t = new CommandTester(new Liste($this->sprachen(), $this->dienst(AblageDienst::class), $this->dienst(Staende::class)));
		$t->execute([]);
		self::assertSame(3, substr_count($t->getDisplay(), 'Not checked'), 'zwei Stände und die Erklärung');
		self::assertStringNotContainsString('Yes', $t->getDisplay());
		self::assertStringContainsString('komplettsicherung:pruefen', $t->getDisplay());
		$t->execute(['--json' => true]);
		self::assertSame([true, true], array_column(json_decode($t->getDisplay(), true), 'ungeklaert'));
	}

	/** Im Notfall ohne Vorwissen: Der heile Stand geht mit --ja durch, der beschädigte sagt es und fragt. */
	public function testBefehlSiehtSelbstNach(): void {
		$neu = $this->einerVonZweien();
		foreach ([$this->stand => false, $neu => true] as $id => $beschaedigt) {
			$t = new CommandTester(new Wiederherstellen($this->rueckholung(), $this->createStub(Nachlauf::class), $this->sprachen()));
			$t->execute(['stand' => $id, '--vorschau' => true]);
			self::assertStringContainsString('not clear yet whether this backup is affected', $t->getDisplay());
			$t->execute(['stand' => $id, '--ja' => true]);
			self::assertSame($beschaedigt, str_contains($t->getDisplay(), 'What cannot be read will be missing'));
			self::assertSame($beschaedigt, str_contains($t->getDisplay(), 'add --trotz-schaden'));
			$this->verworfen();
		}
	}

	public function testUnbekannterStandUndKeinSpeicher(): void {
		$sagt = function (string $id): string {
			$t = new CommandTester(new Wiederherstellen($this->rueckholung(), $this->createStub(Nachlauf::class), $this->sprachen()));
			self::assertSame(1, $t->execute(['stand' => $id, '--ja' => true]));
			return $t->getDisplay();
		};
		foreach (['quatsch', '20260101000000-' . str_repeat('a', 64)] as $id) {
			self::assertStringContainsString('There is no backup with this ID', $sagt($id));
			self::assertStringContainsString('komplettsicherung:liste', $sagt($id));
		}
		$this->dienst(AblageDienst::class)->vergessen();
		$this->neuerProzess();
		self::assertStringContainsString('No storage is set up yet.', $sagt($this->stand));
		self::assertStringContainsString('recovery key', $sagt($this->stand));
	}

	/** Zugangsdaten zum Speicher bleiben nach dem Entfernen nicht zurück */
	public function testEntfernenNimmtAuchDieZugangsdatenWeg(): void {
		$weg = [];
		$ziele = $this->createStub(ZielFabrik::class);
		$ziele->method('vergessen')->willReturnCallback(static function () use (&$weg): void {
			$weg[] = 'ziel';
		});
		$einrichtung = $this->createStub(Einrichtung::class);
		$einrichtung->method('vergessen')->willReturnCallback(static function () use (&$weg): void {
			$weg[] = 'einrichtung';
		});
		$t = new CommandTester(new Entfernen($this->sprachen(), $this->dienst(AblageDienst::class), $this->dienst(Laufablage::class), $this->dienst(Luecken::class), $this->dienst(Nachliste::class),
			$this->dienst(Vermietung::class), $this->dienst(Nextcloudpfade::class), $ziele, $einrichtung));
		$t->execute([]);
		self::assertSame([], $weg);
		$t->execute(['--bestaetigen' => true]);
		self::assertSame(['ziel', 'einrichtung'], $weg);
	}

	/** Nextcloud merkt sich Einstellungen einige Sekunden: Eine eben beendete Prüfung zählt trotzdem schon. */
	public function testVorschauFragtNachDemSchadenVonJetzt(): void {
		$this->beimAuffrischen = function (): void {
			$this->einstellungen['komplettsicherung/schaeden'] = ['staende' => [$this->stand], 'offen' => false];
		};
		self::assertTrue($this->rueckholung()->vorschau($this->stand)['beschaedigt']);
	}

	/** Beim Auftrag war der Stand noch heil. Auch einen Auftrag von vor dem Update gibt es, der das Feld nicht kennt. */
	public function testSchadenZwischenAuftragUndAusfuehrungHaeltAn(): void {
		$this->schaden();
		$vorher = scandir($this->daten);
		foreach ([['trotz_schaden' => false], [], ['trotz_schaden' => 'ja']] as $feld) {
			self::assertSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand, 'alle_abmelden' => false] + $feld));
			self::assertSame(['', $this->stand], [$this->protokoll()->text('zustand'), $this->protokoll()->text('stand')]);
			self::assertFileDoesNotExist($this->protokoll()->ordner() . '/config-vorher.php');
			self::assertSame([Protokoll::ORDNER], array_values(array_diff(scandir($this->daten) ?: [], $vorher ?: [])), 'nichts angelegt außer dem Protokoll');
		}
		self::assertStringContainsString('geheim-im-test', (string)file_get_contents($this->wurzel . '/config/config.php'));
		self::assertNotSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand, 'trotz_schaden' => true]));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
	}

	/** Unterbrochen, dann findet eine Prüfung den Schaden: Weiter geht es erst mit Zustimmung, und die gilt auch beim nächsten Mal noch. */
	public function testSchadenVorDemFortsetzenHaeltAn(): void {
		$this->cron(['stand' => $this->stand]);
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
		$this->schaden();
		self::assertSame(GanzFehler::SCHADEN, $this->cron(['was' => WiederherstellenJob::FORTSETZEN]));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
		foreach ([['trotz_schaden' => true], []] as $feld) {
			self::assertNotSame(GanzFehler::SCHADEN, $this->cron(['was' => WiederherstellenJob::FORTSETZEN] + $feld));
		}
	}

	/** Ein Pack, den dieser Stand braucht, mit dem Inhalt von b.bin */
	private function packVonB(): string {
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/b.bin', random_bytes(600000));
		$this->jetzt += 86400;
		$this->stand = $this->sichere()['stand'];
		// Zwei Auflistungen in derselben Sekunde unterscheidet nur ein Zufallswert von 1 bis 999
		$this->jetzt++;
		$neu = array_values(array_diff($this->ziel->namen('packs'), $vorher));
		usort($neu, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		$this->neuerProzess();
		return $neu[0];
	}

	/** @return iterable<string, array{\Closure(RamZiel, string): void}> */
	public static function verluste(): iterable {
		yield 'fehlt' => [static function (RamZiel $z, string $pack): void {
			unset($z->dateien[$pack]);
		}];
		yield 'abgeschnitten' => [static function (RamZiel $z, string $pack): void {
			$z->dateien[$pack] = substr($z->dateien[$pack], 0, -100);
		}];
	}

	/**
	 * Seit der letzten Prüfung verschwunden, und niemand weiß davon: Vor dem ersten Eingriff wird am Speicher selbst nachgesehen.
	 *
	 * @param \Closure(RamZiel, string): void $verlust
	 */
	#[DataProvider('verluste')]
	public function testVerlustOhneVorwissenHaeltVorDemErstenEingriffAn(\Closure $verlust): void {
		$verlust($this->ziel, $this->packVonB());
		self::assertFalse($this->dienst(Konfig::class)->standBeschaedigt($this->stand), 'hier weiß es noch niemand');
		$vorher = scandir($this->daten);
		self::assertSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand]));
		self::assertSame('', $this->protokoll()->text('zustand'));
		self::assertSame([Protokoll::ORDNER], array_values(array_diff(scandir($this->daten) ?: [], $vorher ?: [])), 'nichts angelegt außer dem Protokoll');
		self::assertTrue($this->rueckholung()->vorschau($this->stand)['beschaedigt'], 'die Seite fragt jetzt');
		self::assertSame(1, $this->dienst(Konfig::class)->merker('voll_noetig'), 'die nächste Sicherung ersetzt es');
		self::assertNotSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand, 'trotz_schaden' => true]));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
	}

	/** Der ältere Stand braucht den verschwundenen Pack nicht und kommt ohne Rückfrage zurück */
	public function testVerlustBetrifftNurStaendeDieIhnBrauchen(): void {
		$alt = $this->stand;
		unset($this->ziel->dateien[$this->packVonB()]);
		self::assertNotSame(GanzFehler::SCHADEN, $this->cron(['stand' => $alt]));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
	}

	/** Unterbrochen, und bis zum Fortsetzen verschwindet etwas */
	public function testVerlustVorDemFortsetzen(): void {
		$pack = $this->packVonB();
		$this->cron(['stand' => $this->stand]);
		unset($this->ziel->dateien[$pack]);
		self::assertSame(GanzFehler::SCHADEN, $this->cron(['was' => WiederherstellenJob::FORTSETZEN]));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
	}

	/** occ sagt es vor der Frage, nicht erst danach */
	public function testBefehlSiehtOhneVorwissenAmSpeicherNach(): void {
		$pack = $this->packVonB();
		$t = new CommandTester(new Wiederherstellen($this->rueckholung(), $this->createStub(Nachlauf::class), $this->sprachen()));
		$t->execute(['stand' => $this->stand, '--ja' => true]);
		self::assertStringNotContainsString('--trotz-schaden', $t->getDisplay());
		self::assertStringContainsString('Checking requirements', $t->getDisplay());
		$this->verworfen();
		unset($this->ziel->dateien[$pack]);
		$t = new CommandTester(new Wiederherstellen($this->rueckholung(), $this->createStub(Nachlauf::class), $this->sprachen()));
		$t->execute(['stand' => $this->stand, '--ja' => true]);
		self::assertStringContainsString('What cannot be read will be missing', $t->getDisplay());
		self::assertStringContainsString('add --trotz-schaden', $t->getDisplay());
	}

	/** Eine früher zurückgenommene Rückholung hat mit einem neuen Fehler nichts zu tun, eine eben zurückgenommene schon */
	public function testFehlerNenntNurDieEigeneRuecknahme(): void {
		$p = new Protokoll($this->daten);
		$p->sperren();
		$p->anfangen(['zustand' => Umschalter::ZURUECKGENOMMEN, 'lauf' => 'alt']);
		$p->freigeben();
		$unbekannt = substr($this->stand, 0, -1) . ($this->stand[-1] === 'a' ? 'b' : 'a');
		$t = new CommandTester(new Wiederherstellen($this->rueckholung(), $this->createStub(Nachlauf::class), $this->sprachen()));
		self::assertSame(1, $t->execute(['stand' => $unbekannt, '--ja' => true]));
		self::assertStringContainsString('There is no backup with this ID', $t->getDisplay());
		self::assertStringNotContainsString('The previous Nextcloud is back', $t->getDisplay());

		$r = $this->createStub(GanzRueckholung::class);
		$r->method('protokoll')->willReturnCallback(fn (): Protokoll => new Protokoll($this->daten));
		$r->method('fortsetzen')->willReturnCallback(function (): never {
			$p = new Protokoll($this->daten);
			$p->sperren();
			$p->anfangen(['zustand' => Umschalter::ZURUECKGENOMMEN, 'lauf' => 'neu']);
			$p->freigeben();
			throw new GanzFehler(GanzFehler::DATEI);
		});
		$t = new CommandTester(new Wiederherstellen($r, $this->createStub(Nachlauf::class), $this->sprachen()));
		self::assertSame(1, $t->execute(['--fortsetzen' => true]));
		self::assertStringContainsString('The previous Nextcloud is back', $t->getDisplay());
	}

	/** Gibt der Speicher keine Auskunft, wird nicht auf Verdacht begonnen, und es steht da, woran es liegt */
	public function testAuflistungNichtZuBekommen(): void {
		$t = new CommandTester(new Wiederherstellen($this->rueckholung(), $this->createStub(Nachlauf::class), $this->sprachen()));
		$pruefung = new class($this->dienst(Standpruefung::class), $this->ziel) extends Standpruefung {
			public function __construct(
				private Standpruefung $echt,
				private RamZiel $ziel,
			) {
			}
			public function fehltEtwas(string $id, array $stand): bool {
				$this->ziel->fehlerZahl = 1000;
				try {
					return $this->echt->fehltEtwas($id, $stand);
				} finally {
					$this->ziel->fehlerZahl = 0;
				}
			}
		};
		$this->ziel->fehler = ZielFehler::DROSSELUNG;
		$this->setzen(Standpruefung::class, $pruefung);
		self::assertSame(1, $t->execute(['stand' => $this->stand, '--ja' => true]));
		self::assertStringContainsString('currently refusing further requests. Try again later. [drosselung]', $t->getDisplay());
		$this->setzen(Standpruefung::class, $pruefung);
		self::assertSame(ZielFehler::DROSSELUNG, $this->cron(['stand' => $this->stand]));
		self::assertSame('', $this->protokoll()->text('zustand'));
		$l = $this->sprachen()->get('');
		self::assertSame('The storage cannot be reached.', GanzText::fehler($l, ZielFehler::VERBINDUNG), 'auf der Seite dasselbe');
		self::assertStringContainsString('Details are in the Nextcloud log', GanzText::fehler($l, 'unerwartet'));
	}

	/** Ein gekipptes Bit sieht die Auflistung nicht. Es fällt beim Holen auf, und getauscht wird dann nicht. */
	public function testErstBeimHolenBemerkterSchadenHaeltVorDemTauschenAn(): void {
		$pack = $this->packVonB();
		$this->ziel->dateien[$pack][300000] = chr(ord($this->ziel->dateien[$pack][300000]) ^ 1);
		self::assertSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand], 'datenbank'));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
		self::assertStringContainsString("beschaedigt\tdata/alice/files/b.bin", (string)file_get_contents($this->protokoll()->ordner() . '/luecken.txt'));
		self::assertFalse((new KonfigDatei($this->wurzel . '/config'))->lesen()['maintenance'] ?? false, 'die alte läuft weiter');
		self::assertTrue($this->dienst(Konfig::class)->standBeschaedigt($this->stand));
		self::assertSame(GanzFehler::SCHADEN, $this->cron(['was' => WiederherstellenJob::FORTSETZEN], 'datenbank'), 'ohne Zustimmung auch beim zweiten Mal nicht');
		// Mit Zustimmung geht es weiter, bis nach den Dateien: Eine lesbare config.php hat die Attrappe nicht gesichert
		self::assertSame(GanzFehler::KONFIG_INHALT, $this->cron(['was' => WiederherstellenJob::FORTSETZEN, 'trotz_schaden' => true], 'datenbank'));
		self::assertSame(1, substr_count((string)file_get_contents($this->protokoll()->ordner() . '/luecken.txt'), 'beschaedigt'));
	}

	/** @return iterable<string, array{bool, array<string, bool>, list<string>, ?bool}> beschädigt, Optionen, Antworten, trotzSchaden beim Start; null = kein Start */
	public static function befehle(): iterable {
		yield 'heil' => [false, ['--ja' => true], [], false];
		yield 'heil, Option zählt nicht' => [false, ['--ja' => true, '--trotz-schaden' => true], [], false];
		yield '--ja genügt nicht' => [true, ['--ja' => true], [], null];
		yield 'mit Option' => [true, ['--ja' => true, '--trotz-schaden' => true], [], true];
		yield 'gefragt, nein' => [true, [], ['n'], null];
		yield 'gefragt, einmal ja' => [true, [], ['y', 'n'], null];
		yield 'gefragt, zweimal ja' => [true, [], ['y', 'y'], true];
	}

	/**
	 * @param array<string, bool> $optionen
	 * @param list<string> $antworten
	 */
	#[DataProvider('befehle')]
	public function testBefehl(bool $beschaedigt, array $optionen, array $antworten, ?bool $soll): void {
		$gestartet = null;
		$g = $this->createStub(GanzRueckholung::class);
		$g->method('protokoll')->willReturnCallback(fn (): Protokoll => new Protokoll($this->daten));
		$g->method('vorschau')->willReturnCallback(function (string $id) use ($beschaedigt): array {
			$this->dienst(Konfig::class)->beschaedigteStaendeMerken($beschaedigt ? [$id] : []);
			return $this->rueckholung()->vorschau($id);
		});
		$g->method('starten')->willReturnCallback(static function (string $_id, bool $_ab, bool $trotz) use (&$gestartet): never {
			$gestartet = $trotz;
			throw new GanzFehler(GanzFehler::SCHADEN);
		});
		$t = new CommandTester(new Wiederherstellen($g, $this->createStub(Nachlauf::class), $this->sprachen()));
		$t->setInputs($antworten);
		$t->execute(['stand' => $this->stand] + $optionen);
		self::assertSame($soll, $gestartet);
		self::assertSame($beschaedigt, str_contains($t->getDisplay(), 'What cannot be read will be missing'));
		self::assertSame($soll !== null || $optionen !== [], str_contains($t->getDisplay(), 'add --trotz-schaden'));
	}

	public function testHeilerStandBrauchtKeineZustimmung(): void {
		$this->schaden();
		$this->schaden(false);
		self::assertNotSame(GanzFehler::SCHADEN, $this->cron(['stand' => $this->stand]));
		self::assertSame(Umschalter::VORBEREITEN, $this->protokoll()->text('zustand'));
	}
}
