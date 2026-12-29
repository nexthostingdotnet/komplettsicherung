<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\RamZiel;

/** Beschädigte, fehlende, vertauschte und untergeschobene Daten am Ziel */
final class SchadenTest extends Kerntest {
	private string $notfall = '';
	/** @var array<array-key, mixed> */
	private array $erste = [];
	private string $gross = '';
	/** @var array<string, mixed>|null derselbe Anfang für alle Tests: Ablage mit einem Stand */
	private static ?array $anfang = null;

	protected function setUp(): void {
		if (self::$anfang === null) {
			parent::setUp();
			$this->anfangen();
			self::$anfang = $this->festhalten() + ['notfall' => $this->notfall, 'erste' => $this->erste, 'gross' => $this->gross];
			$this->tearDown();
		}
		$this->zurueckZu(self::$anfang);
		$this->notfall = self::$anfang['notfall'];
		$this->erste = self::$anfang['erste'];
		$this->gross = self::$anfang['gross'];
	}

	public static function tearDownAfterClass(): void {
		if (self::$anfang !== null) {
			self::vergessen(self::$anfang);
			self::$anfang = null;
		}
	}

	private function anfangen(): void {
		$this->notfall = $this->einrichten();
		$this->gross = random_bytes(40 * 1024 * 1024);
		$this->datei('alice/files/gross.bin', $this->gross);
		$this->datei('alice/files/klein.txt', 'klein');
		$this->erste = $this->sichere();
		$this->jetzt += 3600;
		$this->neuerProzess();
	}

	/** @return list<string> Packs mit Dateiinhalt, die größten zuerst */
	private function grosse(): array {
		$n = $this->ziel->namen('packs');
		usort($n, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		return $n;
	}

	/** @return array{auflisten: array<array-key, mixed>, lesen: array<array-key, mixed>} */
	private function pruefe(): array {
		$aus = [];
		foreach (['auflisten' => fn (array $s): array => $this->dienst(Pruefung::class)->auflisten($s), 'lesen' => fn (array $s): array => $this->dienst(Pruefung::class)->lesen($s, true)] as $was => $tun) {
			$s = [];
			do {
				$r = $tun($s);
				$s = $r['stand'];
			} while (!$r['fertig']);
			$aus[$was] = $s;
		}
		return $aus;
	}

	public function testHeilIstHeil(): void {
		$p = $this->pruefe();
		self::assertSame([0, 0, 0], [$p['auflisten']['fehlend'], $p['auflisten']['fremd'], $p['lesen']['fehler']]);
	}

	public function testFehlenderPackWirdErkanntUndErsetzt(): void {
		unset($this->ziel->dateien[$this->grosse()[0]]);
		self::assertSame(1, $this->sichere()['pruefung_fehler'] > 0 ? 1 : 0);
		$this->jetzt += 86400;
		$this->neuerProzess();
		$e = $this->sichere();
		self::assertTrue($e['voll']);
		self::assertSame(0, $e['pruefung_fehler']);
		$this->neuerProzess();
		self::assertSame($this->gross, $this->inhalt($this->erste['stand'])['daten/alice/files/gross.bin']);
	}

	public function testBeschaedigterPackWirdErkanntUndErsetzt(): void {
		$p = $this->grosse()[0];
		$this->ziel->dateien[$p][1000000] = chr(ord($this->ziel->dateien[$p][1000000]) ^ 4);
		$r = $this->pruefe();
		self::assertSame(0, $r['auflisten']['fehlend']);
		self::assertSame(1, $r['lesen']['fehler']);
		$e = $this->sichere();
		self::assertTrue($e['voll']);
		$this->neuerProzess();
		self::assertSame($this->gross, $this->inhalt($e['stand'])['daten/alice/files/gross.bin']);
		// Der kaputte Pack liegt noch am Ziel, sein Inhalt ist ersetzt: kein Alarm mehr und kein weiteres volles Lesen
		self::assertArrayHasKey($p, $this->ziel->dateien);
		self::assertSame(0, $this->pruefe()['lesen']['fehler']);
		$this->jetzt += 60;
		self::assertFalse($this->sichere()['voll']);
	}

	/** Jede Auflistung hat ihre eigene Marke, auch viele in derselben Sekunde, mit zurückgestellter Uhr und ohne den Zähler. Sonst gälte ein fehlender Pack als gesehen. */
	public function testKeineMarkeZweimal(): void {
		$marken = [];
		for ($i = 0; $i < 1100; $i++) {
			if ($i === 1000) {
				$this->jetzt -= 86400;
			}
			if ($i === 1050) {
				$this->dienst(Konfig::class)->merken('liste_marke', 0);
			}
			$r = $this->dienst(Pruefung::class)->auflisten([]);
			$marken[] = $r['stand']['marke'];
		}
		self::assertCount(1100, array_unique($marken));
		$pack = $this->grosse()[0];
		unset($this->ziel->dateien[$pack]);
		do {
			$r = $this->dienst(Pruefung::class)->auflisten($r['stand']);
		} while (!$r['fertig']);
		// Diese Auflistung hatte ihn noch gesehen, die nächste vermisst ihn
		self::assertSame(1, $this->pruefe()['auflisten']['fehlend']);
	}

	/** Was fehlt, gibt es auch in der Quelle nicht mehr: Die Warnung bleibt über Wochen, auch wenn ein Lauf selbst nichts findet, und kommt höchstens einmal in der Woche neu. */
	public function testWarnungBleibtSolangeEinStandBeschaedigtIst(): void {
		$gemeldet = [];
		$this->beimMerken['gemeldet'] = function (array $w) use (&$gemeldet): array {
			$gemeldet[] = $w['pruefung']['zeit'] ?? null;
			return $w;
		};
		$this->einstellungen['komplettsicherung/aufbewahren_tage'] = 60;
		$p = $this->grosse()[0];
		$this->ziel->dateien[$p][1000000] = chr(ord($this->ziel->dateien[$p][1000000]) ^ 4);
		self::assertSame(1, $this->pruefe()['lesen']['fehler']);
		unlink($this->daten . '/alice/files/gross.bin');
		$ohneFund = 0;
		for ($i = 0; $i < 20; $i++) {
			$this->jetzt += 86400;
			$this->neuerProzess();
			$ohneFund += $this->sichere()['pruefung_fehler'] === 0 ? 1 : 0;
			self::assertNotNull($this->einstellungen['komplettsicherung/gemeldet']['pruefung'] ?? null, "Tag $i");
		}
		self::assertGreaterThan(5, $ohneFund);
		self::assertCount(3, $gemeldet);
		self::assertNotContains(null, $gemeldet);
		// Erst mit dem Stand geht auch die Warnung
		$this->dienst(Laufablage::class)->standWeg([$this->erste['stand']]);
		$this->dienst(Staende::class)->loeschen($this->erste['stand']);
		for ($i = 0; $i < 8; $i++) {
			$this->jetzt += 86400;
			$this->neuerProzess();
			$this->sichere();
		}
		self::assertArrayNotHasKey('pruefung', $this->einstellungen['komplettsicherung/gemeldet']);
	}

	/** Ein bekannter Schaden an einem Pack, den kein Stand mehr braucht, ist kein neuer Fund. Braucht ihn einer, schon. */
	public function testBekannterSchadenAnUeberfluessigem(): void {
		$p = $this->grosse()[0];
		$this->ziel->dateien[$p][1000000] = chr(ord($this->ziel->dateien[$p][1000000]) ^ 4);
		$wo = " WHERE name = '" . basename($p) . "'";
		$this->pdo->exec('UPDATE ks_lauf_pack SET vorgemerkt = ' . $this->jetzt . $wo);
		$zahl = function (): int {
			$this->jetzt += 60;
			return $this->pruefe()['lesen']['fehler'];
		};
		self::assertSame(1, $zahl(), 'noch nicht bekannt');
		self::assertSame(0, $zahl());
		$this->pdo->exec('UPDATE ks_lauf_pack SET vorgemerkt = 0' . $wo);
		self::assertSame(1, $zahl());
	}

	public function testVertauschtePacksWerdenErkannt(): void {
		$g = $this->grosse();
		[$this->ziel->dateien[$g[0]], $this->ziel->dateien[$g[1]]] = [$this->ziel->dateien[$g[1]], $this->ziel->dateien[$g[0]]];
		// Bei verschiedener Größe sagt es schon die Auflistung, bei gleicher findet es nur das Lesen
		$gleich = strlen($this->ziel->dateien[$g[0]]) === strlen($this->ziel->dateien[$g[1]]);
		self::assertSame($gleich ? 0 : 2, $this->pruefe()['auflisten']['fehlend']);
		$s = [];
		$this->pdo->exec('UPDATE ks_lauf_pack SET zustand = 0, geprueft = 0');
		do {
			$r = $this->dienst(Pruefung::class)->lesen($s, true);
			$s = $r['stand'];
		} while (!$r['fertig']);
		self::assertSame(2, $s['fehler']);
		$this->neuerProzess();
		$this->expectException(AblageFehler::class);
		$this->inhalt($this->erste['stand']);
	}

	public function testAllesLesenAuchWennDieUhrEinmalVorging(): void {
		$g = $this->grosse()[0];
		$this->ziel->dateien[$g][100] = $this->ziel->dateien[$g][100] === 'x' ? 'y' : 'x';
		$this->pdo->exec('UPDATE ks_lauf_pack SET geprueft = 9999999999');
		$s = [];
		do {
			$r = $this->dienst(Pruefung::class)->lesen($s, true);
			$s = $r['stand'];
		} while (!$r['fertig']);
		self::assertSame(1, $s['fehler']);
		self::assertSame((int)$this->pdo->query('SELECT COUNT(*) FROM ks_lauf_pack')->fetchColumn(), $s['gelesen']);
	}

	public function testGekuerzterPackFaelltInDerAuflistungAuf(): void {
		$p = $this->grosse()[0];
		$this->ziel->dateien[$p] = substr($this->ziel->dateien[$p], 0, -1);
		$r = $this->pruefe();
		self::assertSame([1, 1], [$r['auflisten']['fehlend'], $r['auflisten']['falsch']]);
	}

	/** Der einzige heile Stand darf nicht verschwinden, nur weil neuere, denen etwas fehlt, als vollständig zählen. */
	public function testBeschaedigteStaendeVerdraengenKeinenHeilen(): void {
		foreach (['tage' => 1, 'wochen' => 0, 'monate' => 0] as $was => $n) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $was] = $n;
		}
		unlink($this->daten . '/alice/files/gross.bin');
		$heil = $this->erste['stand'];
		$kaputt = [];
		for ($i = 0; $i < 2; $i++) {
			// Kommt nie wieder, lässt sich also später nicht ersetzen
			$this->datei('alice/files/nur-heute.bin', random_bytes(3000000 + $i));
			$this->jetzt += 3600;
			$this->neuerProzess();
			$kaputt[] = $this->sichere()['stand'];
		}
		unlink($this->daten . '/alice/files/nur-heute.bin');
		self::assertSame([false, false, false], array_column($this->dienst(Staende::class)->liste(), 'beschaedigt'));
		foreach ($this->grosse() as $p) {
			if (strlen($this->ziel->dateien[$p]) > 3000000 && strlen($this->ziel->dateien[$p]) < 4000000) {
				unset($this->ziel->dateien[$p]);
			}
		}
		for ($tag = 0; $tag < 2; $tag++) {
			$this->jetzt += 86400;
			$this->neuerProzess();
			$this->sichere();
			$l = array_column($this->dienst(Staende::class)->liste(), 'beschaedigt', 'id');
			self::assertEquals([$heil => false] + array_fill_keys($kaputt, true), array_intersect_key($l, [$heil => 1] + array_flip($kaputt)), (string)$tag);
		}
		self::assertSame($this->gross, $this->inhalt($heil)['daten/alice/files/gross.bin']);
		// Drei heile sind wieder da: Jetzt darf der älteste weg, und die beschädigten mit ihm
		$this->jetzt += 86400;
		$this->neuerProzess();
		$this->sichere();
		$this->jetzt += 86400;
		$this->neuerProzess();
		$this->sichere();
		self::assertSame([false, false, false], array_column($this->dienst(Staende::class)->liste(), 'beschaedigt'));
	}

	/** Was sich ersetzen ließ, macht den Stand wieder heil */
	public function testErsetzterStandGiltWiederAlsHeil(): void {
		unset($this->ziel->dateien[$this->grosse()[0]]);
		$this->jetzt += 86400;
		$this->neuerProzess();
		$this->sichere();
		self::assertSame([true], array_values(array_unique(array_column($this->dienst(Staende::class)->liste(), 'beschaedigt'))));
		$this->jetzt += 86400;
		$this->neuerProzess();
		self::assertTrue($this->sichere()['voll']);
		self::assertSame([false], array_values(array_unique(array_column($this->dienst(Staende::class)->liste(), 'beschaedigt'))));
	}

	public function testFremdeDateienBleibenLiegen(): void {
		$fremd = 'packs/ab/' . str_repeat('ab', 32) . '.kspack';
		$echt = $this->grosse()[0];
		$name = dirname($echt, 2) . '/ab/' . str_replace(basename($echt), str_repeat('ab', 32) . strstr(basename($echt), '.'), basename($echt));
		$this->ziel->dateien[$name] = random_bytes(5000);
		$this->ziel->dateien[$fremd . 'x'] = 'x';
		self::assertSame(1, $this->pruefe()['auflisten']['fremd']);
		$this->sichere();
		self::assertArrayHasKey($name, $this->ziel->dateien);
	}

	/** Ein echtes Verzeichnis an fremden Daten darf keine Blöcke ins Register bringen, sonst gälte Verlorenes als gesichert. */
	public function testFremdesVerzeichnisAnUnbrauchbarenDaten(): void {
		$p = $this->grosse()[0];
		$echt = $this->ziel->dateien[$p];
		$l = unpack('N', substr($echt, -4));
		self::assertIsArray($l);
		$ab = strlen($echt) - 4 - (int)$l[1];
		unset($this->ziel->dateien[$p]);
		$this->ziel->dateien[Namen::pack(str_repeat('ab', 32))] = random_bytes($ab) . substr($echt, $ab);
		$r = $this->pruefe();
		self::assertSame([1, 1], [$r['auflisten']['fehlend'], $r['auflisten']['fremd']]);
		$e = $this->sichere();
		$this->neuerProzess();
		self::assertSame($this->gross, $this->inhalt($e['stand'])['daten/alice/files/gross.bin']);
	}

	/** Dieselben Blöcke mit verändertem Inhalt, aber heilem Verzeichnis: erst das ganze Lesen zeigt es. */
	public function testVeraenderteBloeckeHeilesVerzeichnis(): void {
		$p = $this->grosse()[0];
		$this->ziel->dateien[$p][0] = chr(ord($this->ziel->dateien[$p][0]) ^ 1);
		self::assertSame(0, $this->pruefe()['auflisten']['fehlend']);
		$s = [];
		$this->pdo->exec('UPDATE ks_lauf_pack SET zustand = 0, geprueft = 0');
		do {
			$r = $this->dienst(Pruefung::class)->lesen($s, true);
			$s = $r['stand'];
		} while (!$r['fertig']);
		self::assertSame(1, $s['fehler']);
	}

	public function testVerzeichnisUndIndexVerlorenWerdenAusPacksWiederAufgebaut(): void {
		foreach ($this->ziel->namen('index') as $n) {
			$this->ziel->dateien[$n] = random_bytes(200);
		}
		$this->dienst(Blockregister::class)->leeren();
		$e = $this->sichere();
		self::assertSame(0, $e['pruefung_fehler']);
		self::assertSame(0, $e['zaehler']['gelesen_bytes'] > 0 && $e['neu_bytes'] > 1000000 ? 1 : 0);
		$this->neuerProzess();
		self::assertSame($this->gross, $this->inhalt($this->erste['stand'])['daten/alice/files/gross.bin']);
	}

	/** Ersatzpack und ausgefallener Pack nennen dieselben Blöcke; nach einem Neuaufbau muss der Ersatz gelten. */
	public function testErsatzGiltAuchNachNeuaufbau(): void {
		$p = $this->grosse()[0];
		$this->ziel->dateien[$p] = strrev($this->ziel->dateien[$p]);
		$this->pruefe();
		$this->jetzt += 86400;
		$e = $this->sichere();
		self::assertTrue($e['voll']);
		$this->dienst(Blockregister::class)->leeren();
		$this->neuerProzess();
		self::assertSame($this->gross, $this->inhalt($this->erste['stand'])['daten/alice/files/gross.bin']);
	}

	public function testNeuerServerMitNotfallschluessel(): void {
		$this->einstellungen = [];
		$this->pdo->exec('DELETE FROM ks_block');
		$this->pdo->exec('DELETE FROM ks_lauf_pack');
		$this->pdo->exec('DELETE FROM ks_lauf_index');
		$this->neuerProzess();
		$d = $this->dienst(AblageDienst::class);
		self::assertFalse($d->eingerichtet());
		self::assertSame(false, $d->erkennen()['eigene'] ?? null);
		$d->verbinden($this->notfall);
		self::assertCount(1, $this->dienst(Staende::class)->liste());
		// Lesen geht erst, wenn der Index geladen ist; das macht der erste Zugriff
		self::assertSame($this->gross, $this->inhalt($this->erste['stand'])['daten/alice/files/gross.bin']);
	}

	/** Verbundener Speicher mit vorhandener Sicherung: erkennen, mit Passwort öffnen, Verzeichnis laden */
	public function testVorhandeneAblageMitPasswortOeffnen(): void {
		$this->dienst(AblageDienst::class)->passwortSetzen('ein langes Passwort');
		$this->dienst(AblageDienst::class)->vergessen();
		$this->neuerProzess();
		$d = $this->dienst(AblageDienst::class);
		self::assertFalse($d->eingerichtet());
		self::assertSame([true, false], [$d->erkennen()['passwort'] ?? null, $d->erkennen()['eigene'] ?? null]);
		try {
			$d->verbinden('ein anderes Passwort', true);
			self::fail('falsches Passwort');
		} catch (AblageFehler $e) {
			self::assertSame(AblageFehler::SCHLUESSEL, $e->getMessage());
		}
		self::assertFalse($d->eingerichtet());
		$d->verbinden('ein langes Passwort', true);
		self::assertTrue($d->eingerichtet() && $d->bestaetigt());
		self::assertTrue($this->dienst(Verzeichnis::class)->laden(new Zeitbudget(20)));
		$this->jetzt += 60;
		self::assertLessThan(1000000, $this->sichere()['neu_bytes']);
		self::assertCount(2, $this->dienst(Staende::class)->namen());
	}

	public function testGeloeschteKopfdateiWirdErneuertAberNieEinLeeresZielBefuellt(): void {
		$kopf = $this->ziel->dateien['kopf.json'];
		unset($this->ziel->dateien['kopf.json']);
		self::assertSame('erneuert', $this->dienst(AblageDienst::class)->kopfPruefen());
		self::assertSame($kopf, $this->ziel->dateien['kopf.json']);

		$this->ziel->dateien = [];
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame('block_fehlt', $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null);
		self::assertSame([], $this->ziel->dateien);
	}

	public function testBeschaedigteKopfdateiDieSichNichtErsetzenLaesst(): void {
		$gut = $this->ziel->dateien['kopf.json'];
		$this->ziel->dateien['kopf.json'] = '{}';
		$this->ziel->papierkorb = 0;
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		self::assertContains('kopf_alt', $e['hinweise']);
		$this->ziel->papierkorb = null;
		$this->neuerProzess();
		self::assertSame([], $this->sichere()['hinweise']);
		self::assertSame($gut, $this->ziel->dateien['kopf.json']);
	}

	public function testAnlegenUeberschreibtKeineVorhandeneAblage(): void {
		$vorher = $this->ziel->dateien;
		foreach ([$vorher, array_diff_key($vorher, ['kopf.json' => 1])] as $dateien) {
			$ziel = new RamZiel();
			$ziel->dateien = $dateien;
			try {
				$this->dienst(AblageDienst::class)->anlegen($ziel);
				self::fail('überschrieben');
			} catch (AblageFehler $e) {
				self::assertSame(AblageFehler::BELEGT, $e->getMessage());
			}
			self::assertSame($dateien, $ziel->dateien);
		}
	}

	public function testStandMitFremdemNamenWirdNichtGelesen(): void {
		$alt = $this->ziel->namen('staende')[0];
		$neu = str_replace('2025', '2024', $alt);
		self::assertNotSame($alt, $neu);
		$this->ziel->dateien[$neu] = $this->ziel->dateien[$alt];
		$lesbar = array_column($this->dienst(Staende::class)->liste(), 'lesbar');
		sort($lesbar);
		self::assertSame([false, true], $lesbar);
	}

	public function testNichtsLesbaresAmZiel(): void {
		$alles = implode('', $this->ziel->dateien) . implode('', array_keys($this->ziel->dateien));
		foreach (['klein.txt', 'gross.bin', 'alice', 'spielapp', 'geheim-im-test', 'INSERT 1', 'octest', '35.0.3'] as $wort) {
			self::assertFalse(str_contains($alles, $wort), $wort);
		}
	}
}
