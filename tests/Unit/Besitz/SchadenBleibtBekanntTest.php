<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Besitz;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\PackDatei;
use OCA\Komplettsicherung\Ablage\Schadensliste;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Command\Pruefen;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Dass ein Pack beschädigt ist, steht in keinem Index. Wer sein Verzeichnis neu aufbaut oder die Ablage übernimmt, muss es trotzdem wissen:
 * Sonst stützen sich neue Sicherungen auf den Pack, heißen vollständig und lassen sich nicht zurückholen.
 */
final class SchadenBleibtBekanntTest extends Mehrserver {
	private const X = 'daten/alice/files/x.bin';

	private string $schluessel = '';
	private string $x = '';
	/** Der Pack mit x.bin */
	private string $pack = '';
	/** Ein Stand, der x.bin braucht */
	private string $stand = '';

	protected function setUp(): void {
		parent::setUp();
		$this->regeln(60);
		$this->schluessel = $this->einrichten();
		$klein = str_starts_with($this->name(), 'testStirbt');
		$this->x = random_bytes($klein ? 30000 : 3000000);
		for ($i = 0; $i < ($klein ? 5 : 400); $i++) {
			$this->datei("alice/files/klein/$i.txt", random_bytes(300));
		}
		$this->morgen();
		$this->sichere();
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/x.bin', $this->x);
		$this->morgen();
		$this->stand = $this->sichere()['stand'];
		$neu = array_values(array_diff($this->ziel->namen('packs'), $vorher));
		usort($neu, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		$this->pack = $neu[0];
		// So viele Packs, dass die wöchentliche Stichprobe den beschädigten nicht zufällig trifft
		$this->morgen();
		for ($i = 0; $i < ($klein ? 3 : 12); $i++) {
			$this->datei("alice/files/n$i.bin", random_bytes(200));
			$this->jetzt += 60;
			$this->neuerProzess();
			$this->sichere();
		}
	}

	private function morgen(): void {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
	}

	private function kippen(): void {
		$wo = intdiv(strlen($this->x), 2);
		$this->ziel->dateien[$this->pack][$wo] = chr(ord($this->ziel->dateien[$this->pack][$wo]) ^ 1);
	}

	/** @param array<string, bool> $mit */
	private function pruefen(array $mit = []): int {
		$this->neuerProzess();
		$this->setzen(IFactory::class, $this->sprachen());
		$code = $this->dienst(Pruefen::class)->run(new ArrayInput($mit), new BufferedOutput());
		$this->neuerProzess();
		return $code;
	}

	/** @return list<string> */
	private function beschaedigt(): array {
		return $this->dienst(Konfig::class)->beschaedigteStaende();
	}

	private function zustand0(): int {
		return (int)$this->pdo->query("SELECT zustand FROM ks_lauf_pack WHERE name = '" . basename($this->pack) . "'")->fetchColumn();
	}

	private function zweiter(): void {
		$this->andere['a'] = $this->zustand();
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->einstellungen = [];
		$this->daten = $this->wurzel . '/daten-b';
		mkdir($this->daten);
		touch($this->daten . '/.ncdata');
		$this->system = ['datadirectory' => $this->daten, 'instanceid' => 'ocanders'] + $this->system;
		$this->neuerProzess();
		$this->wer = 'b';
		$this->dienst(AblageDienst::class)->verbinden($this->schluessel);
		$this->regeln(60);
		$this->datei('alice/files/anderes.txt', 'anderes');
	}

	/** @return array<string, array{\Closure(self): void, bool, bool}> */
	public static function neuaufbau(): array {
		$wege = [
			'nichts' => static fn () => null,
			'überholte Sicht' => static fn (self $t) => $t->dienst(Konfig::class)->merken('sicht_alt', 1),
			'übernommen' => static fn (self $t) => $t->dienst(Besitzwechsel::class)->bestaetigen($t->dienst(AblageDienst::class)->besitzstand()),
			'an Ort und Stelle zurückgeholt' => static function (self $t): void {
				$t->dienst(Blockregister::class)->leeren();
				$t->dienst(Konfig::class)->merken('sicht_alt', 1);
				$t->dienst(Konfig::class)->feldMerken('schaeden', []);
			},
			'Verzeichnis verloren' => static fn (self $t) => $t->dienst(Blockregister::class)->leeren(),
			'Index-Datei verloren' => static function (self $t): void {
				unset($t->ziel->dateien[$t->ziel->namen('index')[0]]);
			},
		];
		$aus = [];
		foreach ($wege as $name => $weg) {
			foreach ([false, true] as $fehlt) {
				foreach ([false, true] as $quelle) {
					$aus[$name . ($fehlt ? ', Pack fehlt' : ', Pack beschädigt') . ($quelle ? ', Datei noch da' : ', Datei weg')] = [$weg, $fehlt, $quelle];
				}
			}
		}
		return $aus;
	}

	/** @param \Closure(self): void $weg */
	#[DataProvider('neuaufbau')]
	public function testNachDemNeuaufbau(\Closure $weg, bool $fehlt, bool $quelle): void {
		if ($fehlt) {
			unset($this->ziel->dateien[$this->pack]);
		} else {
			$this->kippen();
		}
		if (!$quelle) {
			unlink($this->daten . '/alice/files/x.bin');
		}
		self::assertSame(1, $this->pruefen(['--alles' => true]));
		self::assertContains($this->stand, $this->beschaedigt());
		$weg($this);
		for ($t = 0; $t < 10; $t++) {
			$this->morgen();
			$e = $this->sichere();
			if ($quelle) {
				self::assertSame($this->x, $this->inhalt($e['stand'])[self::X], "Tag $t");
			} elseif (!$this->dienst(Konfig::class)->schadenOffen()) {
				self::assertContains($this->stand, $this->beschaedigt(), "Tag $t");
			}
		}
		self::assertFalse($this->dienst(Konfig::class)->schadenOffen());
		self::assertSame($quelle, !in_array($this->stand, $this->beschaedigt(), true));
	}

	/** @return array<string, array{string, bool}> */
	public static function listen(): array {
		return ['Liste da' => ['da', true], 'Liste fehlt' => ['fehlt', false], 'Liste unlesbar' => ['unlesbar', false], 'alte Liste auch noch da' => ['doppelt', true]];
	}

	/** Ein anderer Server übernimmt. Er erfährt es aus der Liste am Ziel; gibt es keine, liest er einmal alles. */
	#[DataProvider('listen')]
	public function testAndererServer(string $was, bool $ausDerListe): void {
		$vorher = $this->ziel->namen('schaeden');
		self::assertCount(1, $vorher, 'auch wenn alles heil ist');
		$alt = [$vorher[0] => $this->ziel->dateien[$vorher[0]]];
		$this->kippen();
		self::assertSame(1, $this->pruefen(['--alles' => true]));
		$liste = $this->ziel->namen('schaeden');
		self::assertCount(1, $liste);
		self::assertNotSame($vorher, $liste);
		self::assertStringNotContainsString(basename($this->pack), $this->ziel->dateien[$liste[0]]);
		match ($was) {
			'fehlt' => $this->ziel->dateien = array_diff_key($this->ziel->dateien, [$liste[0] => 1]),
			'unlesbar' => $this->ziel->dateien[$liste[0]][30] = chr(ord($this->ziel->dateien[$liste[0]][30]) ^ 1),
			'doppelt' => $this->ziel->dateien += $alt,
			default => null,
		};
		$this->zweiter();
		$this->morgen();
		$this->uebernehmen('b');
		// Dieselbe Datei gibt es auch hier. Weiß der neue Server vorher Bescheid, stützt er sich nicht auf den beschädigten Pack
		$this->datei('alice/files/x.bin', $this->x);
		$this->ziel->protokoll = [];
		$e = $this->sichere();
		self::assertSame($ausDerListe, !in_array('lesen ' . $this->ziel->namen('packs')[0], $this->ziel->protokoll, true));
		if ($ausDerListe) {
			self::assertSame($this->x, $this->inhalt($e['stand'])[self::X]);
		} else {
			self::assertContains($e['stand'], $this->beschaedigt());
			self::assertGreaterThan(0, $e['pruefung_fehler']);
		}
		self::assertSame(0, $this->dienst(Konfig::class)->merker('alles_lesen'));
		for ($t = 0; $t < 2; $t++) {
			$this->morgen();
			$e = $this->sichere();
			self::assertSame($this->x, $this->inhalt($e['stand'])[self::X]);
		}
		self::assertSame([], $this->beschaedigt());
		// Und dem Nächsten sagt er es auch
		self::assertCount(1, $this->ziel->namen('schaeden'));
	}

	/** Gleich nach der Übernahme, noch vor dem ersten Lauf: Etwas ist beschädigt, und wen es trifft, ist hier noch nicht geprüft. Heil heißt keiner. */
	public function testGleichNachDerUebernahmeGiltKeinerAlsHeil(): void {
		$gelistet = fn (string $feld): array => array_unique(array_column($this->dienst(Staende::class)->liste(), $feld));
		$this->zweiter();
		$this->uebernehmen('b');
		self::assertSame([[false], [false]], [$gelistet('beschaedigt'), $gelistet('ungeklaert')], 'ohne Schaden kein Alarm');
		$this->uebernehmen('a');
		$this->kippen();
		self::assertSame(1, $this->pruefen(['--alles' => true]));
		$this->uebernehmen('b');
		self::assertSame([[false], [true]], [$gelistet('beschaedigt'), $gelistet('ungeklaert')]);
		$this->sichere();
		self::assertContains($this->stand, $this->beschaedigt());
		self::assertSame([false], $gelistet('ungeklaert'));
	}

	/** Bis alles gelesen ist, wird nichts gelöscht, und ein Abbruch fängt nicht von vorn an. */
	public function testAllesLesenGehtNachDemAbbruchWeiter(): void {
		$this->kippen();
		foreach ($this->ziel->namen('schaeden') as $n) {
			unset($this->ziel->dateien[$n]);
		}
		$this->zweiter();
		$this->morgen();
		$this->uebernehmen('b');
		$this->regeln(1);
		$staende = $this->ziel->namen('staende');
		$this->bis(fn (): bool => (int)$this->pdo->query('SELECT COUNT(*) FROM ks_lauf_pack WHERE geprueft > 0')->fetchColumn() >= 5);
		self::assertSame([], array_diff($staende, $this->ziel->namen('staende')));
		self::assertSame([], $this->ziel->namen('schaeden'), 'solange er selbst nicht alles weiß, sagt er nichts');
		$gelesen = $this->pdo->query('SELECT name, geprueft FROM ks_lauf_pack WHERE geprueft > 0')->fetchAll(\PDO::FETCH_KEY_PAIR);
		$this->dienst(Laufdienst::class)->abbrechen();
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$this->jetzt += 600;
		$this->neuerProzess();
		$this->einstellungen['komplettsicherung/pruefung']['probe']['zeit'] = $this->jetzt;
		$this->sichere();
		$danach = $this->pdo->query('SELECT name, geprueft FROM ks_lauf_pack WHERE geprueft > 0')->fetchAll(\PDO::FETCH_KEY_PAIR);
		self::assertGreaterThan(count($gelesen), count($danach));
		self::assertSame($gelesen, array_intersect_key($danach, $gelesen), 'nicht noch einmal ganz gelesen');
		self::assertSame(0, $this->dienst(Konfig::class)->merker('alles_lesen'));
		self::assertContains($this->stand, $this->beschaedigt());
	}

	/** @return array<string, array{int}> */
	public static function uhren(): array {
		return ['Uhr geht richtig' => [0], 'Uhr ging am Anfang drei Jahre vor' => [3 * 365 * self::TAG]];
	}

	/** Bricht jeder Lauf nach einer Weile ab, kommt das Lesen trotzdem ans Ende: Beim Lesen vergeht Zeit, und kein Pack ist zweimal dran. */
	#[DataProvider('uhren')]
	public function testAllesLesenKommtInStueckenAnsEnde(int $vor): void {
		$this->kippen();
		foreach ($this->ziel->namen('schaeden') as $n) {
			unset($this->ziel->dateien[$n]);
		}
		$this->zweiter();
		$this->morgen();
		$this->uebernehmen('b');
		// Beim ersten Lauf ging die Uhr vielleicht falsch; einmal von vorn ist dann in Ordnung
		$this->jetzt += $vor;
		$gelesen = [];
		$laeufe = 0;
		do {
			$dieser = 0;
			$this->ziel->beimLesen = function (string $name) use (&$gelesen, &$dieser): void {
				$this->jetzt += 5;
				if (in_array(PackDatei::class . '::pruefen', array_map(static fn (array $z): string => ($z['class'] ?? '') . '::' . $z['function'], debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)), true)) {
					$dieser++;
					$gelesen[$name] = ($gelesen[$name] ?? 0) + 1;
				}
			};
			$id = $this->bis(function (string $z) use (&$dieser): bool {
				$offen = $this->dienst(Konfig::class)->merker('alles_lesen');
				return $z === 'fertig' || ($dieser >= 4 && $offen > 0);
			});
			if ($this->dienst(Laufablage::class)->lesen($id)['beendet'] === null) {
				$this->dienst(Laufdienst::class)->abbrechen();
				$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			}
			if ($vor > 0) {
				$this->jetzt -= $vor;
				$vor = 0;
				$gelesen = [];
			}
			$this->jetzt += 600;
			$this->neuerProzess();
			self::assertLessThan(20, ++$laeufe, 'fängt immer wieder von vorn an');
		} while ($this->dienst(Konfig::class)->merker('alles_lesen') !== 0);
		self::assertGreaterThan(3, $laeufe);
		self::assertSame([], array_filter($gelesen, static fn (int $n): bool => $n > 1));
		self::assertContains($this->stand, $this->beschaedigt());
	}

	/** Passt die neue Liste nicht hin, geht auch die alte weg: Dann weiß der Nächste wenigstens, dass er nichts weiß. */
	public function testKeineListeIstBesserAlsEineFalsche(): void {
		$this->kippen();
		$this->ziel->grenze = $this->ziel->belegt() - strlen($this->ziel->dateien[$this->ziel->namen('schaeden')[0]]);
		self::assertSame(1, $this->pruefen(['--alles' => true]));
		self::assertSame([], $this->ziel->namen('schaeden'));
		$this->ziel->grenze = null;
		$this->morgen();
		$this->sichere();
		self::assertCount(1, $this->ziel->namen('schaeden'), 'sobald wieder Platz ist, steht es dort');
	}

	/** Beim Nur-Anhängen bleibt jede alte Liste liegen. Es gilt die neueste, auch wenn zwei in derselben Sekunde entstanden sind. */
	public function testNurAnhaengen(): void {
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
		$this->kippen();
		$this->pruefen(['--alles' => true]);
		foreach ([Blockregister::OK, Blockregister::BESCHAEDIGT, Blockregister::OK, Blockregister::BESCHAEDIGT] as $zustand) {
			$this->dienst(Blockregister::class)->packZustand(basename($this->pack), $zustand);
			$this->dienst(Schadensliste::class)->schreiben();
		}
		self::assertCount(6, $this->ziel->namen('schaeden'));
		$this->zweiter();
		$this->morgen();
		$this->uebernehmen('b');
		$this->sichere();
		self::assertSame(Blockregister::BESCHAEDIGT, $this->zustand0());
		self::assertContains($this->stand, $this->beschaedigt());
	}

	/** Stand der Pack schon zum Löschen an und bleibt dann doch, ist er danach nicht plötzlich heil. */
	public function testZurueckgenommenesLoeschenMachtNichtHeil(): void {
		$this->kippen();
		$this->pruefen(['--alles' => true]);
		$this->pdo->exec("UPDATE ks_lauf_pack SET vorgemerkt = 5 WHERE name = '" . basename($this->pack) . "'");
		$register = $this->dienst(Blockregister::class);
		$register->vormerken(987654, $this->jetzt, 10);
		self::assertSame(Blockregister::WEG, $this->zustand0());
		self::assertArrayHasKey(basename($this->pack), $register->schadhafte(10));
		$register->loeschenZuruecknehmen();
		self::assertSame(Blockregister::BESCHAEDIGT, $this->zustand0());
	}

	/** @return array<string, array{string, string}> */
	public static function tode(): array {
		$aus = [];
		foreach (['Prüfung' => 'pruefen', 'neue Sicht' => 'sicht', 'Übernahme mit Liste' => 'liste', 'Übernahme ohne Liste' => 'ohne'] as $a => $wann) {
			foreach (['vor der Wirkung' => 'ziel', 'nach der Wirkung' => 'danach', 'Datenbank' => 'db'] as $b => $was) {
				$aus["$a, $b"] = [$wann, $was];
			}
		}
		return $aus;
	}

	/** Der Prozess stirbt an jeder Stelle: beim Finden des Schadens, beim Neuaufbau und im ersten Lauf nach der Übernahme. Vergessen ist er danach nie. */
	#[DataProvider('tode')]
	public function testStirbtUeberall(string $wann, string $was): void {
		$this->kippen();
		unlink($this->daten . '/alice/files/x.bin');
		if ($wann !== 'pruefen') {
			self::assertSame(1, $this->pruefen(['--alles' => true]));
		}
		if ($wann === 'liste' || $wann === 'ohne') {
			if ($wann === 'ohne') {
				$this->ziel->dateien = array_diff_key($this->ziel->dateien, array_flip($this->ziel->namen('schaeden')));
			}
			$this->zweiter();
			$this->morgen();
			$this->uebernehmen('b');
		} elseif ($wann === 'sicht') {
			$this->dienst(Konfig::class)->merken('sicht_alt', 1);
		}
		$this->morgen();
		$fest = [$this->pdo, $this->einstellungen, $this->ziel->dateien, $this->jetzt];
		$sprung = getenv('KS_JEDE_STELLE') === '1' ? 1 : ($was === 'db' ? 23 : 13);
		for ($n = 1; ; $n += $sprung) {
			[$db, $this->einstellungen, $this->ziel->dateien, $this->jetzt] = $fest;
			$datei = $this->wurzel . '/db-' . bin2hex(random_bytes(4));
			$db->exec("VACUUM INTO '$datei'");
			$this->pdo = new \PDO('sqlite:' . $datei, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
			$this->neuerProzess();
			$this->setzen(IFactory::class, $this->sprachen());
			if ($was === 'db') {
				$this->dbTodBei = $n;
			} else {
				$this->ziel->todBei = $n;
				$this->ziel->todDanach = $was === 'danach';
			}
			try {
				if ($wann === 'pruefen') {
					$this->dienst(Pruefen::class)->run(new ArrayInput(['--alles' => true]), new BufferedOutput());
				} else {
					$this->dienst(Laufdienst::class)->sichern('occ');
					$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
				}
			} catch (Tod) {
			}
			$tot = $this->ziel->leben->tot;
			$this->neuerProzess();
			$offen = $this->dienst(Laufablage::class)->offen();
			if ($offen !== null) {
				$this->zuEnde($offen['id']);
			}
			if ($wann === 'pruefen') {
				$this->pruefen(['--alles' => true]);
			}
			// Der Nächste baut alles aus dem Ziel auf und muss es auch von dort wissen
			for ($t = 0; $t < 2; $t++) {
				$this->morgen();
				$this->dienst(Blockregister::class)->leeren();
				$this->dienst(Konfig::class)->feldMerken('schadensliste', []);
				$this->dienst(Konfig::class)->merken('sicht_alt', 1);
				$this->sichere();
				self::assertContains($this->stand, $this->beschaedigt(), "Stelle $n, Tag $t");
			}
			$this->datei('alice/files/x.bin', $this->x);
			$this->morgen();
			self::assertSame($this->x, $this->inhalt($this->sichere()['stand'])[self::X], "Stelle $n");
			unlink($this->daten . '/alice/files/x.bin');
			unlink($datei);
			if (!$tot) {
				break;
			}
		}
		self::assertGreaterThan($was === 'db' ? 20 : 10, $n);
	}

	/** Wer die Ablage nur liest, schreibt keine Liste, behält aber, was er fand. */
	public function testWerNurLiestSchreibtNichts(): void {
		$this->zweiter();
		$this->morgen();
		$this->kippen();
		$da = $this->ziel->dateien;
		self::assertSame(1, $this->pruefen(['--alles' => true]));
		self::assertSame($da, $this->ziel->dateien);
		self::assertSame(1, $this->pruefen(), 'und beim nächsten Mal weiß er es noch');
	}
}
