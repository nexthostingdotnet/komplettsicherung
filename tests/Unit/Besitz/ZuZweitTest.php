<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Besitz;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Command\Uebernehmen;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Sicherungslauf;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use Symfony\Component\Console\Tester\CommandTester;

/** Zwei Nextclouds an derselben Ablage: Immer nur eine schreibt und räumt auf, und beim Wechsel geht nichts verloren. */
final class ZuZweitTest extends Mehrserver {
	private string $schluessel = '';

	protected function setUp(): void {
		parent::setUp();
		$this->schluessel = $this->einrichten();
		$this->regeln(1);
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$this->dazu('b');
		$this->datei('bob/files/bleibt.txt', 'bleibt auch');
		$this->ist('a');
	}

	/** Eine weitere Nextcloud verbindet sich mit der Ablage; ab hier ist es ihr Prozess */
	private function dazu(string $wer): void {
		$this->neuerProzess();
		$this->andere[$this->wer] = $this->zustand();
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->einstellungen = [];
		$this->daten = $this->wurzel . '/daten-' . $wer;
		mkdir($this->daten);
		touch($this->daten . '/.ncdata');
		$this->system = ['datadirectory' => $this->daten, 'instanceid' => 'ocanders' . $wer] + $this->system;
		$this->neuerProzess();
		$this->wer = $wer;
		$this->dienst(AblageDienst::class)->verbinden($this->schluessel);
		$this->regeln(1);
	}

	/** Die Seite von b zeigt a, inzwischen hat c übernommen: Der Klick auf b galt nicht c. */
	public function testZustimmungGiltNurFuerDenGesehenenBesitzer(): void {
		$this->sichere();
		$this->dazu('c');
		$this->ist('b');
		$gesehen = $this->dienst(Besitzwechsel::class)->noetig()['stand'] ?? '';
		self::assertNotSame('', $gesehen);
		self::assertStringNotContainsString($this->dienst(AblageDienst::class)->besitzer()['wert'], $gesehen);
		$this->uebernehmen('c');
		$this->ist('b');
		$this->geaendert();
		$kopf = $this->ziel->dateien[Namen::KOPF];
		$this->abgelehnt($gesehen);
		self::assertSame($kopf, $this->ziel->dateien[Namen::KOPF]);
		self::assertSame([], array_values(array_filter($this->geaendert(), static fn (string $z): bool => !str_contains($z, Namen::SPERRE))));
		self::assertArrayNotHasKey(Namen::SPERRE, $this->ziel->dateien);
		// Seitdem kennt b den neuen Besitzer, und c sichert ungestört weiter
		$zu_c = $this->dienst(Besitzwechsel::class)->noetig()['stand'] ?? '';
		self::assertNotSame($gesehen, $zu_c);
		$this->ist('c');
		self::assertNull($this->versuche());
		// Auch wenn a wieder führt, ist es nicht mehr der Stand, den b gesehen hat
		$this->uebernehmen('a');
		$this->ist('b');
		foreach ([$zu_c, $gesehen, ''] as $alt) {
			$this->abgelehnt($alt);
		}
		// Einmal neu hingesehen, dann geht es
		$this->uebernehmen('b');
		self::assertNull($this->versuche());
	}

	/** Auf der Befehlszeile ebenso: Der zweite Aufruf braucht den Wert, den der erste genannt hat */
	public function testBefehlUebernimmtNurVomGenannten(): void {
		$this->sichere();
		$rufen = function (?string $wert): string {
			$t = new CommandTester(new Uebernehmen($this->sprachen(), $this->dienst(AblageDienst::class), $this->dienst(Besitzwechsel::class)));
			$t->execute($wert === null ? [] : ['--bestaetigen' => $wert]);
			$this->neuerProzess();
			return $t->getStatusCode() . ' ' . $t->getDisplay();
		};
		$wert = static fn (string $aus): string => preg_match('/--bestaetigen=([0-9a-f]{32})$/m', $aus, $m) === 1 ? $m[1] : self::fail($aus);
		$this->dazu('c');
		$this->ist('b');
		$gesehen = $wert($rufen(null));
		$this->uebernehmen('c');
		$this->ist('b');
		// Inzwischen kennt b den neuen Besitzer schon, genannt hat der Befehl ihn aber noch nicht
		$this->hinsehen();
		foreach ([$gesehen, ''] as $falsch) {
			self::assertStringStartsNotWith('0 ', $rufen($falsch));
			self::assertNotNull($this->dienst(Besitzwechsel::class)->noetig());
		}
		self::assertStringStartsWith('0 ', $rufen($wert($rufen(null))));
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
	}

	/** Ein neues Passwort des Besitzers erhöht die Nummer, aber der Besitzer bleibt derselbe */
	public function testNeuesPasswortDesBesitzersEntwertetDieZustimmungNicht(): void {
		$this->sichere();
		$this->ist('b');
		$gesehen = $this->dienst(Besitzwechsel::class)->noetig()['stand'] ?? '';
		$this->ist('a');
		$this->dienst(AblageDienst::class)->passwortSetzen('ein neues Passwort');
		$this->ist('b');
		$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
	}

	private function abgelehnt(string $gesehen): void {
		try {
			$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
			self::fail('dem hat niemand zugestimmt');
		} catch (AblageFehler $e) {
			self::assertSame(AblageFehler::BESITZER_GEAENDERT, $e->getMessage());
		}
		$this->neuerProzess();
		self::assertNotNull($this->dienst(Besitzwechsel::class)->noetig());
	}

	public function testVerbundenerServerDarfNurLesen(): void {
		$stand = $this->sichere()['stand'];
		$kopf = $this->ziel->dateien[Namen::KOPF];
		$this->ist('b');
		$this->system['overwrite.cli.url'] = 'https://neu.example.org';
		$this->geaendert();
		$b = $this->dienst(Besitzwechsel::class)->noetig();
		self::assertSame(gethostname(), $b['name'] ?? null);
		self::assertSame('bleibt', $this->inhalt($stand)['daten/alice/files/bleibt.txt']);
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
		foreach ([fn () => $this->dienst(AblageDienst::class)->notfallNeu(), fn () => $this->dienst(AblageDienst::class)->passwortSetzen('ein neues Passwort')] as $tun) {
			try {
				$tun();
				self::fail('darf er nicht');
			} catch (AblageFehler $e) {
				self::assertSame(AblageFehler::ANDERER_SERVER, $e->getMessage());
			}
		}
		// Auch einen verschwundenen Kopf erneuert nur der Besitzer
		unset($this->ziel->dateien[Namen::KOPF]);
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
		$this->ziel->dateien[Namen::KOPF] = $kopf;
		self::assertSame([], $this->geaendert());
		// Der Zeitplan versucht es gar nicht erst
		$this->einstellungen['komplettsicherung/zeitplan_an'] = true;
		self::assertFalse($this->dienst(Laufdienst::class)->faellig());
		$this->ist('a');
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
		self::assertNull($this->versuche());
	}

	public function testDerAlteHoertAufUndKannWiederUebernehmen(): void {
		$this->sichere();
		$this->ist('b');
		$this->system['overwrite.cli.url'] = 'https://neu.example.org';
		$this->uebernehmen('b');
		$text = $this->ziel->dateien[Namen::KOPF];
		self::assertStringNotContainsString('example.org', $text);
		self::assertStringNotContainsString(gethostname(), $text);
		self::assertTrue($this->sichere()['voll']);
		$this->ist('a');
		$this->einstellungen['komplettsicherung/zeitplan_an'] = true;
		$this->jetzt += self::TAG;
		self::assertTrue($this->dienst(Laufdienst::class)->faellig());
		$this->geaendert();
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
		self::assertSame([], $this->geaendert());
		// Gleich beim ersten Mal, mit Namen, und dann ist Ruhe
		self::assertSame('neu.example.org (' . gethostname() . ')', $this->einstellungen['komplettsicherung/gemeldet'][Melder::ANDERER_SERVER]['stufe'] ?? null);
		self::assertFalse($this->dienst(Laufdienst::class)->faellig());
		$this->uebernehmen('a');
		self::assertArrayNotHasKey(Melder::ANDERER_SERVER, $this->einstellungen['komplettsicherung/gemeldet']);
		self::assertSame(0, $this->sichere()['pruefung_fehler']);
		$this->ist('b');
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
		$this->allesHeil();
	}

	/** Die Kennung liegt im Datenverzeichnis: Eine zurückgeholte Datenbank mit derselben instanceid macht noch keinen Besitzer. */
	public function testZurueckgeholteNextcloudIstEinNeuerServer(): void {
		$this->sichere();
		$this->ist('b');
		$a = $this->andere['a'];
		$this->einstellungen = $a['einstellungen'];
		$this->system['instanceid'] = 'octest';
		$this->neuerProzess();
		self::assertNotNull($this->dienst(Besitzwechsel::class)->noetig());
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
		$this->dienst(Besitzwechsel::class)->bestaetigen($this->hinsehen());
		self::assertNull($this->versuche());
		$this->ist('a');
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
	}

	public function testDerBesitzerRaeumtAuchDieStaendeDesVorgaengersAuf(): void {
		$this->regeln(20);
		for ($tag = 0; $tag < 20; $tag++) {
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$this->datei('alice/files/taeglich.bin', random_bytes(300000));
			$this->sichere();
		}
		self::assertSame(['octest' => 20], $this->zahl());
		$this->uebernehmen('b');
		$this->regeln(4);
		for ($tag = 0; $tag < 30; $tag++) {
			$this->jetzt += self::TAG;
			$this->ist('b');
			self::assertSame(0, $this->sichere()['pruefung_fehler'], (string)$tag);
		}
		self::assertSame(['ocandersb' => 4], $this->zahl());
		// Auch der Platz ist wieder frei: 6 MB waren es
		self::assertLessThan(700000, array_sum(array_map(strlen(...), $this->ziel->dateien)));
		$this->allesHeil();
	}

	/** Mitten in einem Lauf des alten Servers, der lange still stand: Er schreibt keinen Stand mehr und löscht nichts. */
	public function testUebernahmeWaehrendEinesStehendenLaufs(): void {
		$inhalt = random_bytes(200000);
		foreach ([Sicherungslauf::DATEIEN, Sicherungslauf::NACHSEHEN, Sicherungslauf::ABSCHLIESSEN, 'vormerken', 'index', 'alter_index', 'packs'] as $stelle) {
			$this->ist('a');
			if ($this->dienst(Besitzwechsel::class)->noetig() !== null) {
				$this->uebernehmen('a');
			}
			$this->datei('alice/files/kommt-wieder.bin', $inhalt);
			$this->sichere();
			unlink($this->daten . '/alice/files/kommt-wieder.bin');
			$reif = false;
			for ($tag = 0; $tag < 24 && !$reif; $tag++) {
				$this->jetzt += self::TAG;
				$this->ist('a');
				$id = $this->bis(static function (string $z, array $d) use ($stelle, &$reif): bool {
					$reif = $z === $stelle || ($z === Sicherungslauf::AUFRAEUMEN && ($d['schritt'] ?? '') === 'aufraeumen' && ($d['st']['schritt'] ?? '') === $stelle);
					return $reif || in_array($z, ['fertig', 'fehler', 'abgebrochen'], true);
				});
			}
			self::assertTrue($reif, $stelle);
			$this->ist('b');
			$gesehen = $this->hinsehen();
			try {
				// Der andere arbeitet vielleicht noch
				$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
				self::fail('Sperre gilt noch');
			} catch (AblageFehler $e) {
				self::assertSame([AblageFehler::BELEGT, Namen::SPERRE], [$e->getMessage(), $e->stelle()]);
			}
			$this->jetzt += 7200;
			$this->ist('b');
			$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
			$this->datei('bob/files/auch-das.bin', $inhalt);
			$stand = $this->sichere()['stand'];
			$this->ist('a');
			$this->jetzt += 7200;
			$this->geaendert();
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			self::assertSame(AblageFehler::ANDERER_SERVER, $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null, $stelle);
			self::assertSame([], $this->geaendert(), $stelle);
			// Auch wenn er danach wieder übernimmt, gilt nichts mehr, was er vorher löschen wollte
			$this->uebernehmen('a');
			self::assertSame(0, $this->sichere()['pruefung_fehler'], $stelle);
			$this->neuerProzess();
			self::assertSame($inhalt, $this->inhalt($stand)['daten/bob/files/auch-das.bin'], $stelle);
			$this->allesHeil();
			$this->ist('b');
			unlink($this->daten . '/bob/files/auch-das.bin');
		}
	}

	/**
	 * Beide übernehmen im selben Augenblick, an jeder Stelle ineinander verschränkt: Danach sichert genau einer. Ohne Sperre bleibt nur der
	 * Augenblick zwischen dem letzten Vergleich und dem Schreiben, in dem beide durchkommen; sonst merkt es der zweite.
	 */
	public function testBeideUebernehmenGleichzeitig(): void {
		$this->sichere();
		$gewonnen = [];
		$beide = 0;
		for ($n = 1; ; $n++) {
			foreach (['a' => 1, 'b' => 2] as $wer => $_) {
				$this->ist($wer);
				$this->einstellungen['komplettsicherung/sperre_marke'] = [];
			}
			unset($this->ziel->dateien[Namen::SPERRE]);
			$dazwischen = false;
			$durch = 0;
			$this->ist('b');
			$b = $this->hinsehen();
			$this->ist('a');
			$a = $this->hinsehen();
			$this->ziel->beiAufruf = [$n, function () use (&$dazwischen, &$durch, $b): void {
				$dazwischen = true;
				$this->ist('b');
				// Auch ohne die Sperre, die er bei verzögerten Zielen nicht sieht
				unset($this->ziel->dateien[Namen::SPERRE]);
				$durch += $this->gelingt($b);
				$this->ist('a');
			}];
			$durch += $this->gelingt($a);
			self::assertGreaterThan(0, $durch, (string)$n);
			$beide += $durch - 1;
			$this->ziel->beiAufruf = null;
			$ohne = [];
			foreach (['a', 'b', 'a', 'b'] as $wer) {
				$this->ist($wer);
				$this->jetzt += 3600;
				$ohne[$wer] = $this->versuche();
			}
			asort($ohne);
			self::assertSame([null, AblageFehler::ANDERER_SERVER], array_values($ohne), (string)$n);
			$gewonnen[array_key_first($ohne)] = true;
			if (!$dazwischen) {
				break;
			}
		}
		self::assertCount(2, $gewonnen);
		self::assertLessThanOrEqual(1, $beide);
		self::assertGreaterThan(8, $n);
	}

	private function gelingt(string $gesehen): int {
		try {
			$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
			return 1;
		} catch (AblageFehler $e) {
			self::assertContains($e->getMessage(), [AblageFehler::BELEGT, AblageFehler::ANDERER_SERVER, AblageFehler::BESITZER_GEAENDERT]);
			return 0;
		}
	}

	/** Der Prozess stirbt beim Übernehmen an jeder Stelle; danach geht es noch einmal, oder es gilt schon. */
	public function testAbbruchBeimUebernehmen(): void {
		$this->sichere();
		foreach ([false, true] as $danach) {
			for ($n = 1; ; $n++) {
				$this->ist('a');
				if ($this->dienst(Besitzwechsel::class)->noetig() !== null) {
					$this->jetzt += 3600;
					$this->uebernehmen('a');
				}
				$this->jetzt += 3600;
				$this->ist('b');
				$gesehen = $this->hinsehen();
				$this->neuerProzess();
				$this->ziel->todBei = $n;
				$this->ziel->todDanach = $danach;
				try {
					$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
				} catch (Tod) {
				}
				$tot = $this->ziel->leben->tot;
				$this->neuerProzess();
				$this->jetzt += 3600;
				$b = $this->versuche();
				$this->ist('a');
				$a = $this->versuche();
				self::assertContains([$a, $b], [[null, AblageFehler::ANDERER_SERVER], [AblageFehler::ANDERER_SERVER, null]], (string)$n);
				$this->ist('b');
				if ($b !== null) {
					$this->jetzt += 3600;
					$this->uebernehmen('b');
					self::assertNull($this->versuche());
				}
				if (!$tot) {
					break;
				}
			}
			self::assertGreaterThan(6, $n);
		}
		$this->allesHeil();
	}
}
