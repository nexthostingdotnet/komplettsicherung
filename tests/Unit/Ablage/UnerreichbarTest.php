<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackLeser;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Unerreichbar;
use OCA\Komplettsicherung\Ablage\Verweisgang;
use OCA\Komplettsicherung\Command\Pruefen;
use OCA\Komplettsicherung\Krypto\Umschlag;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Ein Verzeichnis ist nicht lesbar oder ein Stand verschwunden: Erst wartet das Löschen, dann geht es weiter, und nichts, was noch erreichbar ist, geht verloren. */
final class UnerreichbarTest extends Mehrserver {
	private const VERLOREN = 'daten/alice/files/ordner/verloren.bin';
	private const BLEIBT = 'daten/alice/files/bleibt.bin';

	/** Der alte Stand, der nach den Regeln noch lange bleibt */
	private string $stand = '';
	/** Pack mit dem Verzeichnis „ordner“ und anderen, aber ohne Dateien */
	private string $pack = '';
	/** Pack mit verloren.bin */
	private string $unten = '';
	private string $bleibt = '';
	private string $verloren = '';
	private int $tage = 0;

	/** Ein Stand, dessen Dateien es in der Quelle nicht mehr gibt. Danach sieben neuere. */
	private function aufbauen(bool $zwei = false): void {
		// Der alte Stand ist der letzte im Dezember
		$this->jetzt += ($zwei ? 4 : 5) * self::TAG;
		$this->regeln(60);
		$this->einrichten();
		$this->datei('alice/files/k.txt', 'k');
		$this->morgen();
		$this->sichere();
		$this->bleibt = random_bytes(300000);
		$this->verloren = random_bytes(300000);
		$this->datei('alice/files/bleibt.bin', $this->bleibt);
		$this->morgen();
		$this->sichere();
		if ($zwei) {
			$this->datei('alice/files/zwei/x.bin', random_bytes(300000));
			$this->morgen();
			$this->sichere();
		}
		$this->datei('alice/files/ordner/verloren.bin', $this->verloren);
		$this->morgen();
		$this->stand = $this->sichere()['stand'];
		$this->pack = $this->ort($this->ordner($this->stand));
		$this->unten = $this->ort($this->eintrag($this->ordner($this->stand), 'verloren.bin')['bloecke'][0]);
		self::assertNotSame($this->pack, $this->unten);
		unlink($this->daten . '/alice/files/ordner/verloren.bin');
		unlink($this->daten . '/alice/files/bleibt.bin');
		if ($zwei) {
			unlink($this->daten . '/alice/files/zwei/x.bin');
		}
		// Monatsstand wie der alte, sonst nur die letzten Tage
		$this->einstellungen['komplettsicherung/aufbewahren_tage'] = 4;
		$this->einstellungen['komplettsicherung/aufbewahren_monate'] = 6;
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			if ($s < $this->stand) {
				$this->dienst(Laufablage::class)->standWeg([$s]);
				$this->dienst(Staende::class)->loeschen($s);
			}
		}
		for ($i = 0; $i < 7; $i++) {
			$this->tag();
		}
		self::assertContains('staende/' . $this->stand, $this->ziel->namen('staende'));
	}

	private function morgen(): void {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
	}

	/** Ein Tag mit einer geänderten Datei. @return string|null Fehler */
	private function tag(): ?string {
		$this->datei('alice/files/taeglich.bin', random_bytes(200000), 1000000000 + ++$this->tage);
		$this->morgen();
		$fehler = $this->versuche();
		$this->neuerProzess();
		return $fehler;
	}

	private function ort(string $block): string {
		return Namen::pack($this->dienst(Blockregister::class)->finden($block)['pack'] ?? '');
	}

	/** @return array<string, mixed> */
	private function eintrag(string $baum, string $name): array {
		foreach ($this->dienst(BaumLeser::class)->eintraege($baum) as $e) {
			if ($e['name'] === $name) {
				return $e;
			}
		}
		self::fail($name);
	}

	private function ordner(string $stand, string $name = 'ordner'): string {
		$b = $this->dienst(Staende::class)->lesen($stand)['wurzeln']['daten']['baum'];
		foreach (array_filter(['alice', 'files', $name]) as $n) {
			$b = $this->eintrag($b, $n)['baum'];
		}
		return $b;
	}

	private function kippen(string $datei, int $wo): void {
		$this->ziel->dateien[$datei][$wo] = chr(ord($this->ziel->dateien[$datei][$wo]) ^ 1);
	}

	/** Nur dieses eine Verzeichnis ist nicht mehr zu entschlüsseln */
	private function ordnerKippen(): string {
		$heil = $this->ziel->dateien[$this->pack];
		$this->kippen($this->pack, ($this->dienst(Blockregister::class)->finden($this->ordner($this->stand))['ab'] ?? 0) + 30);
		$this->neuerProzess();
		return $heil;
	}

	/** @param array<string, bool|string> $mit @return array{int, string} */
	private function pruefen(array $mit = []): array {
		$this->neuerProzess();
		$this->setzen(IFactory::class, $this->sprachen());
		$aus = new BufferedOutput();
		$code = $this->dienst(Pruefen::class)->run(new ArrayInput($mit), $aus);
		$this->neuerProzess();
		return [$code, $aus->fetch()];
	}

	/** @return array<string, string> alles, was sich in diesem Stand noch lesen lässt */
	private function lesbares(string $stand): array {
		$aus = [];
		$gehen = function (string $baum, string $pfad) use (&$gehen, &$aus): void {
			try {
				foreach ($this->dienst(BaumLeser::class)->eintraege($baum) as $e) {
					if ($e['baum'] !== null) {
						$gehen($e['baum'], $pfad . '/' . $e['name']);
						continue;
					}
					try {
						$aus[$pfad . '/' . $e['name']] = implode('', array_map(fn (string $b): string => $this->dienst(PackLeser::class)->holen('d', $b), $e['bloecke']));
					} catch (AblageFehler) {
					}
				}
			} catch (AblageFehler) {
			}
		};
		foreach ($this->dienst(Staende::class)->lesen($stand)['wurzeln'] as $k => $w) {
			$gehen($w['baum'], (string)$k);
		}
		return $aus;
	}

	/** @return list<string> */
	private function beschaedigt(): array {
		return $this->dienst(Konfig::class)->beschaedigteStaende();
	}

	private function gesperrtBis(): ?int {
		return $this->dienst(Unerreichbar::class)->gesperrte()[$this->stand] ?? null;
	}

	/** Alle anderen Stände sind ganz zu lesen, und im alten alles, was erreichbar ist. */
	private function sonstAllesDa(): void {
		$this->neuerProzess();
		self::assertSame($this->bleibt, $this->lesbares($this->stand)[self::BLEIBT] ?? null);
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			if ($s !== $this->stand) {
				self::assertNotSame([], $this->inhalt($s));
			}
		}
	}

	/** Während der Frist wird nichts gelöscht, danach nur, was niemand mehr finden kann. Der Stand bleibt beschädigt gemeldet, mit Datum und Frist. */
	public function testErstWartenDannNurUnerreichbaresLoeschen(): void {
		$this->aufbauen();
		$this->ordnerKippen();
		[$code, $text] = $this->pruefen(['--alles' => true]);
		self::assertSame(1, $code);
		$bis = $this->jetzt + Unerreichbar::FRIST;
		self::assertSame($bis, $this->gesperrtBis(), 'ab dem ersten Melden');
		self::assertStringContainsString($this->stand, $text);
		self::assertMatchesRegularExpression('/Until ' . date('Y-m-d', $bis) . '/', $text);
		$packs = $this->ziel->namen('packs');
		while ($this->jetzt + self::TAG < $bis) {
			self::assertNull($this->tag());
			self::assertSame([], array_diff($packs, $this->ziel->namen('packs')));
			self::assertSame($bis, $this->gesperrtBis(), 'die Frist verschiebt sich nicht');
			self::assertContains($this->stand, $this->beschaedigt());
		}
		$p = $this->dienst(Konfig::class)->pruefung()['staende'];
		self::assertSame([['id' => $this->stand, 'zeit' => Namen::standZeit($this->stand), 'bis' => $bis, 'weg' => false]], $p['gesperrt']);
		for ($i = 0; $i < 22; $i++) {
			self::assertNull($this->tag());
		}
		self::assertNull($this->gesperrtBis());
		self::assertArrayNotHasKey($this->unten, $this->ziel->dateien);
		self::assertArrayHasKey($this->pack, $this->ziel->dateien, 'vielleicht lässt sich daraus noch etwas retten');
		self::assertContains($this->stand, $this->beschaedigt());
		self::assertContains('staende/' . $this->stand, $this->ziel->namen('staende'));
		$this->sonstAllesDa();
	}

	/** @return array<string, array{string, int}> */
	public static function lagen(): array {
		$aus = [];
		foreach (['ordner', 'stand unlesbar', 'stand weg', 'stand verschwiegen', 'pack weg'] as $was) {
			$aus[$was] = [$was, 700000];
			$aus[$was . ', kein Byte frei'] = [$was, 0];
		}
		return $aus;
	}

	/** Auch wenn der Speicher darüber vollläuft, kommt er von selbst wieder frei. */
	#[DataProvider('lagen')]
	public function testVollesZielKommtVonSelbstWiederFrei(string $was, int $luft): void {
		$this->aufbauen();
		$stand = 'staende/' . $this->stand;
		match ($was) {
			'ordner' => $this->ordnerKippen(),
			'stand unlesbar' => $this->kippen($stand, 50),
			'stand weg' => $this->ziel->dateien = array_diff_key($this->ziel->dateien, [$stand => 1]),
			'stand verschwiegen' => $this->ziel->verschwiegen[$stand] = true,
			'pack weg' => $this->ziel->dateien = array_diff_key($this->ziel->dateien, [$this->pack => 1]),
		};
		$this->ziel->grenze = $this->ziel->belegt() + $luft;
		$voll = $reihe = 0;
		for ($i = 0; $i < 60; $i++) {
			$fehler = $this->tag();
			self::assertContains($fehler, [null, 'voll']);
			$voll += $fehler === null ? 0 : 1;
			$reihe = $fehler === null ? 0 : $reihe + 1;
			// Der Platz ist knapp: Was wegkommt, wartet auch sonst eine Woche
			self::assertLessThanOrEqual($i < 25 ? 25 : 8, $reihe, "Tag $i: bleibt voll");
		}
		self::assertGreaterThan(0, $voll);
		if ($was === 'stand verschwiegen') {
			self::assertSame([$this->bleibt, $this->verloren], [$this->inhalt($this->stand)[self::BLEIBT], $this->inhalt($this->stand)[self::VERLOREN]]);
			return;
		}
		$alles = $this->pruefen();
		self::assertSame(1, $alles[0], 'gemeldet bleibt es');
		if ($was !== 'stand weg' && $was !== 'stand unlesbar') {
			self::assertContains($this->stand, $this->beschaedigt());
			if ($was === 'ordner') {
				$this->sonstAllesDa();
			}
		}
	}

	/** @return array<string, array{bool}> */
	public static function wieder(): array {
		return ['in der Frist' => [true], 'nach der Frist' => [false]];
	}

	/** Der Admin holt den Pack aus dem Papierkorb zurück. In der Frist ist danach alles gut. Später bleibt der Stand beschädigt, denn darunter fehlt jetzt etwas. */
	#[DataProvider('wieder')]
	public function testPackKommtWieder(bool $rechtzeitig): void {
		$this->aufbauen();
		$heil = $this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		$tage = $rechtzeitig ? 13 : 34;
		for ($i = 0; $i < $tage; $i++) {
			self::assertNull($this->tag());
		}
		$this->ziel->dateien[$this->pack] = $heil;
		$this->neuerProzess();
		if ($rechtzeitig) {
			self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
			self::assertSame([], $this->beschaedigt());
			self::assertSame($this->verloren, $this->inhalt($this->stand)[self::VERLOREN]);
			return;
		}
		$gelistet = fn (): array => array_column($this->dienst(Staende::class)->liste(), 'beschaedigt', 'id');
		self::assertTrue($gelistet()[$this->stand]);
		self::assertSame(1, $this->pruefen(['--alles' => true])[0]);
		self::assertTrue($gelistet()[$this->stand]);
		for ($i = 0; $i < 10; $i++) {
			self::assertNull($this->tag());
			self::assertTrue($gelistet()[$this->stand], "Tag $i");
		}
		self::assertArrayNotHasKey(self::VERLOREN, $this->lesbares($this->stand));
		// Wird die Datei jetzt wieder gesichert, ist auch der alte Stand wieder ganz, und erst dann gilt er als heil
		$this->datei('alice/files/ordner/verloren.bin', $this->verloren);
		for ($i = 0; $i < 9; $i++) {
			self::assertNull($this->tag());
		}
		self::assertFalse($gelistet()[$this->stand]);
		self::assertSame($this->verloren, $this->inhalt($this->stand)[self::VERLOREN]);
		self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
	}

	/** Ein verschwundener oder unlesbarer Stand liegt nach der Frist wieder da: Er gilt sofort als beschädigt, nicht erst nach dem nächsten Durchgang. */
	#[DataProvider('verschwinden')]
	public function testStandKommtNachDerFristWieder(bool $weg): void {
		$this->aufbauen();
		$datei = 'staende/' . $this->stand;
		$heil = $this->ziel->dateien[$datei];
		if ($weg) {
			unset($this->ziel->dateien[$datei]);
		} else {
			$this->kippen($datei, 50);
		}
		for ($i = 0; $i < 34; $i++) {
			self::assertNull($this->tag());
		}
		self::assertArrayNotHasKey($this->unten, $this->ziel->dateien);
		$this->ziel->dateien[$datei] = $heil;
		$this->neuerProzess();
		$gelistet = fn (): bool => array_column($this->dienst(Staende::class)->liste(), 'beschaedigt', 'id')[$this->stand];
		self::assertTrue($gelistet());
		self::assertNull($this->tag());
		self::assertContains($this->stand, $this->beschaedigt());
		self::assertTrue($gelistet());
		self::assertSame(1, $this->pruefen()[0]);
	}

	/** Nach der Frist hat der Admin den verschwundenen Stand abgeschrieben. Dann liegt er doch wieder da: Der nächste Lauf sieht nach und meldet ihn. */
	public function testVergessenerStandKommtWieder(): void {
		$this->aufbauen();
		$datei = 'staende/' . $this->stand;
		$heil = $this->ziel->dateien[$datei];
		unset($this->ziel->dateien[$datei]);
		self::assertNull($this->tag());
		self::assertSame(1, preg_match('/--bestaetigen=([0-9a-f]{16})/', $this->pruefen(['--fehlende-vergessen' => true])[1], $m));
		$this->pruefen(['--fehlende-vergessen' => true, '--bestaetigen' => $m[1]]);
		for ($i = 0; $i < 20; $i++) {
			self::assertNull($this->tag());
		}
		self::assertArrayNotHasKey($this->unten, $this->ziel->dateien);
		$this->ziel->dateien[$datei] = $heil;
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = $this->jetzt;
		self::assertNull($this->tag());
		self::assertContains($this->stand, $this->beschaedigt());
		// Und danach geht nicht jeden Tag alles von vorn los
		self::assertNull($this->tag());
		$epoche = $this->einstellungen['komplettsicherung/gc_epoche'];
		self::assertNull($this->tag());
		self::assertSame($epoche, $this->einstellungen['komplettsicherung/gc_epoche']);
		unset($this->ziel->dateien[$datei]);
		self::assertNull($this->tag());
		self::assertNotNull($this->gesperrtBis(), 'er wird wieder erwartet');
	}

	/** Der Lauf brach ab, nachdem sein Stand geschrieben war. Der Stand gilt, und verschwindet er, hat auch er seine Frist. */
	public function testStandEinesAbgebrochenenLaufsVerschwindet(): void {
		$this->aufbauen();
		$this->pdo->prepare("UPDATE ks_lauf SET zustand = 'abgebrochen' WHERE stand_name = ?")->execute([$this->stand]);
		unset($this->ziel->dateien['staende/' . $this->stand]);
		for ($i = 0; $i < 14; $i++) {
			self::assertNull($this->tag());
			self::assertArrayHasKey($this->unten, $this->ziel->dateien, "Tag $i");
			self::assertArrayHasKey($this->stand, $this->dienst(Unerreichbar::class)->gesperrte(), "Tag $i");
		}
		for ($i = 0; isset($this->ziel->dateien[$this->unten]); $i++) {
			self::assertNull($this->tag());
			self::assertLessThan(20, $i);
		}
	}

	/** Ein abgeschriebener Stand liegt wieder da, und was nur er brauchte, ist weg. Bevor nachgesehen ist, geht seinetwegen kein heiler. */
	public function testWiedergekommenerZaehltNochNichtAlsHeil(): void {
		$this->aufbauen();
		$neuester = $this->dienst(Staende::class)->namen()[0];
		$datei = 'staende/' . $neuester;
		$heil = $this->ziel->dateien[$datei];
		$pack = $this->ort($this->eintrag($this->ordner($neuester, ''), 'taeglich.bin')['bloecke'][0]);
		unset($this->ziel->dateien[$datei], $this->ziel->dateien[$pack]);
		$this->dienst(Konfig::class)->merken('sicht_alt', 1);
		self::assertNull($this->tag());
		$this->ziel->dateien[$datei] = $heil;
		$this->regeln(1);
		for ($i = 0; $i < 3; $i++) {
			self::assertNull($this->tag());
			self::assertGreaterThanOrEqual(3, count(array_diff($this->dienst(Staende::class)->namen(), [$neuester])), "Tag $i");
		}
	}

	/** @return array<string, array{bool}> */
	public static function anhaengen(): array {
		return ['mit Löschen' => [false], 'nur anhängen' => [true]];
	}

	/** Wie eben, und der Lauf, der nachsieht, stirbt an jeder Stelle: Der nächste hält den Stand trotzdem nicht für geprüft. */
	#[DataProvider('anhaengen')]
	public function testStirbtBeimNachsehen(bool $nurAnhaengen): void {
		$this->aufbauen();
		$neuester = $this->dienst(Staende::class)->namen()[0];
		$datei = 'staende/' . $neuester;
		$heil = $this->ziel->dateien[$datei];
		$pack = $this->ort($this->eintrag($this->ordner($neuester, ''), 'taeglich.bin')['bloecke'][0]);
		unset($this->ziel->dateien[$datei], $this->ziel->dateien[$pack]);
		$this->dienst(Konfig::class)->merken('sicht_alt', 1);
		self::assertNull($this->tag());
		self::assertNull($this->tag());
		$this->ziel->dateien[$datei] = $heil;
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = $nurAnhaengen;
		$this->regeln(1);
		$this->morgen();
		$fest = [$this->pdo, $this->einstellungen, $this->ziel->dateien, $this->jetzt];
		for ($n = 1, $tot = true; $tot; $n += getenv('KS_JEDE_STELLE') === '1' ? 1 : 5) {
			[$db, $this->einstellungen, $this->ziel->dateien, $this->jetzt] = $fest;
			$sicherung = $this->wurzel . '/db-' . bin2hex(random_bytes(4));
			$db->exec("VACUUM INTO '$sicherung'");
			$this->pdo = new \PDO('sqlite:' . $sicherung, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
			$this->neuerProzess();
			$this->dbTodBei = $n;
			try {
				$this->versuche();
			} catch (Tod) {
			}
			$tot = $this->ziel->leben->tot;
			$this->neuerProzess();
			$offen = $this->dienst(Laufablage::class)->offen();
			if ($offen !== null) {
				$this->zuEnde($offen['id']);
			} elseif ($tot) {
				// Er starb, bevor es losging
				self::assertNull($this->versuche());
			}
			$staende = $this->dienst(Staende::class)->namen();
			self::assertSame([], array_diff(array_intersect([$neuester], $staende), $this->beschaedigt()), "Stelle $n");
			self::assertGreaterThanOrEqual(3, count(array_diff($staende, [$neuester])), "Stelle $n");
			unlink($sicherung);
		}
	}

	/** Die Frist ist um, gelöscht wird über mehrere Tage. Nach dem ersten taucht der Stand wieder auf: Was noch da ist, bleibt. */
	public function testStandKommtMittenImLoeschenWieder(): void {
		$this->aufbauen();
		$this->beimMerken['gc_menge'] = static fn (int $w): int => $w === 0 ? 0 : 1;
		$datei = 'staende/' . $this->stand;
		$heil = $this->ziel->dateien[$datei];
		$bleibt = $this->ort($this->eintrag($this->eintrag($this->eintrag($this->dienst(Staende::class)->lesen($this->stand)['wurzeln']['daten']['baum'], 'alice')['baum'], 'files')['baum'], 'bleibt.bin')['bloecke'][0]);
		unset($this->ziel->dateien[$datei]);
		for ($i = 0; isset($this->ziel->dateien[$bleibt], $this->ziel->dateien[$this->unten]); $i++) {
			self::assertNull($this->tag());
			self::assertLessThan(40, $i);
		}
		self::assertSame(1, $this->einstellungen['komplettsicherung/gc_rest']);
		$noch = array_intersect([$bleibt, $this->unten], $this->ziel->namen('packs'));
		self::assertCount(1, $noch);
		$this->ziel->dateien[$datei] = $heil;
		for ($i = 0; $i < 20; $i++) {
			self::assertNull($this->tag());
			self::assertContains($this->stand, $this->beschaedigt());
		}
		self::assertSame([], array_diff($noch, $this->ziel->namen('packs')));
	}

	/** @return array<string, array{bool, bool}> */
	public static function entschieden(): array {
		return ['beschädigt' => [false, false], 'fehlt' => [true, false], 'beschädigt, vorher geprüft' => [false, true], 'fehlt, vorher geprüft' => [true, true]];
	}

	/** Über das Löschen ist entschieden, aber das erste misslingt. Dann holt der Admin das Verzeichnis aus dem Papierkorb: Nichts davon geht mehr verloren. */
	#[DataProvider('entschieden')]
	public function testVerzeichnisKommtVorDemErstenLoeschenWieder(bool $fehlt, bool $geprueft): void {
		$this->aufbauen();
		$heil = $this->ziel->dateien[$this->pack];
		if ($fehlt) {
			unset($this->ziel->dateien[$this->pack]);
		} else {
			$this->ordnerKippen();
		}
		$this->pruefen(['--alles' => true]);
		$this->beimMerken['gc_rest'] = function (int $w): int {
			if ($w === 1 && isset($this->dienst(Blockregister::class)->zuLoeschen()[basename($this->unten)])) {
				$this->ziel->fehler = ZielFehler::RECHTE;
				$this->ziel->fehlerZahl = PHP_INT_MAX;
			}
			return $w;
		};
		for ($i = 0; $this->ziel->fehlerZahl === 0; $i++) {
			$this->tag();
			self::assertLessThan(40, $i);
		}
		$this->beimMerken = [];
		$this->ziel->fehlerZahl = 0;
		$this->dienst(Laufdienst::class)->abbrechen();
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame(1, $this->einstellungen['komplettsicherung/gc_rest']);
		self::assertArrayHasKey($this->unten, $this->ziel->dateien);
		$this->ziel->dateien[$this->pack] = $heil;
		if ($geprueft) {
			self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
		}
		for ($i = 0; $i < 20; $i++) {
			self::assertNull($this->tag());
		}
		self::assertSame($this->verloren, $this->inhalt($this->stand)[self::VERLOREN]);
		self::assertSame([], $this->beschaedigt());
		self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
	}

	/** Dasselbe, wenn das Löschen über mehrere Tage geht und ein Teil schon weg ist: Der Rest bleibt. */
	#[DataProvider('entschieden')]
	public function testVerzeichnisKommtMittenImLoeschenWieder(bool $fehlt, bool $geprueft): void {
		$this->aufbauen();
		$this->beimMerken['gc_menge'] = static fn (int $w): int => $w === 0 ? 0 : 1;
		$files = $this->ordner($this->stand, '');
		$b = $this->dienst(Blockregister::class)->finden($files);
		$pack = $this->ort($files);
		$bleibt = $this->ort($this->eintrag($files, 'bleibt.bin')['bloecke'][0]);
		$heil = $this->ziel->dateien[$pack];
		if ($fehlt) {
			unset($this->ziel->dateien[$pack]);
		} else {
			$this->kippen($pack, $b['ab'] + 30);
		}
		$this->pruefen(['--alles' => true]);
		for ($i = 0; isset($this->ziel->dateien[$bleibt], $this->ziel->dateien[$this->unten]); $i++) {
			self::assertNull($this->tag());
			self::assertLessThan(40, $i);
		}
		self::assertSame(1, $this->einstellungen['komplettsicherung/gc_rest']);
		$noch = array_intersect([$bleibt, $this->unten], $this->ziel->namen('packs'));
		self::assertCount(1, $noch);
		$this->ziel->dateien[$pack] = $heil;
		if ($geprueft) {
			self::assertSame(1, $this->pruefen(['--alles' => true])[0]);
		}
		for ($i = 0; $i < 20; $i++) {
			self::assertNull($this->tag());
			self::assertContains($this->stand, $this->beschaedigt());
		}
		self::assertSame([], array_diff($noch, $this->ziel->namen('packs')));
	}

	/** @return array<string, array{bool, bool}> */
	public static function zweiterSchaden(): array {
		return ['beschädigt' => [false, false], 'fehlt' => [true, false], 'beschädigt, vorher geprüft' => [false, true], 'fehlt, vorher geprüft' => [true, true]];
	}

	/** Das Verzeichnis ist nach der Frist wieder da, und was darunter liegt, ist noch vorgemerkt. Geht es jetzt kaputt, ist das ein Schaden wie jeder andere. */
	#[DataProvider('zweiterSchaden')]
	public function testVorgemerktesUnterDemWiedergekommenenGehtKaputt(bool $fehlt, bool $geprueft): void {
		$this->aufbauen();
		$heil = $this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		$vorgemerkt = fn (): bool => isset(iterator_to_array($this->dienst(Blockregister::class)->vorgemerkte())[basename($this->unten)]);
		for ($i = 0; !$vorgemerkt(); $i++) {
			self::assertNull($this->tag());
			self::assertLessThan(30, $i);
		}
		$this->ziel->dateien[$this->pack] = $heil;
		$this->jetzt += 60;
		if ($geprueft) {
			self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
			$this->jetzt += 60;
		}
		if ($fehlt) {
			unset($this->ziel->dateien[$this->unten]);
		} else {
			$this->kippen($this->unten, 100);
		}
		$p = $this->dienst(Pruefung::class);
		$st = [];
		do {
			$r = $fehlt ? $p->auflisten($st) : $p->lesen($st, true);
			$st = $r['stand'];
		} while (!$r['fertig']);
		self::assertTrue($this->dienst(Konfig::class)->schadenOffen());
		self::assertNotFalse($this->dienst(Konfig::class)->standBeschaedigt($this->stand));
		self::assertNull($this->tag());
		self::assertContains($this->stand, $this->beschaedigt());
	}

	/** Die Auflistung verschweigt einen Stand, und dann geht er kaputt: Das fällt beim nächsten Lauf auf, nicht erst eine Woche später. */
	public function testVerschwiegenerStandGehtKaputt(): void {
		$this->aufbauen();
		$datei = 'staende/' . $this->stand;
		$this->ziel->verschwiegen[$datei] = true;
		self::assertNull($this->tag());
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = $this->jetzt;
		$this->kippen($datei, 50);
		self::assertNull($this->tag());
		self::assertContains($this->stand, $this->beschaedigt());
		self::assertSame($this->jetzt + Unerreichbar::FRIST, $this->gesperrtBis());
		// Und nicht jeden Tag von vorn
		self::assertNull($this->tag());
		$epoche = $this->einstellungen['komplettsicherung/gc_epoche'];
		self::assertNull($this->tag());
		self::assertSame($epoche, $this->einstellungen['komplettsicherung/gc_epoche']);
	}

	/** Dieser Server baut seine Sicht neu auf, während die Auflistung einen Stand verschweigt: Er wird weiter erwartet, und verschwindet er später wirklich, gilt die Frist. */
	public function testNeueSichtFragtEinzelnNach(): void {
		$this->aufbauen();
		$datei = 'staende/' . $this->stand;
		$this->ziel->verschwiegen[$datei] = true;
		self::assertNull($this->tag());
		$this->dienst(Konfig::class)->merken('sicht_alt', 1);
		for ($i = 0; $i < 20; $i++) {
			self::assertNull($this->tag());
		}
		self::assertSame($this->verloren, $this->inhalt($this->stand)[self::VERLOREN]);
		unset($this->ziel->dateien[$datei]);
		self::assertNull($this->tag());
		self::assertSame($this->jetzt + Unerreichbar::FRIST, $this->gesperrtBis());
	}

	/** @return array<string, array{bool}> */
	public static function verschwinden(): array {
		return ['verschwunden' => [true], 'unlesbar' => [false]];
	}

	/** Fällt nach dem Ende der Frist noch ein Verzeichnis aus, beginnt für dieses eine neue. */
	public function testNeueStelleHatEineEigeneFrist(): void {
		$this->aufbauen();
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		for ($i = 0; $i < 30; $i++) {
			self::assertNull($this->tag());
		}
		self::assertNull($this->gesperrtBis());
		self::assertArrayNotHasKey($this->unten, $this->ziel->dateien);
		$files = $this->eintrag($this->eintrag($this->dienst(Staende::class)->lesen($this->stand)['wurzeln']['daten']['baum'], 'alice')['baum'], 'files')['baum'];
		$b = $this->dienst(Blockregister::class)->finden($files);
		$oben = $this->ort($files);
		$bleibt = $this->ort($this->eintrag($files, 'bleibt.bin')['bloecke'][0]);
		$this->kippen($oben, $b['ab'] + 30);
		self::assertNull($this->tag());
		$this->pruefen(['--alles' => true]);
		$bis = $this->gesperrtBis();
		self::assertNotNull($bis);
		while ($this->jetzt + self::TAG < $bis) {
			self::assertNull($this->tag());
			self::assertArrayHasKey($bleibt, $this->ziel->dateien);
		}
		for ($i = 0; $i < 22; $i++) {
			self::assertNull($this->tag());
		}
		self::assertArrayNotHasKey($bleibt, $this->ziel->dateien);
	}

	/** Der Admin wartet nicht: Er nennt genau diesen Stand und bestätigt mit dem Wert, der dazu gehört. */
	public function testFreigebenNurFuerGenauDiesenStand(): void {
		$this->aufbauen();
		$andere = $this->dienst(Staende::class)->namen()[1];
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		foreach ([$andere, '20260101000000-' . str_repeat('a', 64), ''] as $s) {
			self::assertSame(2, $this->pruefen(['--unlesbares-freigeben' => $s, '--bestaetigen' => 'x'])[0]);
		}
		[$code, $text] = $this->pruefen(['--unlesbares-freigeben' => $this->stand]);
		self::assertSame(2, $code);
		self::assertSame(1, preg_match('/--bestaetigen=([0-9a-f]{16})/', $text, $m));
		self::assertStringContainsString('Everything in this backup that can still be read is kept', $text);
		self::assertSame(2, $this->pruefen(['--unlesbares-freigeben' => $this->stand, '--bestaetigen' => strrev($m[1])])[0]);
		self::assertNotNull($this->gesperrtBis());
		self::assertSame(1, $this->pruefen(['--unlesbares-freigeben' => $this->stand, '--bestaetigen' => $m[1]])[0], 'beschädigt bleibt er');
		self::assertNull($this->gesperrtBis());
		for ($i = 0; $i < 9; $i++) {
			self::assertNull($this->tag());
		}
		self::assertArrayNotHasKey($this->unten, $this->ziel->dateien);
		self::assertContains($this->stand, $this->beschaedigt());
		$this->sonstAllesDa();
		// Verschwindet danach der Stand selbst, hat das wieder seine Frist, und dafür gibt es den anderen Befehl
		unset($this->ziel->dateien['staende/' . $this->stand]);
		self::assertNull($this->tag());
		self::assertNotNull($this->gesperrtBis());
		[$code, $text] = $this->pruefen(['--unlesbares-freigeben' => $this->stand]);
		self::assertSame(2, $code);
		self::assertStringContainsString('--fehlende-vergessen', $text);
	}

	/** Zwischen dem Nachsehen und dem Bestätigen fällt noch ein Verzeichnis aus. Genannt hat es dem Admin niemand, also hat es seine eigene Frist. */
	public function testFreigebenNurWasGenanntWar(): void {
		$this->aufbauen();
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		self::assertSame(1, preg_match('/--bestaetigen=([0-9a-f]{16})/', $this->pruefen(['--unlesbares-freigeben' => $this->stand])[1], $m));
		$files = $this->ordner($this->stand, '');
		$bleibt = $this->ort($this->eintrag($files, 'bleibt.bin')['bloecke'][0]);
		$this->kippen($this->ort($files), $this->dienst(Blockregister::class)->finden($files)['ab'] + 30);
		$this->jetzt += 60;
		$this->pruefen(['--alles' => true, '--unlesbares-freigeben' => $this->stand, '--bestaetigen' => $m[1]]);
		$bis = $this->gesperrtBis();
		self::assertSame($this->jetzt + Unerreichbar::FRIST, $bis);
		while ($this->jetzt + self::TAG < $bis) {
			self::assertNull($this->tag());
			self::assertArrayHasKey($bleibt, $this->ziel->dateien);
		}
	}

	/** Zwei Verzeichnisse eines Stands, das zweite fällt zehn Tage später aus: Gelöscht wird erst, wenn auch dessen Frist um ist. */
	public function testFristJeStelle(): void {
		$this->aufbauen(true);
		$zwei = $this->ordner($this->stand, 'zwei');
		$x = $this->ort($this->eintrag($zwei, 'x.bin')['bloecke'][0]);
		self::assertNotSame($this->unten, $x);
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		$erst = $this->jetzt;
		for ($i = 0; $i < 10; $i++) {
			self::assertNull($this->tag());
		}
		$this->kippen($this->ort($zwei), $this->dienst(Blockregister::class)->finden($zwei)['ab'] + 30);
		$this->neuerProzess();
		$this->pruefen(['--alles' => true]);
		$bis = $this->jetzt + Unerreichbar::FRIST;
		self::assertSame($erst + 10 * self::TAG, $this->jetzt);
		self::assertSame($bis, $this->gesperrtBis());
		// Danach vorgemerkt, und dann noch einmal eine Woche
		while ($this->jetzt < $bis + 6 * self::TAG) {
			self::assertNull($this->tag());
			self::assertSame([], array_diff([$this->unten, $x], $this->ziel->namen('packs')));
		}
		for ($i = 0; $i < 9; $i++) {
			self::assertNull($this->tag());
		}
		self::assertSame([], array_intersect([$this->unten, $x], $this->ziel->namen('packs')));
		$this->sonstAllesDa();
	}

	/** Der Speicher lehnt 30 Tage lang alles ab, etwa nach dem Ende des Vertrags. Der Zeitplan und die Prüfung laufen weiter. */
	private function dreissigTageGesperrt(): void {
		$this->ziel->fehler = ZielFehler::GESPERRT;
		$this->ziel->fehlerZahl = PHP_INT_MAX;
		for ($i = 0; $i < 30; $i++) {
			self::assertSame('gesperrt', $this->tag());
			if ($i % 7 === 0) {
				self::assertSame(1, $this->pruefen(['--alles' => true])[0]);
			}
		}
		$this->ziel->fehlerZahl = 0;
	}

	/** Danach geht es weiter, als wäre nichts gewesen: kein Schaden, nichts verschwunden, keine Frist, kein Stand aufgegeben. */
	public function testNachEinerSperreGehtEsEinfachWeiter(): void {
		$this->aufbauen();
		$staende = $this->ziel->namen('staende');
		$dateien = $this->ziel->dateien;
		$this->dreissigTageGesperrt();
		self::assertSame($dateien, $this->ziel->dateien);
		$k = $this->dienst(Konfig::class);
		self::assertSame([false, []], [$k->schadenOffen(), $this->beschaedigt()]);
		self::assertNull($this->tag());
		self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
		$k = $this->dienst(Konfig::class);
		self::assertSame([false, [], [], []], [$k->schadenOffen(), $this->beschaedigt(), $this->dienst(Unerreichbar::class)->gesperrte(), $k->aufgegebeneStaende(PHP_INT_MAX)]);
		self::assertContains('staende/' . $this->stand, $this->ziel->namen('staende'));
		self::assertNotSame([], array_intersect($staende, $this->ziel->namen('staende')));
		$this->sonstAllesDa();
		self::assertSame($this->verloren, $this->inhalt($this->stand)[self::VERLOREN]);
	}

	/** Lief schon eine Frist, konnte der Admin in der Zwischenzeit nichts zurückholen: Was von ihr übrig war, bleibt übrig. */
	public function testSperreVerbrauchtKeineFrist(): void {
		$this->aufbauen();
		$heil = $this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		for ($i = 0; $i < 8; $i++) {
			self::assertNull($this->tag());
		}
		$rest = $this->gesperrtBis() - $this->jetzt;
		$this->dreissigTageGesperrt();
		self::assertNull($this->tag());
		self::assertNotNull($this->gesperrtBis());
		self::assertGreaterThanOrEqual($rest - self::TAG, $this->gesperrtBis() - $this->jetzt);
		self::assertLessThanOrEqual(Unerreichbar::FRIST, $this->gesperrtBis() - $this->jetzt);
		self::assertSame([], $this->dienst(Konfig::class)->aufgegebeneStaende($this->jetzt));
		for ($i = 0; $i < 4; $i++) {
			self::assertNull($this->tag());
		}
		$this->ziel->dateien[$this->pack] = $heil;
		$this->neuerProzess();
		self::assertSame(0, $this->pruefen(['--alles' => true])[0]);
		self::assertSame($this->verloren, $this->inhalt($this->stand)[self::VERLOREN]);
	}

	/** @return array<string, array{int, int, int}> Tage zwischen zwei Sicherungen; frei nach frühestens und spätestens so vielen Tagen */
	public static function abstaende(): array {
		return ['täglich' => [1, 14, 16], 'jede Woche' => [7, 14, 28], 'alle zehn Tage' => [10, 20, 40], 'jeden Monat' => [30, 60, 120]];
	}

	/** Auch wer selten sichert, wartet nicht für immer. Mehrere Durchgänge über mindestens 14 Tage sehen aber denselben Ausfall. */
	#[DataProvider('abstaende')]
	public function testFristEndetAuchBeiSeltenenSicherungen(int $abstand, int $fruehestens, int $spaetestens): void {
		$this->aufbauen();
		$this->einstellungen['komplettsicherung/aufbewahren_monate'] = 12;
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		$ab = $this->jetzt;
		for ($durchgaenge = 0; $this->gesperrtBis() !== null; $durchgaenge++) {
			self::assertLessThanOrEqual($spaetestens, intdiv($this->jetzt - $ab, self::TAG));
			$this->jetzt += ($abstand - 1) * self::TAG;
			self::assertNull($this->tag());
		}
		self::assertContains($this->stand, $this->beschaedigt());
		self::assertGreaterThanOrEqual($fruehestens, intdiv($this->jetzt - $ab, self::TAG));
		self::assertLessThanOrEqual($spaetestens, intdiv($this->jetzt - $ab, self::TAG));
		self::assertGreaterThan(1, $durchgaenge);
	}

	/** @return array<string, array{list<int>, int}> Tage zwischen zwei Sicherungen, reihum; höchstens so viele Tage bis zum Ende der Frist */
	public static function rhythmen(): array {
		return ['1' => [[1], 21], '5' => [[5], 40], '6' => [[6], 48], '7' => [[7], 21], '8' => [[8], 24], '10' => [[10], 30], '13' => [[13], 39], '30' => [[30], 90],
			'5 und 9' => [[5, 9], 56], '3, 3 und 12' => [[3, 3, 12], 60], '1 und 10' => [[1, 10], 60]];
	}

	/** Alles durchgegangen wird höchstens einmal in der Woche, wer alle fünf Tage sichert, tut es also nur alle zehn. Auch dann endet die Frist, aber nie nach weniger als drei Durchgängen. */
	#[DataProvider('rhythmen')]
	public function testFristEndetInJedemRhythmus(array $tage, int $spaetestens): void {
		$this->einrichten();
		$ab = $this->jetzt;
		$zuletzt = 0;
		$durchgaenge = 0;
		for ($i = 0; ; $i++) {
			$this->neuerProzess();
			$u = $this->dienst(Unerreichbar::class);
			// Vor den Regeln, bei jeder Sicherung
			$u->pauseAnrechnen();
			if ($this->jetzt - $zuletzt >= 7 * self::TAG) {
				$u->pauseAnrechnen();
				$stand = $u->dazu([], 'stand', [Unerreichbar::BLOCK . str_repeat('a', 16)]);
				$u->merken($stand);
				$zuletzt = $this->jetzt;
				$durchgaenge++;
				if (!$u->gesperrt($stand)) {
					break;
				}
			}
			$this->jetzt += $tage[$i % count($tage)] * self::TAG;
			self::assertLessThanOrEqual($spaetestens, intdiv($this->jetzt - $ab, self::TAG));
		}
		self::assertGreaterThanOrEqual(14, intdiv($this->jetzt - $ab, self::TAG));
		self::assertGreaterThanOrEqual(3, $durchgaenge);
	}

	/** Der Speicher lässt nichts löschen: Der Befehl nennt den Fehler, aber welche Stände es trifft, ist danach trotzdem bekannt. */
	public function testPruefenMerktDenSchadenAuchOhneLoeschrecht(): void {
		$this->aufbauen();
		$this->ordnerKippen();
		$this->ziel->beimLoeschen = static fn () => throw new ZielFehler(ZielFehler::RECHTE);
		[$code, $text] = $this->pruefen(['--alles' => true]);
		$this->ziel->beimLoeschen = null;
		self::assertSame(1, $code);
		self::assertStringContainsString('[rechte]', $text);
		self::assertSame([$this->stand], $this->beschaedigt());
		self::assertFalse($this->dienst(Konfig::class)->schadenOffen());
	}

	/** Eine Freigabe des Admins gilt nach der Sperre noch. */
	public function testFreigabeUeberstehtDieSperre(): void {
		$this->aufbauen();
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		self::assertNull($this->tag());
		$this->dienst(Unerreichbar::class)->freigeben($this->stand);
		$this->neuerProzess();
		$this->dreissigTageGesperrt();
		self::assertNull($this->tag());
		self::assertNull($this->gesperrtBis());
	}

	/** Gesperrt wird genau, während ein alter Stand gelöscht wird: Er liegt noch dort und ist nach der Sperre keiner, der eben erst wieder aufgetaucht ist. */
	public function testSperreBeimLoeschenEinesStands(): void {
		$this->aufbauen();
		$vorher = $this->ziel->namen('staende');
		$this->einstellungen['komplettsicherung/aufbewahren_tage'] = 1;
		$this->neuerProzess();
		$this->ziel->beimLoeschen = function (string $n): void {
			if (str_starts_with($n, 'staende/')) {
				$this->ziel->beimLoeschen = null;
				$this->ziel->fehler = ZielFehler::GESPERRT;
				$this->ziel->fehlerZahl = PHP_INT_MAX;
				throw new ZielFehler(ZielFehler::GESPERRT);
			}
		};
		$this->tag();
		self::assertNull($this->ziel->beimLoeschen, 'gesperrt beim Löschen');
		self::assertSame([], array_diff($vorher, $this->ziel->namen('staende')));
		$this->dreissigTageGesperrt();
		self::assertFalse($this->dienst(Unerreichbar::class)->unerwartet(array_map(basename(...), $this->ziel->namen('staende'))));
		self::assertNull($this->tag());
		self::assertSame([], $this->beschaedigt());
	}

	/** Die Uhr ging einmal vor oder wird zurückgestellt: Die Frist endet trotzdem, und nicht zu früh. */
	public function testFalscheUhr(): void {
		$this->aufbauen();
		$this->ordnerKippen();
		$this->jetzt += 1000 * self::TAG;
		$this->pruefen(['--alles' => true]);
		$this->jetzt -= 1000 * self::TAG;
		self::assertNull($this->tag());
		$this->pruefen();
		$bis = $this->gesperrtBis();
		self::assertNotNull($bis);
		self::assertLessThanOrEqual($this->jetzt + Unerreichbar::FRIST, $bis);
		self::assertGreaterThan($this->jetzt + Unerreichbar::FRIST - 2 * self::TAG, $bis);
	}

	/** Ein Stand in einem Format, das diese Fassung nicht kennt, ist nicht kaputt: Er hält ohne Frist, und der Admin kann ihn hier nicht freigeben. */
	public function testNeueresFormatHatKeineFrist(): void {
		$this->aufbauen();
		$ablage = $this->dienst(AblageDienst::class)->ablage();
		$this->ziel->dateien['staende/' . $this->stand] = $ablage->verschliessen(Umschlag::STAND, $this->stand, json_encode(['format' => 99], JSON_THROW_ON_ERROR));
		$packs = $this->ziel->namen('packs');
		for ($i = 0; $i < 40; $i++) {
			self::assertNull($this->tag());
		}
		self::assertSame([], array_diff($packs, $this->ziel->namen('packs')));
		self::assertSame(2, $this->pruefen(['--unlesbares-freigeben' => $this->stand])[0]);
	}

	/** Nach der Frist gelten für einen unlesbaren Stand die Regeln, sonst bliebe er für immer liegen. */
	public function testUnlesbarerStandGehtNachDenRegeln(): void {
		$this->aufbauen();
		$this->kippen('staende/' . $this->stand, 50);
		$this->einstellungen['komplettsicherung/aufbewahren_monate'] = 0;
		for ($i = 0; $i < 12; $i++) {
			self::assertNull($this->tag());
			self::assertArrayHasKey('staende/' . $this->stand, $this->ziel->dateien, 'vielleicht kommt er wieder');
		}
		for ($i = 0; $i < 12; $i++) {
			self::assertNull($this->tag());
		}
		self::assertArrayNotHasKey('staende/' . $this->stand, $this->ziel->dateien);
		self::assertSame(0, $this->pruefen()[0]);
	}

	/** Liegen dort mehr unbekannte Packs, als eine Auflistung auf einmal ansieht, fehlt ein Verzeichnis nur scheinbar. */
	public function testUnbekanntePacksZaehlenNichtAlsVerloren(): void {
		$this->aufbauen();
		$this->pdo->exec("DELETE FROM ks_block WHERE pack = (SELECT id FROM ks_lauf_pack WHERE name = '" . basename($this->pack) . "')");
		$this->pdo->exec("DELETE FROM ks_lauf_pack WHERE name = '" . basename($this->pack) . "'");
		$this->einstellungen['komplettsicherung/pruefung']['auflistung']['rest'] = 1;
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
		$st = [];
		$a = $this->dienst(\OCA\Komplettsicherung\Ablage\Aufraeumer::class);
		do {
			$r = $a->schritt($st, new Zeitbudget(null));
			$st = $r['stand'];
		} while (!$r['fertig']);
		self::assertSame([], $this->beschaedigt());
		self::assertNull($this->gesperrtBis());
	}

	/** Fehlt ein Teil eines großen Verzeichnisses oder eine Blockliste, geht es daneben weiter: Alles, was noch zu finden ist, gilt als gebraucht. */
	public function testNebenDerStelleGehtEsWeiter(): void {
		$this->einrichten();
		$senke = $this->dienst(BlockSenke::class);
		$ids = [];
		foreach (['a', 'b', 'c', 'd', 'e'] as $k) {
			$ids[$k] = $senke->ablegen('d', "Datei $k");
		}
		$liste = $senke->ablegen('b', Baumformat::kopf('liste') . $ids['b'] . "\n");
		$weg = hash('sha256', 'gibt es nicht');
		$datei = static fn (string $n, array $bloecke, array $listen = []): string => Baumformat::zeile(['name' => $n, 'art' => 'datei', 'groesse' => 7, 'mtime' => 1, 'ctime' => 1, 'inode' => 1, 'rechte' => 0600, 'bloecke' => $bloecke, 'listen' => $listen, 'baum' => null, 'zahl' => 0, 'verweis' => null, 'unsicher' => false]);
		$unten = $senke->ablegen('b', Baumformat::kopf('baum') . $datei('d', [$ids['d']]));
		$ordner = Baumformat::zeile(['name' => 'o', 'art' => 'ordner', 'groesse' => 0, 'mtime' => 1, 'ctime' => 1, 'inode' => 1, 'rechte' => 0700, 'bloecke' => [], 'listen' => [], 'baum' => $unten, 'zahl' => 1, 'verweis' => null, 'unsicher' => false]);
		$eins = $senke->ablegen('b', Baumformat::kopf('baum') . $datei('a', [$ids['a']]) . $datei('b', [], [$weg, $liste]) . $ordner);
		$drei = $senke->ablegen('b', Baumformat::kopf('baum') . $datei('x', [$ids['c']]));
		$baum = $senke->ablegen('b', Baumformat::kopf('baum', 3) . implode("\n", [$eins, $weg, $drei]) . "\n");
		$senke->alleAbschliessen();
		$r = $this->dienst(Verweisgang::class)->markieren(['wurzeln' => ['daten' => ['baum' => $baum]]], 77, new Zeitbudget(null));
		self::assertSame([Unerreichbar::BLOCK . substr($weg, 0, 16)], $r['unlesbar']);
		self::assertFalse($r['fremd']);
		self::assertGreaterThan(0, $r['fehlend']);
		$marken = array_map(static fn (array $m): int => $m['marke'], $this->dienst(Blockregister::class)->marken([...array_values($ids), $liste, $unten, $eins, $drei, $baum]));
		self::assertSame([77, 77, 77, 77], [$marken[$ids['a']], $marken[$ids['b']], $marken[$ids['c']], $marken[$ids['d']]]);
		self::assertNotSame(77, $marken[$ids['e']]);
		self::assertSame([-77, 77, -77], [$marken[$eins], $marken[$drei], $marken[$baum]]);
	}

	/** @return array<string, array{string}> */
	public static function tode(): array {
		return ['vor der Wirkung' => ['ziel'], 'nach der Wirkung' => ['danach'], 'Datenbank' => ['db']];
	}

	/** Der Prozess stirbt an jeder Stelle des Laufs, in dem die Frist endet, und des Laufs, der danach löscht. */
	#[DataProvider('tode')]
	public function testStirbtUeberall(string $was): void {
		$this->aufbauen();
		$this->ordnerKippen();
		$this->pruefen(['--alles' => true]);
		foreach ([13, 7] as $tage) {
			for ($i = 0; $i < $tage; $i++) {
				self::assertNull($this->tag());
			}
			$this->morgen();
			$fest = [$this->pdo, $this->einstellungen, $this->ziel->dateien, $this->jetzt];
			$sprung = getenv('KS_JEDE_STELLE') === '1' ? 1 : ($was === 'db' ? 37 : 11);
			for ($n = 1; ; $n += $sprung) {
				[$db, $this->einstellungen, $this->ziel->dateien, $this->jetzt] = $fest;
				$datei = $this->wurzel . '/db-' . bin2hex(random_bytes(4));
				$db->exec("VACUUM INTO '$datei'");
				$this->pdo = new \PDO('sqlite:' . $datei, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
				$this->neuerProzess();
				if ($was === 'db') {
					$this->dbTodBei = $n;
				} else {
					$this->ziel->todBei = $n;
					$this->ziel->todDanach = $was === 'danach';
				}
				try {
					$this->versuche();
				} catch (Tod) {
				}
				$tot = $this->ziel->leben->tot;
				$this->neuerProzess();
				$offen = $this->dienst(Laufablage::class)->offen();
				if ($offen !== null) {
					$this->zuEnde($offen['id']);
				}
				for ($i = 0; $i < 2; $i++) {
					self::assertNull($this->tag(), "Stelle $n");
				}
				self::assertContains($this->stand, $this->beschaedigt(), "Stelle $n");
				self::assertNull($this->gesperrtBis(), "Stelle $n");
				$this->sonstAllesDa();
				unlink($datei);
				if (!$tot) {
					break;
				}
			}
			[$this->pdo, $this->einstellungen, $this->ziel->dateien, $this->jetzt] = $fest;
			$this->neuerProzess();
			$this->versuche();
		}
		self::assertArrayNotHasKey($this->unten, $this->ziel->dateien);
	}
}
