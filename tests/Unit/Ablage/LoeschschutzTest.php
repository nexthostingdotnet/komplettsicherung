<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Gegenprobe;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackDatei;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Command\Pruefen;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Kein Pack, den ein Stand noch braucht, wird gelöscht: auch nicht, wenn jemand dazwischenkommt oder ein Pack verloren geht. */
final class LoeschschutzTest extends Mehrserver {
	private const X = 'daten/alice/files/x.bin';

	protected function setUp(): void {
		parent::setUp();
		$this->regeln(1);
		$this->einrichten();
	}

	private function morgen(): void {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
	}

	/** @return array<array-key, mixed> */
	private function pack(string $name): array {
		return $this->pdo->query("SELECT * FROM ks_lauf_pack WHERE name = '" . basename($name) . "'")->fetch() ?: [];
	}

	/** @param list<string> $vorher */
	private function neuerPack(array $vorher): string {
		$neu = array_values(array_diff($this->ziel->namen('packs'), $vorher));
		usort($neu, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		return $neu[0];
	}

	private function kippen(string $pack, int $wo): void {
		$this->ziel->dateien[$pack][$wo] = chr(ord($this->ziel->dateien[$pack][$wo]) ^ 1);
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

	/** x.bin ist gelöscht, sein Pack so lange vorgemerkt, dass ihn das nächste Aufräumen löschen darf. Dann ist die Datei wieder da. @return array{string, string} */
	private function reiferPack(): array {
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$this->morgen();
		$this->sichere();
		$x = random_bytes(3000000);
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/x.bin', $x);
		$this->morgen();
		$this->sichere();
		$pack = $this->neuerPack($vorher);
		unlink($this->daten . '/alice/files/x.bin');
		for ($i = 0; $i < 20 && (int)$this->pack($pack)['vorgemerkt'] === 0; $i++) {
			$this->morgen();
			$this->sichere();
		}
		$seit = (int)$this->pack($pack)['vorgemerkt'];
		self::assertGreaterThan(0, $seit);
		while ($this->jetzt + self::TAG - $seit < 7 * self::TAG) {
			$this->morgen();
			$this->sichere();
		}
		$this->morgen();
		$this->datei('alice/files/x.bin', $x);
		return [$pack, $x];
	}

	public function testPruefenWartetAufDenLaufAuchInSeinerPause(): void {
		[$pack, $x] = $this->reiferPack();
		$id = $this->bis(static fn (string $z, array $d): bool => ($d['st']['schritt'] ?? '') === 'verweise' && count($d['st']['offen']) === 2);
		$epoche = $this->einstellungen['komplettsicherung/gc_epoche'];
		[$code, $text] = $this->pruefen();
		self::assertSame(1, $code);
		self::assertStringContainsString('[belegt]', $text);
		self::assertSame($epoche, $this->einstellungen['komplettsicherung/gc_epoche']);
		$e = $this->zuEnde($id);
		self::assertSame(0, $e['pruefung_fehler']);
		self::assertArrayHasKey($pack, $this->ziel->dateien);
		self::assertSame($x, $this->inhalt($e['stand'])[self::X]);
		self::assertSame(0, $this->pruefen()[0]);
	}

	/** @return array<string, array{callable}> */
	public static function pausen(): array {
		$bei = static fn (string $s, int $offen = -1): array => [static fn (string $z, array $d): bool => ($d['st']['schritt'] ?? '') === $s && ($offen < 0 || count($d['st']['offen']) === $offen)];
		return ['Verweise, erster Stand fertig' => $bei('verweise', 1), 'Verweise fertig' => $bei('verweise', 0), 'Gegenprobe' => $bei('gegenprobe'), 'Vormerken' => $bei('vormerken')];
	}

	/** Wer auch immer in der Pause des Laufs neu zu zählen beginnt: Der Lauf merkt es und zählt selbst noch einmal. */
	#[DataProvider('pausen')]
	public function testNeueEpocheInDerPause(callable $da): void {
		[$pack, $x] = $this->reiferPack();
		$id = $this->bis($da);
		$this->neuerProzess();
		// Ein anderer Prozess geht mit eigener Epoche durch, was es an Ständen gibt
		$epoche = $this->dienst(Konfig::class)->neueEpoche();
		$verweise = $this->dienst(\OCA\Komplettsicherung\Ablage\Verweisgang::class);
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			$verweise->markieren($this->dienst(Staende::class)->lesen($s), $epoche, new Zeitbudget(null));
		}
		$this->neuerProzess();
		$e = $this->zuEnde($id);
		self::assertArrayHasKey($pack, $this->ziel->dateien);
		self::assertSame($x, $this->inhalt($e['stand'])[self::X]);
		self::assertSame(0, (int)$this->pack($pack)['vorgemerkt']);
	}

	/** Beim Stöbern im Web fällt auf, dass eine Index-Datei fehlt: Das Verzeichnis wird neu aufgebaut, und alle Marken sind weg. */
	#[DataProvider('pausen')]
	public function testVerzeichnisInDerPauseNeuAufgebaut(callable $da): void {
		[$pack, $x] = $this->reiferPack();
		$id = $this->bis($da);
		$this->neuerProzess();
		$index = $this->ziel->namen('index');
		unset($this->ziel->dateien[$index[0]]);
		$this->dienst(Verzeichnis::class)->laden(new Zeitbudget(null));
		$this->neuerProzess();
		$e = $this->zuEnde($id);
		self::assertArrayHasKey($pack, $this->ziel->dateien);
		self::assertSame($x, $this->inhalt($e['stand'])[self::X]);
	}

	/** Die Vormerkung fällt mit dem neuen Stand, nicht erst beim nächsten Aufräumen */
	public function testNeuerStandRettetVorgemerktenPack(): void {
		[$pack] = $this->reiferPack();
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = $this->jetzt;
		$this->sichere();
		self::assertSame(0, (int)$this->pack($pack)['vorgemerkt']);
	}

	/** Sechs große Dateien in einem Pack, vier sind weg, der Rest ist umgepackt. @return array{alt: string, neu: string, stand: string, soll: array<int, string>} */
	private function umgepackt(): array {
		$soll = [];
		for ($i = 0; $i < 6; $i++) {
			$soll[$i] = random_bytes(150000);
			$this->datei("alice/files/$i.bin", $soll[$i]);
		}
		$this->morgen();
		$this->sichere();
		$alt = $this->neuerPack([]);
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		for ($i = 0; $i < 2; $i++) {
			$this->morgen();
			$this->sichere();
		}
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
		$vorher = $this->ziel->namen('packs');
		$this->morgen();
		$e = $this->sichere();
		self::assertSame(1, $e['pruefung']['aufraeumen']['umpacken']['packs']);
		self::assertGreaterThan(0, (int)$this->pack($alt)['vorgemerkt']);
		// Ab jetzt braucht nur noch der alte Stand, was umgepackt wurde
		$this->regeln(60);
		unlink($this->daten . '/alice/files/0.bin');
		unlink($this->daten . '/alice/files/3.bin');
		return ['alt' => $alt, 'neu' => $this->neuerPack($vorher), 'stand' => $e['stand'], 'soll' => $soll];
	}

	/** @return array<string, array{string}> */
	public static function verluste(): array {
		return ['neuer Pack verloren' => ['weg'], 'neuer Pack beschädigt' => ['kaputt'], 'beschädigt, und die Stichprobe kommt nicht hin' => ['heimlich']];
	}

	/** Im alten Pack liegt die letzte heile Kopie, und das Verzeichnis kennt nur den neuen Ort. */
	#[DataProvider('verluste')]
	public function testAlterPackHeiltDenVerlorenenNeuen(string $was): void {
		$u = $this->umgepackt();
		if ($was === 'weg') {
			unset($this->ziel->dateien[$u['neu']]);
		} else {
			$this->kippen($u['neu'], 100000);
		}
		$geheilt = 0;
		for ($t = 1; $t <= 20; $t++) {
			$this->morgen();
			if ($was === 'heimlich') {
				$this->einstellungen['komplettsicherung/pruefung']['lesen']['zeit'] = $this->jetzt;
			}
			$geheilt += $this->sichere()['pruefung']['aufraeumen']['geheilt'] ?? 0;
		}
		$da = $this->inhalt($u['stand']);
		self::assertSame($u['soll'][0], $da['daten/alice/files/0.bin']);
		self::assertSame($u['soll'][3], $da['daten/alice/files/3.bin']);
		self::assertGreaterThan(0, $geheilt);
		self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende());
		self::assertFalse($this->dienst(Konfig::class)->schadenOffen());
	}

	/** Der neue Pack wurde nach dem Umpacken schon einmal heil gelesen und geht erst danach kaputt, kurz bevor der alte gelöscht wird. */
	#[DataProvider('alte')]
	public function testNeuerPackGehtErstKurzVorDemLoeschenKaputt(bool $alterHeil): void {
		$u = $this->umgepackt();
		if (!$alterHeil) {
			// An einer Stelle, die keiner mehr braucht, und das ist schon bekannt
			$b = $this->pdo->query("SELECT id FROM ks_lauf_pack WHERE name = '" . basename($u['alt']) . "'")->fetch();
			$b = $this->pdo->query('SELECT ab FROM ks_block WHERE pack = ' . $b['id'] . " AND art = 'd' ORDER BY ab LIMIT 1")->fetch();
			$this->kippen($u['alt'], (int)$b['ab'] + 1000);
			$this->pdo->exec("UPDATE ks_lauf_pack SET zustand = 3 WHERE name = '" . basename($u['alt']) . "'");
		}
		$seit = (int)$this->pack($u['alt'])['vorgemerkt'];
		for ($t = 1; $this->jetzt + self::TAG < $seit + 7 * self::TAG; $t++) {
			$this->morgen();
			$this->einstellungen['komplettsicherung/pruefung']['lesen']['zeit'] = $this->jetzt;
			$this->sichere();
		}
		$this->pdo->exec('UPDATE ks_lauf_pack SET geprueft = ' . ($seit + 3 * self::TAG));
		$this->kippen($u['neu'], 100000);
		for ($t = 0; $t < 12; $t++) {
			$this->morgen();
			$this->einstellungen['komplettsicherung/pruefung']['lesen']['zeit'] = $this->jetzt;
			$this->sichere();
		}
		$da = $this->inhalt($u['stand']);
		self::assertSame($u['soll'][0], $da['daten/alice/files/0.bin']);
		self::assertSame($u['soll'][3], $da['daten/alice/files/3.bin']);
	}

	/** @return array<string, array{bool}> */
	public static function alte(): array {
		return ['alter Pack heil' => [true], 'alter Pack an anderer Stelle beschädigt' => [false]];
	}

	/** Dass ein Pack beschädigt ist, steht nur im Verzeichnis. Beim Neuaufbau aus dem Index bleibt es bekannt. */
	public function testSchadenBleibtBeimNeuaufbauBekannt(): void {
		$this->regeln(60);
		$this->morgen();
		$this->sichere();
		$packs = $this->ziel->namen('packs');
		$index = $this->ziel->namen('index');
		$this->datei('alice/files/x.bin', random_bytes(3000000));
		$this->morgen();
		$stand = $this->sichere()['stand'];
		unlink($this->daten . '/alice/files/x.bin');
		$this->kippen($this->neuerPack($packs), 1500000);
		self::assertSame(1, $this->pruefen(['--alles' => true])[0]);
		self::assertSame([$stand], $this->dienst(Konfig::class)->beschaedigteStaende());
		unset($this->ziel->dateien[$index[0]]);
		for ($t = 0; $t < 3; $t++) {
			$this->morgen();
			$this->einstellungen['komplettsicherung/pruefung']['lesen']['zeit'] = $this->jetzt;
			$this->sichere();
			self::assertSame([$stand], $this->dienst(Konfig::class)->beschaedigteStaende());
		}
	}

	/** Die Index-Datei und der Pack, den nur sie nannte, sind beide weg: Die Auflistung vermisst dann nichts mehr. */
	public function testIndexUndPackFehlenZusammen(): void {
		$this->regeln(60);
		$this->morgen();
		$this->sichere();
		$packs = $this->ziel->namen('packs');
		$index = $this->ziel->namen('index');
		$this->datei('alice/files/x.bin', random_bytes(3000000));
		$this->morgen();
		$stand = $this->sichere()['stand'];
		unlink($this->daten . '/alice/files/x.bin');
		$this->morgen();
		$this->sichere();
		unset($this->ziel->dateien[$this->neuerPack($packs)], $this->ziel->dateien[array_values(array_diff($this->ziel->namen('index'), $index))[0]]);
		$this->morgen();
		$this->sichere();
		self::assertContains($stand, $this->dienst(Konfig::class)->beschaedigteStaende());
		self::assertFalse($this->dienst(Konfig::class)->schadenOffen());
	}

	/** Die Verzeichnisse, auf die sich die nächste Sicherung stützt, sind weg oder kaputt: Sie liest alles neu, statt zu scheitern. */
	#[DataProvider('verzeichnisse')]
	public function testSicherungOhneIhreVorgaenger(bool $weg): void {
		$x = random_bytes(3000000);
		$this->datei('alice/files/x.bin', $x);
		$this->morgen();
		$this->sichere();
		$verzeichnisse = $this->pdo->query("SELECT p.name, b.ab FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE b.art = 'b'")->fetchAll();
		self::assertNotSame([], $verzeichnisse);
		$id = $this->bis(static fn (string $z): bool => $z === 'dateien');
		if ($weg) {
			$this->ziel->dateien = array_diff_key($this->ziel->dateien, array_flip($this->ziel->namen('packs')));
		} else {
			foreach ($verzeichnisse as $v) {
				$this->kippen('packs/' . substr($v['name'], 0, 2) . '/' . $v['name'], (int)$v['ab'] + 40);
			}
		}
		$this->neuerProzess();
		$e = $this->zuEnde($id);
		self::assertSame($x, $this->inhalt($e['stand'])[self::X]);
		self::assertNotContains($e['stand'], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** Zwei Verzeichnisse in verschiedenen Packs sind kaputt, und niemand weiß davon: Einer setzt neu an und scheitert am zweiten, der nächste Lauf gelingt. */
	public function testZweiUnbemerkteSchaeden(): void {
		$x = random_bytes(300000);
		$this->datei('alice/files/unten/y.bin', $x);
		$this->morgen();
		$this->sichere();
		$this->datei('alice/files/x.bin', $x);
		$this->morgen();
		$this->sichere();
		$verzeichnisse = $this->pdo->query("SELECT p.name, b.ab FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE b.art = 'b'")->fetchAll();
		self::assertGreaterThan(1, count(array_unique(array_column($verzeichnisse, 'name'))));
		foreach ($verzeichnisse as $v) {
			$this->kippen('packs/' . substr($v['name'], 0, 2) . '/' . $v['name'], (int)$v['ab'] + 40);
		}
		$this->morgen();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		for ($i = 0; $i < 30 && $this->dienst(Laufablage::class)->lesen($id)['beendet'] === null; $i++) {
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		}
		self::assertContains($this->dienst(Laufablage::class)->lesen($id)['fehler'], ['lueckenhaft', 'beschaedigt']);
		$this->morgen();
		$e = $this->sichere();
		self::assertSame($x, $this->inhalt($e['stand'])['daten/alice/files/unten/y.bin']);
		self::assertNotContains($e['stand'], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** @return array<string, array{bool}> */
	public static function verzeichnisse(): array {
		return ['verloren' => [true], 'beschädigt' => [false]];
	}

	/** Ohne Verlust verschwindet der alte Pack nach seiner Frist, und der neue wurde vorher noch einmal gelesen. */
	public function testAlterPackVerschwindetWennDerNeueHeilIst(): void {
		$u = $this->umgepackt();
		for ($t = 1; $t <= 20 && isset($this->ziel->dateien[$u['alt']]); $t++) {
			$this->morgen();
			$this->ziel->protokoll = [];
			$this->sichere();
		}
		self::assertArrayNotHasKey($u['alt'], $this->ziel->dateien);
		$gelesen = array_search('lesen ' . $u['neu'], $this->ziel->protokoll, true);
		self::assertTrue($gelesen !== false || (int)$this->pack($u['neu'])['geprueft'] > (int)$this->jetzt - 14 * self::TAG);
		self::assertSame($u['soll'][0], $this->inhalt($u['stand'])['daten/alice/files/0.bin']);
	}

	/** Was sich nicht mehr ersetzen lässt, hält das Löschen nicht für immer auf, sonst liefe der Speicher voll. */
	public function testUnersetzbarerSchadenHaeltDasLoeschenNichtFuerImmerAuf(): void {
		$this->regeln(60);
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/x.bin', random_bytes(3000000));
		$this->morgen();
		$kaputt = $this->sichere()['stand'];
		unset($this->ziel->dateien[$this->neuerPack($vorher)]);
		unlink($this->daten . '/alice/files/x.bin');
		$this->morgen();
		$this->sichere();
		$this->morgen();
		$this->sichere();
		self::assertSame([$kaputt], $this->dienst(Konfig::class)->beschaedigteStaende());
		// Ein Stand verschwindet nach den Regeln und mit ihm sein Pack
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/y.bin', random_bytes(3000000));
		$this->morgen();
		$weg = $this->sichere()['stand'];
		$pack = $this->neuerPack($vorher);
		unlink($this->daten . '/alice/files/y.bin');
		$this->dienst(\OCA\Komplettsicherung\Lauf\Laufablage::class)->standWeg([$weg]);
		$this->dienst(Staende::class)->loeschen($weg);
		for ($t = 0; $t < 25; $t++) {
			$this->morgen();
			$this->sichere();
		}
		self::assertArrayNotHasKey($pack, $this->ziel->dateien);
		self::assertSame([$kaputt], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** @return array<string, array{bool, bool}> */
	public static function abbrueche(): array {
		return ['durchgelaufen' => [false, false], 'abgebrochen' => [true, false], 'nur anhängen' => [false, true], 'nur anhängen, abgebrochen' => [true, true]];
	}

	/** Zwischen dem Fund und dem Ende der Prüfung bricht der Lauf ab: Der Schaden ist trotzdem gemeldet. */
	#[DataProvider('abbrueche')]
	public function testSchadenUeberlebtDenAbbruch(bool $abbruch, bool $anhaengen): void {
		$this->regeln(60);
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = $anhaengen;
		$x = random_bytes(3000000);
		$this->datei('alice/files/x.bin', $x);
		for ($i = 0; $i < 2; $i++) {
			$this->morgen();
			$this->sichere();
		}
		$pack = $this->neuerPack([]);
		$this->kippen($pack, 1500000);
		$this->pdo->exec("UPDATE ks_lauf_pack SET geprueft = CASE WHEN name = '" . basename($pack) . "' THEN 1 ELSE 2 END");
		$this->einstellungen['komplettsicherung/pruefung']['lesen']['zeit'] = 0;
		$this->morgen();
		if ($abbruch) {
			$this->bis(fn (): bool => (int)$this->pack($pack)['zustand'] !== 0);
			self::assertTrue($this->dienst(Konfig::class)->schadenOffen());
			self::assertTrue($this->dienst(Laufdienst::class)->uebersicht()['pruefung']['staende']['offen']);
			$this->dienst(Laufdienst::class)->abbrechen();
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		} else {
			$this->sichere();
		}
		$this->morgen();
		$e = $this->sichere();
		self::assertSame($x, $this->inhalt($e['stand'])[self::X], 'gleich die nächste Sicherung ersetzt den Pack');
		for ($t = 0; $t < 8; $t++) {
			$this->morgen();
			$this->sichere();
		}
		self::assertFalse($this->dienst(Konfig::class)->schadenOffen());
		self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende(), 'mit demselben Inhalt sind auch die alten Stände wieder heil');
	}

	/** Auch wer nie löschen lässt, erfährt, welche Stände ein Schaden trifft, der erst später auffällt. */
	public function testNurAnhaengenSiehtJedeWocheNach(): void {
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
		$this->datei('alice/files/x.bin', random_bytes(3000000));
		$this->morgen();
		$stand = $this->sichere()['stand'];
		$pack = $this->neuerPack([]);
		unlink($this->daten . '/alice/files/x.bin');
		$this->morgen();
		$this->sichere();
		// Es weiß schon, dass der Pack fehlt, aber nicht mehr, wen es trifft
		unset($this->ziel->dateien[$pack]);
		$this->pdo->exec("UPDATE ks_lauf_pack SET zustand = 1 WHERE name = '" . basename($pack) . "'");
		$geloescht = count($this->ziel->namen('packs'));
		for ($t = 0; $t < 8; $t++) {
			$this->morgen();
			$this->sichere();
		}
		self::assertSame([$stand], $this->dienst(Konfig::class)->beschaedigteStaende());
		self::assertGreaterThanOrEqual($geloescht, count($this->ziel->namen('packs')));
	}

	/** Beim Umpacken fällt auf, dass der alte Pack kaputt ist: Er steht gleich in der Übersicht. */
	public function testSchadenBeimUmpackenStehtInDerUebersicht(): void {
		for ($i = 0; $i < 6; $i++) {
			$this->datei("alice/files/$i.bin", random_bytes(150000));
		}
		$this->morgen();
		$this->sichere();
		$alt = $this->neuerPack([]);
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		for ($i = 0; $i < 2; $i++) {
			$this->morgen();
			$this->sichere();
		}
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
		$this->kippen($alt, 500000);
		$this->morgen();
		$id = $this->bis(fn (): bool => (int)$this->pack($alt)['zustand'] !== 0);
		self::assertTrue($this->dienst(Laufdienst::class)->uebersicht()['pruefung']['staende']['offen']);
		$this->zuEnde($id);
		$p = $this->dienst(Laufdienst::class)->uebersicht()['pruefung'];
		self::assertGreaterThan(0, $p['staende']['beschaedigt']);
		self::assertGreaterThan(0, $p['auflistung']['fehlend']);
	}

	/** Ein Stand ist verschwunden: Das hält das Löschen auf, bis jemand sagt, dass es so sein soll, und zwar zu genau diesem. */
	public function testVerschwundenenStandVergessen(): void {
		$this->regeln(60);
		$staende = [];
		for ($i = 0; $i < 4; $i++) {
			$this->datei('alice/files/a.txt', "a$i");
			$this->morgen();
			$staende[] = $this->sichere()['stand'];
		}
		[$weg, $verschwiegen] = [$staende[1], $staende[2]];
		$datum = date('Y-m-d H:i', (int)Namen::standZeit($weg));
		unset($this->ziel->dateien['staende/' . $weg]);
		$this->ziel->verschwiegen['staende/' . $verschwiegen] = true;
		self::assertStringContainsString('--fehlende-vergessen', $this->pruefen()[1]);
		self::assertSame(2, $this->dienst(Laufdienst::class)->uebersicht()['pruefung']['auflistung']['stand_fehlt']);

		// Ohne Bestätigung nur sagen, worum es geht
		foreach (['', 'falsch'] as $wert) {
			[$code, $text] = $this->pruefen(['--fehlende-vergessen' => true] + ($wert === '' ? [] : ['--bestaetigen' => $wert]));
			self::assertSame(2, $code, $text);
			self::assertStringContainsString("Gone: backup $weg from $datum", $text);
			self::assertStringContainsString("Still there, but the storage does not list it: backup $verschwiegen", $text);
			self::assertSame(1, preg_match('/--bestaetigen=([0-9a-f]{16})/', $text, $m));
			self::assertContains($weg, $this->dienst(Laufablage::class)->bekannteStaende());
		}
		[$code, $text] = $this->pruefen(['--fehlende-vergessen' => true, '--bestaetigen' => $m[1]]);
		self::assertSame(1, $code, 'einer fehlt noch in der Auflistung');
		self::assertNotContains($weg, $this->dienst(Laufablage::class)->bekannteStaende());
		self::assertContains($verschwiegen, $this->dienst(Laufablage::class)->bekannteStaende());

		$this->ziel->verschwiegen = [];
		unset($this->ziel->dateien['staende/' . $verschwiegen]);
		[$code, $text] = $this->pruefen(['--fehlende-vergessen' => true, '--bestaetigen' => $m[1]]);
		self::assertSame(2, $code, 'die Bestätigung galt einem anderen');
		self::assertSame(1, preg_match('/--bestaetigen=([0-9a-f]{16})/', $text, $m));
		[$code, $text] = $this->pruefen(['--fehlende-vergessen' => true, '--bestaetigen' => $m[1]]);
		self::assertSame(0, $code, $text);
		self::assertStringNotContainsString('Everything is fine', $text);
		self::assertStringContainsString('no longer expected: 1', $text);
		self::assertStringContainsString('Everything is fine', $this->pruefen()[1]);
		self::assertStringContainsString('no backup to forget', $this->pruefen(['--fehlende-vergessen' => true])[1]);
		self::assertSame(0, $this->dienst(Laufdienst::class)->uebersicht()['pruefung']['auflistung']['stand_fehlt']);
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
		$this->morgen();
		self::assertFalse($this->sichere()['pruefung']['aufraeumen']['blockiert']);
	}

	/** Bis der alte Pack morgen reif ist; die wöchentliche Stichprobe liest derweil nichts */
	private function bisFastReif(string $pack): void {
		$seit = (int)$this->pack($pack)['vorgemerkt'];
		while ($this->jetzt + self::TAG < $seit + 7 * self::TAG) {
			$this->ohneStichprobe();
		}
	}

	private function ohneStichprobe(): void {
		$this->morgen();
		$this->einstellungen['komplettsicherung/pruefung']['lesen']['zeit'] = $this->jetzt;
		$this->sichere();
	}

	/** Gelöscht wird über mehrere Tage. Der alte Pack ist erst in einer späteren Portion dran, und bis dahin ging der neue kaputt. */
	public function testJedePortionWirdKurzVorherNochEinmalGeprueft(): void {
		$u = $this->umgepackt();
		$this->bisFastReif($u['alt']);
		$this->morgen();
		$id = $this->bis(static fn (string $z, array $d): bool => ($d['st']['schritt'] ?? '') === 'alter_index');
		self::assertSame(2, (int)$this->pack($u['alt'])['zustand']);
		$this->einstellungen['komplettsicherung/gc_menge'] = 1;
		$this->einstellungen['komplettsicherung/gc_portion'] = $this->jetzt;
		$this->neuerProzess();
		$this->zuEnde($id);
		for ($t = 0; $t < 3; $t++) {
			$this->einstellungen['komplettsicherung/gc_portion'] = $this->jetzt + self::TAG;
			$this->ohneStichprobe();
		}
		self::assertArrayHasKey($u['alt'], $this->ziel->dateien);
		self::assertSame(1, $this->einstellungen['komplettsicherung/gc_rest']);
		$this->kippen($u['neu'], 100000);
		for ($t = 0; $t < 12; $t++) {
			$this->ohneStichprobe();
		}
		$da = $this->inhalt($u['stand']);
		self::assertSame($u['soll'][0], $da['daten/alice/files/0.bin']);
		self::assertSame($u['soll'][3], $da['daten/alice/files/3.bin']);
		self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** @return array<string, array{string, bool, bool}> */
	public static function letzterBlick(): array {
		return [
			'neuer Pack heil, lange nicht gelesen' => ['nichts', true, true],
			'neuer Pack verloren' => ['neu weg', false, true],
			'neuer Pack beschädigt' => ['neu', false, true],
			'neuer Pack beschädigt, alter sagt nicht mehr, was in ihm lag' => ['neu, altes Verzeichnis', false, true],
			'neuer Pack beschädigt und schon gemeldet' => ['neu gemeldet', false, false],
			'derselbe Block in beiden kaputt' => ['beide', true, false],
			'heute schon gelesen' => ['frisch', true, false],
			'angeblich morgen gelesen' => ['zukunft', true, true],
			'nichts daraus wird noch gebraucht' => ['unnoetig', true, false],
		];
	}

	/** Der letzte Blick unmittelbar vor dem Löschen, für sich allein: Alles davor war noch in Ordnung. */
	#[DataProvider('letzterBlick')]
	public function testDarfWeg(string $was, bool $darf, bool $liest): void {
		$u = $this->umgepackt();
		$this->bisFastReif($u['alt']);
		$this->morgen();
		$this->bis(static fn (string $z, array $d): bool => ($d['st']['schritt'] ?? '') === 'packs');
		self::assertSame(2, (int)$this->pack($u['alt'])['zustand']);
		$ab = $this->einstellungen['komplettsicherung/gc_ab'];
		$this->pdo->exec('UPDATE ks_lauf_pack SET geprueft = ' . match ($was) {
			'frisch' => $this->jetzt - 3600,
			'zukunft' => $this->jetzt + self::TAG,
			default => $this->jetzt - 2 * self::TAG,
		});
		match ($was) {
			'neu weg' => $this->ziel->dateien = array_diff_key($this->ziel->dateien, [$u['neu'] => 1]),
			'neu', 'neu, altes Verzeichnis', 'neu gemeldet', 'beide' => $this->kippen($u['neu'], 200000),
			default => null,
		};
		if ($was === 'neu, altes Verzeichnis') {
			$this->kippen($u['alt'], strlen($this->ziel->dateien[$u['alt']]) - 20);
		}
		if ($was === 'neu gemeldet' || $was === 'beide') {
			$this->pdo->exec("UPDATE ks_lauf_pack SET zustand = 3 WHERE name = '" . basename($u['neu']) . "'");
		}
		if ($was === 'beide') {
			$neu = $this->pdo->query("SELECT b.id FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE p.name = '" . basename($u['neu']) . "' AND b.ab <= 200000 AND b.ab + b.laenge > 200000")->fetchColumn();
			foreach (PackDatei::verzeichnisLesen($this->dienst(AblageDienst::class)->ablage(), basename($u['alt']), strlen($this->ziel->dateien[$u['alt']])) as $b) {
				if ($b[1] === $neu) {
					$this->kippen($u['alt'], $b[2] + 1000);
				}
			}
		}
		if ($was === 'unnoetig') {
			$ab = 1 + (int)$this->einstellungen['komplettsicherung/gc_epoche'];
		}
		$gelesen = [];
		$this->ziel->beimLesen = function (string $name) use (&$gelesen): void {
			$gelesen[] = $name;
		};
		$groesse = strlen($this->ziel->dateien[$u['alt']]);
		self::assertSame($darf, $this->dienst(Gegenprobe::class)->darfWeg(basename($u['alt']), $groesse, $ab, false));
		self::assertSame($liest && $was !== 'neu weg', in_array($u['neu'], $gelesen, true));
		self::assertSame(!$darf && $was !== 'neu gemeldet', $this->dienst(Konfig::class)->schadenOffen(), 'ein neuer Schaden ist gemeldet');
	}

	/** Der neue Pack geht zwischen der Entscheidung und dem Löschen kaputt, im selben Lauf. */
	#[DataProvider('verluste')]
	public function testZwischenEntscheidungUndLoeschen(string $was): void {
		$u = $this->umgepackt();
		$this->bisFastReif($u['alt']);
		$this->morgen();
		$id = $this->bis(static fn (string $z, array $d): bool => ($d['st']['schritt'] ?? '') === 'packs');
		if ($was === 'weg') {
			unset($this->ziel->dateien[$u['neu']]);
		} else {
			$this->kippen($u['neu'], 100000);
		}
		// Der Lauf stand eine Weile: Was er davor las, gilt nicht mehr
		$this->jetzt += self::TAG + 1;
		$this->neuerProzess();
		$this->zuEnde($id);
		self::assertArrayHasKey($u['alt'], $this->ziel->dateien);
		for ($t = 0; $t < 12; $t++) {
			$this->ohneStichprobe();
		}
		$da = $this->inhalt($u['stand']);
		self::assertSame($u['soll'][0], $da['daten/alice/files/0.bin']);
		self::assertSame($u['soll'][3], $da['daten/alice/files/3.bin']);
		self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** @return array<string, array{bool}> */
	public static function sichten(): array {
		return ['Verzeichnis bekannt' => [false], 'Verzeichnis inzwischen neu aufgebaut' => [true]];
	}

	/** Der alte Pack sagt nicht mehr, was in ihm lag. Der neue wird vor dem Löschen trotzdem gelesen. */
	#[DataProvider('sichten')]
	public function testNeuerOrtWirdGelesenAuchWennDerAlteNichtsMehrSagt(bool $neuAufgebaut): void {
		$u = $this->umgepackt();
		$this->bisFastReif($u['alt']);
		if ($neuAufgebaut) {
			$this->dienst(Konfig::class)->merken('sicht_alt', 1);
			$this->pdo->exec('UPDATE ks_lauf_pack SET geprueft = 0');
		}
		$this->kippen($u['alt'], strlen($this->ziel->dateien[$u['alt']]) - 20);
		$this->kippen($u['neu'], 100000);
		for ($t = 0; $t < 12; $t++) {
			$this->ohneStichprobe();
		}
		self::assertArrayNotHasKey($u['alt'], $this->ziel->dateien);
		self::assertContains($u['stand'], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** Ein neuer Stand braucht den vorgemerkten Pack wieder. Wer danach sein Verzeichnis aus dem Ziel aufbaut, hält ihn nicht mehr für vorgemerkt. */
	public function testGeretteterPackStehtAuchAmZielNichtMehrAufDerListe(): void {
		[$pack] = $this->reiferPack();
		$id = $this->bis(static fn (string $z): bool => $z === 'aufraeumen');
		self::assertSame(0, (int)$this->pack($pack)['vorgemerkt']);
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		self::assertSame(0, (int)$this->pack($pack)['vorgemerkt']);
		$this->neuerProzess();
		$this->zuEnde($id);
		self::assertArrayHasKey($pack, $this->ziel->dateien);
	}
}
