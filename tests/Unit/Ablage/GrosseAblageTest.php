<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\AblageZugang;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackLeser;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\RamZiel;
use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;
use OCA\Komplettsicherung\Ziel\ZielQuelle;
use OCP\DB\IResult;
use OCP\IDBConnection;
use OCP\IL10N;

/** Was erst bei Millionen Blöcken auffällt. */
final class GrosseAblageTest extends Mehrserver {
	protected function setUp(): void {
		parent::setUp();
		$this->regeln(400);
		$this->einrichten();
	}

	/** @return array<array-key, mixed> */
	private function tag(): array {
		$this->datei('alice/files/taeglich.txt', (string)$this->jetzt);
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		return $this->sichere();
	}

	/** Sind schon zusammengefasst hundert Dateien nötig, lohnt es sich nicht, sie jeden Tag neu zu schreiben. */
	public function testGrosserIndexWirdNichtTaeglichNeuGeschrieben(): void {
		$this->tag();
		$this->einstellungen['komplettsicherung/index_zahl'] = 100;
		$durchgaenge = 0;
		for ($t = 1; $t < 120; $t++) {
			$vorher = $this->einstellungen['komplettsicherung/gc_epoche'];
			$this->tag();
			$durchgaenge += (int)($this->einstellungen['komplettsicherung/gc_epoche'] > $vorher);
		}
		self::assertCount(120, $this->ziel->namen('index'));
		self::assertLessThanOrEqual(18, $durchgaenge, 'einmal je Woche');
		for (; $t < 170; $t++) {
			$this->tag();
		}
		self::assertLessThan(30, count($this->ziel->namen('index')), 'aber wenn er um die Hälfte gewachsen ist');
	}

	/** Ein Durchgang ist auch wegen reifer Packs fällig, umgepackt wird trotzdem höchstens einmal je Woche. */
	public function testUmpackenHoechstensEinmalJeWoche(): void {
		$umgepackt = [];
		$this->regeln(1);
		for ($t = 0; $t < 40; $t++) {
			// Drei gehören zusammen in einen Pack, zwei davon sind bald weg
			for ($i = 0; $i < 3; $i++) {
				$this->datei("alice/files/$t-$i.bin", random_bytes(250000));
			}
			if ($t > 0) {
				unlink($this->daten . '/alice/files/' . ($t - 1) . '-0.bin');
				unlink($this->daten . '/alice/files/' . ($t - 1) . '-1.bin');
			}
			$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
			$e = $this->tag();
			if (($e['pruefung']['aufraeumen']['umpacken']['packs'] ?? 0) > 0) {
				$umgepackt[] = $t;
			}
		}
		self::assertGreaterThan(2, count($umgepackt));
		for ($i = 1; $i < count($umgepackt); $i++) {
			self::assertGreaterThanOrEqual(7, $umgepackt[$i] - $umgepackt[$i - 1]);
		}
	}

	/** Der erste Blick auf alle Packs kommt mit dem Datenbankindex (pack, marke) aus. Sonst liest MariaDB bei Millionen Blöcken jede Zeile einzeln nach. */
	public function testNutzungLiestNurUeberfluessigeZeilen(): void {
		$r = $this->dienst(Blockregister::class);
		$block = static fn (string $n, int $ab, int $laenge): array => ['d', hash('sha256', $n), $ab, $laenge];
		$packs = ['ganz' => 1000, 'halb' => 1000, 'leer' => 1000, 'kaputt' => 1000];
		foreach ($packs as $n => $groesse) {
			$r->packEintragen(hash('sha256', $n), $groesse, null, [$block("$n-1", 0, 300), $block("$n-2", 300, 600)], true);
		}
		$r->packZustand(hash('sha256', 'kaputt'), Blockregister::BESCHAEDIGT);
		$r->markieren([hash('sha256', 'ganz-1'), hash('sha256', 'halb-1'), hash('sha256', 'kaputt-1')], 5);
		$r->markieren([hash('sha256', 'ganz-2')], -5);
		$ids = $this->pdo->query('SELECT name, id FROM ks_lauf_pack')->fetchAll(\PDO::FETCH_KEY_PAIR);
		$this->neuerProzess();
		$sql = [];
		$db = $this->dienst(IDBConnection::class);
		$mit = $this->createStub(IDBConnection::class);
		$mit->method('executeQuery')->willReturnCallback(static function (string $s, array $p = []) use (&$sql, $db): IResult {
			$sql[] = $s;
			return $db->executeQuery($s, $p);
		});
		$this->setzen(IDBConnection::class, $mit);
		$aus = array_column(iterator_to_array($this->dienst(Blockregister::class)->nutzung(5), false), null, 'id');
		self::assertEqualsCanonicalizing([(int)$ids[hash('sha256', 'ganz')], (int)$ids[hash('sha256', 'halb')]], array_keys($aus));
		self::assertSame([1000, 1000], [$aus[$ids[hash('sha256', 'ganz')]]['gut'], $aus[$ids[hash('sha256', 'ganz')]]['alles']]);
		self::assertSame(['d', 400, 1000], array_slice(array_values($aus[$ids[hash('sha256', 'halb')]]), 1));
		self::assertStringNotContainsString('laenge', $sql[0]);
		self::assertStringNotContainsString('art', $sql[0]);
		self::assertStringContainsString('NOT IN (5,-5)', $sql[1]);
	}

	/**
	 * @param list<array{id: string, laenge: int}> $folge
	 * @return array{int, float} Anfragen und das Wievielfache des Gebrauchten
	 */
	private function laden(array $folge): array {
		$this->neuerProzess();
		$gezaehlt = [0, 0];
		$ziel = new class($this->ziel, $gezaehlt) extends RamZiel {
			/** @param array{int, int} $gezaehlt */
			public function __construct(
				RamZiel $z,
				private array &$gezaehlt,
			) {
				$this->dateien = &$z->dateien;
				parent::__construct();
			}
			public function lesenTeil(string $name, int $ab, int $laenge): string {
				$this->gezaehlt[0]++;
				$this->gezaehlt[1] += $laenge;
				return parent::lesenTeil($name, $ab, $laenge);
			}
		};
		$this->setzen(ZielQuelle::class, $ziel);
		$leser = $this->dienst(PackLeser::class);
		foreach ($folge as $b) {
			$leser->holen('d', $b['id']);
		}
		return [$gezaehlt[0], $gezaehlt[1] / array_sum(array_column($folge, 'laenge'))];
	}

	/** Große Blöcke zwischen den kleinen beenden das Vorauslesen nicht: Die kleinen kommen mit der Anfrage für den großen mit */
	public function testGemischteGroessenKostenKaumMehrAnfragenAlsDieGrossen(): void {
		for ($i = 0; $i < 400; $i++) {
			$this->datei(sprintf('alice/files/%03d.bin', $i), random_bytes($i % 8 === 7 ? 700000 : 9000));
		}
		$this->tag();
		$ids = $this->pdo->query("SELECT b.id, b.laenge FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE b.art = 'd' ORDER BY p.name, b.ab")->fetchAll();
		$gross = count(array_filter($ids, static fn (array $b): bool => $b['laenge'] > 262144));
		self::assertGreaterThan(40, $gross);
		[$anfragen, $faktor] = $this->laden($ids);
		self::assertLessThan($gross + 20, $anfragen);
		self::assertLessThan(1.05, $faktor, 'nichts doppelt');
		// Dieselbe kleine Datei in jedem Ordner
		$klein = array_values(array_filter($ids, static fn (array $b): bool => $b['laenge'] < 20000));
		$folge = [];
		foreach (array_slice($klein, 100, 200) as $b) {
			$folge[] = $klein[0];
			$folge[] = $b;
		}
		[$einmal] = $this->laden(array_slice($klein, 100, 200));
		[$anfragen] = $this->laden($folge);
		self::assertLessThan($einmal + 5, $anfragen);
	}

	/** Nach einer frischen Sicherung liegen kleine Dateien hintereinander, nach Monaten verstreut. Geladen wird in beiden Fällen kaum mehr als gebraucht. */
	public function testKleineBloeckeLadenNichtDasVielfache(): void {
		for ($i = 0; $i < 400; $i++) {
			$this->datei(sprintf('alice/files/%03d.bin', $i), random_bytes(8000));
		}
		$this->tag();
		$ids = $this->pdo->query("SELECT b.id, b.laenge FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE b.art = 'd' ORDER BY p.name, b.ab")->fetchAll();
		self::assertGreaterThan(400, count($ids));
		[$anfragen, $faktor] = $this->laden($ids);
		self::assertLessThan(20, $anfragen, 'hintereinander: große Stücke');
		self::assertLessThan(1.2, $faktor);
		// Jeder zwanzigste, und zwar abwechselnd von vorn und von hinten
		$verstreut = array_values(array_filter($ids, static fn (int $i): bool => $i % 20 === 0, ARRAY_FILTER_USE_KEY));
		$folge = [];
		while ($verstreut !== []) {
			$folge[] = array_shift($verstreut);
			if ($verstreut !== []) {
				$folge[] = array_pop($verstreut);
			}
		}
		[, $faktor] = $this->laden($folge);
		self::assertLessThan(12, $faktor, 'verstreut: nicht je Block 1 MiB');
	}

	/** Am Ziel fehlt das Ende eines Packs: Was davor liegt, kommt trotzdem, auch wenn das Vorauslesen über das Ende hinausginge */
	public function testAbgeschnittenerPackGibtHerWasDaIst(): void {
		for ($i = 0; $i < 70; $i++) {
			$this->datei(sprintf('alice/files/%03d.bin', $i), random_bytes(8000));
		}
		$this->tag();
		$ids = $this->pdo->query("SELECT b.id, b.ab, b.laenge, p.name FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE b.art = 'd' ORDER BY p.name, b.ab")->fetchAll();
		$letzter = $ids[array_key_last($ids)];
		$pack = Namen::pack($letzter['name']);
		$ganz = $this->ziel->dateien[$pack];
		foreach ([0, 1] as $fehlt) {
			$this->ziel->dateien[$pack] = substr($ganz, 0, $letzter['ab'] + $letzter['laenge'] - $fehlt);
			self::assertLessThan(strlen($ganz), strlen($this->ziel->dateien[$pack]));
			$this->neuerProzess();
			$leser = $this->dienst(PackLeser::class);
			$weg = [];
			foreach ($ids as $b) {
				try {
					$leser->holen('d', $b['id']);
				} catch (AblageFehler $e) {
					self::assertSame(AblageFehler::BLOCK_FEHLT, $e->getMessage());
					$weg[] = $b['id'];
				}
			}
			self::assertSame($fehlt === 0 ? [] : [$letzter['id']], $weg);
		}
	}

	/** Im Browser: Der Index ist groß und der Speicher langsam. Nach 20 Sekunden kommt ein Satz statt eines Abbruchs, und beim nächsten Klick geht es weiter. */
	public function testLesenImWebHatEineGrenze(): void {
		for ($i = 0; $i < 12; $i++) {
			$this->tag();
		}
		$id = $this->pdo->query("SELECT id FROM ks_block WHERE art = 'd' LIMIT 1")->fetchColumn();
		$this->dienst(Blockregister::class)->leeren();
		$langsam = function () use (&$langsam): void {
			Wanduhr::$vergangen += 8;
			$this->ziel->beiAufruf = [1, $langsam];
		};
		$versuche = 0;
		do {
			$this->neuerProzess();
			$this->ziel->beiAufruf = [1, $langsam];
			$leser = new class($this->dienst(AblageZugang::class), $this->dienst(Blockregister::class), $this->dienst(Verzeichnis::class)) extends PackLeser {
				protected function imWeb(): bool {
					return true;
				}
			};
			$vorher = Wanduhr::$vergangen;
			$da = null;
			try {
				$da = $leser->holen('d', (string)$id);
			} catch (LaufFehler $e) {
				self::assertSame(LaufFehler::VERZEICHNIS, $e->getMessage());
			}
			self::assertLessThan(60, Wanduhr::$vergangen - $vorher);
		} while ($da === null && ++$versuche < 20);
		self::assertNotNull($da);
		self::assertGreaterThan(1, $versuche);
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		self::assertStringContainsString('Try again in a moment', Fehlertext::text($l, LaufFehler::VERZEICHNIS));
	}
}
