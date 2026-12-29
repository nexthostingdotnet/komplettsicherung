<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Lauf;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Kopf;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Sperre;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Sicherungslauf;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use PHPUnit\Framework\Attributes\DataProvider;

/** Die Uhr des Servers wird mitten in der Arbeit zurückgestellt. Wie viel Zeit vergangen ist, muss trotzdem stimmen. */
final class UhrTest extends Mehrserver {
	private const STUNDE = 3600;

	protected function setUp(): void {
		parent::setUp();
		$this->einrichten();
		$this->regeln(1);
		$this->datei('alice/files/a.txt', 'a');
	}

	/** So viele Sekunden vergehen, und die Uhr zeigt danach eine Stunde weniger als vorher */
	private function vergehen(int $sekunden): void {
		Wanduhr::$vergangen += $sekunden;
		Wanduhr::$versatz -= self::STUNDE;
		$this->jetzt -= self::STUNDE;
	}

	public function testZeitbudgetVerlaengertSichNicht(): void {
		$b = new Zeitbudget(20);
		$ohne = new Zeitbudget(null);
		self::assertFalse($b->abgelaufen());
		$this->vergehen(19);
		self::assertFalse($b->abgelaufen());
		self::assertLessThanOrEqual(1.0, $b->rest());
		$this->vergehen(1);
		self::assertTrue($b->abgelaufen());
		self::assertSame(0.0, $b->rest());
		self::assertFalse($ohne->abgelaufen());
		self::assertSame(INF, $ohne->rest());
		// Schlief der Rechner, steht die eine Uhr, und nur die andere weiß es
		$b = new Zeitbudget(20);
		Wanduhr::$versatz += self::STUNDE;
		self::assertTrue($b->abgelaufen());
	}

	/** Eine Zeitscheibe ohne Zeit macht genau einen Schritt, sonst liefe eine Anfrage über ihr Ende hinaus. */
	public function testZeitscheibeEndetAuchWennDieUhrSpringt(): void {
		$schritte = function (?float $sprung): int {
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			for ($i = 0; !in_array($this->dienst(Laufablage::class)->lesen($id)['zustand'] ?? '', [Sicherungslauf::ABSCHLIESSEN, 'fertig'], true); $i++) {
				$this->neuerProzess();
				$this->jetzt++;
				// Nach dem Beginn der Zeitscheibe, vor dem ersten Nachsehen
				$budget = new Zeitbudget(0);
				Wanduhr::$sprung = $sprung === null ? null : [0, $sprung];
				$this->dienst(Laufdienst::class)->weiter($budget);
			}
			$this->zuEnde($id);
			$this->jetzt += self::TAG;
			return $i;
		};
		$this->sichere();
		$this->jetzt += self::TAG;
		$ohne = $schritte(null);
		self::assertGreaterThan(5, $ohne);
		self::assertSame($ohne, $schritte(-2.9));
	}

	/** @return array<string, array{string}> */
	public static function stellen(): array {
		return ['vor dem Stand' => [Sicherungslauf::ABSCHLIESSEN], 'vor dem Löschen' => ['index']];
	}

	/**
	 * Ein langer Lauf, die Uhr wird zurückgestellt, seine Sperre am Ziel läuft ab, ein anderer Server übernimmt: Das muss er merken, bevor er
	 * dort noch einen Stand schreibt oder Packs löscht, auf die der andere inzwischen baut.
	 */
	#[DataProvider('stellen')]
	public function testMerktDieUebernahmeTrotzZurueckgestellterUhr(string $stelle): void {
		for ($tag = 0; $tag < 24; $tag++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(300000));
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$reif = false;
			$id = $this->bis(static function (string $z, array $d) use ($stelle, &$reif): bool {
				$reif = $z === $stelle || ($z === Sicherungslauf::AUFRAEUMEN && ($d['schritt'] ?? '') === 'aufraeumen' && ($d['st']['schritt'] ?? '') === $stelle);
				return $reif || in_array($z, ['fertig', 'fehler', 'abgebrochen'], true);
			});
			if ($reif) {
				break;
			}
		}
		self::assertTrue($reif);
		$haupt = $this->dienst(AblageDienst::class)->ablage()->haupt();
		$fest = $this->festhalten();
		$gefaehrlich = 0;
		$gemerkt = 0;
		try {
			for ($n = 1; ; $n++) {
				$this->zurueckZu($fest);
				$dazwischen = false;
				$this->ziel->beiAufruf = [$n, function () use ($haupt, &$dazwischen): void {
					$dazwischen = true;
					$this->vergehen(1900);
					$neu = Kopf::lesen($this->ziel->dateien[Namen::KOPF])->mitBesitzer(bin2hex(random_bytes(16)), 'b', $this->jetzt, $haupt);
					$this->ziel->dateien[Namen::KOPF] = $neu->text();
					unset($this->ziel->dateien[Namen::SPERRE]);
					$this->ziel->protokoll = [];
				}];
				$this->ziel->protokoll = [];
				$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
				Wanduhr::richtig();
				if (!$dazwischen) {
					break;
				}
				// Was gerade unterwegs war, als es ihn traf, lässt sich nicht zurückholen; danach darf nichts mehr kommen
				$danach = preg_grep('~^(schreiben staende/|loeschen packs/)~', array_slice($this->ziel->protokoll, 1)) ?: [];
				$gefaehrlich += $danach === [] ? 0 : 1;
				$gemerkt += ($this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null) === AblageFehler::ANDERER_SERVER ? 1 : 0;
			}
		} finally {
			self::vergessen($fest);
		}
		self::assertSame(0, $gefaehrlich, "$gemerkt von $n gemerkt");
		self::assertGreaterThan(5, $gemerkt);
	}

	/** Gegenüber anderen Rechnern gilt die Vermietung zehn Minuten nach deren Uhr: Verlängert wird sie, wenn die Zeit um ist, nicht wenn die Uhr es sagt. */
	public function testVermietungWirdVerlaengert(): void {
		$miete = $this->dienst(Vermietung::class);
		self::assertTrue($miete->nehmen());
		$miete->verlaengern();
		$this->pdo->exec("UPDATE ks_lauf_miete SET marke = 'anderer Rechner'");
		$miete->verlaengern();
		$this->vergehen(60);
		try {
			$miete->verlaengern();
			self::fail('arbeitet neben einem anderen weiter');
		} catch (LaufFehler $e) {
			self::assertSame(LaufFehler::VERMIETUNG_VERLOREN, $e->getMessage());
		}
	}

	public function testSperreAmZielWirdErneuert(): void {
		$sperre = $this->dienst(Sperre::class);
		$sperre->nehmen();
		$this->ziel->protokoll = [];
		$sperre->erneuern();
		self::assertSame([], $this->ziel->protokoll);
		$this->vergehen(300);
		$sperre->erneuern();
		self::assertContains('schreiben ' . Namen::SPERRE, $this->ziel->protokoll);
	}

	/**
	 * Gesichert wurde eine halbe Minute nach der Änderung. Danach springt die Uhr so weit zurück, und die Datei wird noch einmal geändert:
	 * gleiche Größe, gleicher Zeitstempel. Das darf nicht als unverändert gelten.
	 */
	public function testGleicherZeitstempelNachZurueckgestellterUhr(): void {
		$datei = $this->daten . '/alice/files/a.txt';
		$zeiten = static function () use ($datei): array {
			clearstatcache(true, $datei);
			$s = stat($datei);
			return $s === false ? [] : [$s['size'], $s['mtime'], $s['ctime'], $s['ino']];
		};
		for ($i = 0; $i < 20; $i++) {
			while (fmod(\microtime(true), 1.0) > 0.1) {
				usleep(20000);
			}
			file_put_contents($datei, "alt$i");
			$vorher = $zeiten();
			Wanduhr::$versatz = 30.0;
			$this->sichere();
			Wanduhr::richtig();
			file_put_contents($datei, "neu$i");
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			if ($zeiten() === $vorher) {
				self::assertSame("neu$i", $this->inhalt($this->sichere()['stand'])['daten/alice/files/a.txt']);
				return;
			}
		}
		self::markTestSkipped('zu langsam für zwei Änderungen in derselben Sekunde');
	}

	/** Die Uhr ging einen Monat vor, dabei gab es einen Fehler mit Pause. Zurückgestellt darf die Pause keinen Monat dauern. */
	public function testPauseNachEinemFehlerBleibtKurz(): void {
		$richtig = $this->jetzt;
		$this->jetzt += 30 * self::TAG;
		$id = $this->dienst(Laufdienst::class)->sichern('zeitplan');
		$this->ziel->fehler = ZielFehler::VERBINDUNG;
		$this->ziel->fehlerZahl = 100;
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$this->ziel->fehlerZahl = 0;
		self::assertFalse($this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null)), 'noch Pause');
		$this->jetzt = $richtig;
		$this->neuerProzess();
		self::assertTrue($this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null)));
		self::assertSame('fertig', $this->dienst(Laufablage::class)->lesen($id)['zustand'] ?? null);
	}
}
