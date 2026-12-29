<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Umpacken;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageZugang;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackDatei;
use OCA\Komplettsicherung\Ablage\Platzreserve;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Umpacker;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use PHPUnit\Framework\Attributes\TestWith;

/** Was am vollen Ziel anders ist: Umgepackt wird auch für wenig, und was dabei leer wurde, geht schon am nächsten Tag. Alles andere behält seine Frist. */
final class EngTest extends Mehrserver {
	private const STUNDE = 3600;

	/** @var array<string, string> Dateien, die in jedem neuen Stand stehen müssen */
	private array $soll = [];

	protected function setUp(): void {
		parent::setUp();
		$this->regeln(1);
		$this->einrichten();
	}

	/** @return array{string, ?string} Zustand und Fehler */
	private function lauf(int $spaeter = self::TAG): array {
		$this->jetzt += $spaeter;
		$this->neuerProzess();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$l = $this->dienst(Laufablage::class)->lesen($id);
		return [$l['zustand'] ?? '', $l['fehler'] ?? null];
	}

	/**
	 * Ein Pack, aus dem die Hälfte keiner mehr braucht, und ein voller Speicher, in den die neue Datei erst passt, wenn er weg ist.
	 *
	 * @return array{alt: string, neu: string, packs: list<string>} neu = in ihm steht jetzt, was vom alten gebraucht wird; packs = alle, die es vorher gab
	 */
	private function umgepacktAmVollenZiel(): array {
		for ($i = 0; $i < 6; $i++) {
			$x = random_bytes(150000);
			$this->datei("alice/files/$i.bin", $x);
			if ($i % 2 === 0) {
				$this->soll["daten/alice/files/$i.bin"] = $x;
			}
		}
		self::assertSame('fertig', $this->lauf()[0]);
		$alt = $this->ziel->namen('packs');
		usort($alt, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		foreach ([1, 3, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		// Der normale Durchgang ist noch lange nicht dran
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = $this->jetzt + 2 * self::TAG;
		$this->einstellungen['komplettsicherung/umpacken_zuletzt'] = $this->jetzt + 2 * self::TAG;
		for ($i = 0; $i < 3; $i++) {
			self::assertSame('fertig', $this->lauf()[0]);
		}
		$packs = $this->ziel->namen('packs');
		$this->ziel->grenze = $this->ziel->belegt() + 500000;
		$this->soll['daten/alice/files/neu.bin'] = random_bytes(800000);
		$this->datei('alice/files/neu.bin', $this->soll['daten/alice/files/neu.bin']);
		self::assertSame(['fehler', 'voll'], $this->lauf());
		$neu = array_values(array_diff($this->ziel->namen('packs'), $packs));
		self::assertCount(1, $neu);
		self::assertStringStartsWith('>', (string)$this->pdo->query("SELECT nr FROM ks_lauf_pack WHERE name = '" . basename($alt[0]) . "'")->fetchColumn());
		return ['alt' => $alt[0], 'neu' => $neu[0], 'packs' => $packs];
	}

	private function heil(): void {
		$this->neuerProzess();
		$namen = $this->dienst(Staende::class)->namen();
		sort($namen);
		foreach ($namen as $s) {
			$da = $this->inhalt($s);
		}
		foreach ($this->soll as $p => $inhalt) {
			self::assertTrue(($da[$p] ?? '') === $inhalt, $p);
		}
	}

	/** Am nächsten Tag ist der alte weg und die Sicherung gelingt. Vorher bleibt er, und gelöscht wird er erst, nachdem der neue noch einmal ganz gelesen ist. */
	public function testUmgepacktesGehtAmNaechstenTag(): void {
		$u = $this->umgepacktAmVollenZiel();
		self::assertSame(['fehler', 'voll'], $this->lauf(2 * self::STUNDE));
		self::assertContains($u['alt'], $this->ziel->namen('packs'));
		self::assertSame(['fehler', 'voll'], $this->lauf(17 * self::STUNDE));
		self::assertContains($u['alt'], $this->ziel->namen('packs'));
		$ganz = null;
		$geloescht = null;
		$this->ziel->beimLesen = function (string $n) use ($u, &$ganz): void {
			$ganz = $n === $u['neu'] ? count($this->ziel->protokoll) : $ganz;
		};
		$this->ziel->beimLoeschen = function (string $n) use ($u, &$ganz, &$geloescht): void {
			if ($n === $u['alt']) {
				$geloescht = $ganz;
			}
		};
		self::assertSame(['fertig', null], $this->lauf(5 * self::STUNDE));
		self::assertNotContains($u['alt'], $this->ziel->namen('packs'));
		self::assertNotNull($geloescht, 'der neue war vorher nicht ganz gelesen');
		$this->heil();
	}

	/** Ist der neue Pack beschädigt, bleibt der alte, denn dann liegt in ihm die einzige heile Kopie. */
	public function testNeuerBeschaedigt(): void {
		$u = $this->umgepacktAmVollenZiel();
		$this->ziel->dateien[$u['neu']][100000] = chr(ord($this->ziel->dateien[$u['neu']][100000]) ^ 1);
		$this->lauf();
		self::assertContains($u['alt'], $this->ziel->namen('packs'));
		$this->ziel->grenze = null;
		for ($i = 0; $i < 3; $i++) {
			self::assertSame('fertig', $this->lauf()[0]);
		}
		$this->heil();
	}

	/** Was nur überflüssig ist, weil ein Stand gelöscht wurde, wartet auch am vollen Ziel die ganze Woche. */
	public function testAnderesBehaeltSeineFrist(): void {
		for ($i = 0; $i < 5; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(400000));
			self::assertSame('fertig', $this->lauf()[0]);
		}
		$this->ziel->grenze = $this->ziel->belegt() + 1000;
		$seit = [];
		$this->ziel->beimLoeschen = function (string $n) use (&$seit): void {
			if (str_starts_with($n, 'packs/')) {
				$z = $this->pdo->query("SELECT nr, im_index, vorgemerkt FROM ks_lauf_pack WHERE name = '" . basename($n) . "'")->fetch(\PDO::FETCH_ASSOC);
				// Einen eigenen Pack eines gescheiterten Laufs kennt das Verzeichnis da schon nicht mehr
				if ($z !== false && !str_starts_with((string)$z['nr'], '>')) {
					$seit[] = $this->jetzt - (int)$z['vorgemerkt'];
				}
			}
		};
		for ($i = 0; $i < 14; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(400000));
			$this->lauf();
		}
		self::assertNotSame([], $seit);
		self::assertGreaterThanOrEqual(7 * self::TAG, min($seit));
	}

	/** Eigene Packs gescheiterter Läufe dürfen dem Umpacken weichen, aber nur, wenn sicher nie ein Stand oder Index sie nannte. */
	public function testGescheiterte(): void {
		$this->datei('alice/files/a.bin', random_bytes(400000));
		self::assertSame('fertig', $this->lauf()[0]);
		$r = $this->dienst(Blockregister::class);
		$epoche = $this->dienst(Konfig::class)->neueEpoche();
		self::assertSame([], $r->gescheiterte($epoche), 'im Index');
		$block = static fn (string $c): array => [['d', str_repeat($c, 64), 0, 100]];
		$r->packEintragen($eigen = Namen::neueId(), 200, bin2hex(random_bytes(16)), $block('a'), false);
		$r->packEintragen(Namen::neueId(), 200, null, $block('b'), false);
		$r->packEintragen(Namen::neueId(), 200, bin2hex(random_bytes(16)), $block('c'), true);
		$r->packEintragen($gebraucht = Namen::neueId(), 200, bin2hex(random_bytes(16)), $block('d'), false);
		$this->pdo->exec("UPDATE ks_block SET marke = $epoche WHERE id = '" . str_repeat('d', 64) . "'");
		$r->packEintragen($kaputt = Namen::neueId(), 200, bin2hex(random_bytes(16)), $block('e'), false);
		$r->packZustand($kaputt, Blockregister::BESCHAEDIGT);
		self::assertSame([$eigen => 200], $r->gescheiterte($epoche));
	}

	/** Starb der Prozess zwischen dem Schreiben des Index und dem Verbuchen, bleibt, was er nennt. */
	public function testGescheiterteMitUnbekanntemIndexBleiben(): void {
		$r = $this->dienst(Blockregister::class);
		$epoche = $this->dienst(Konfig::class)->neueEpoche();
		// Halb gebraucht, also zum Umpacken
		$r->packEintragen(Namen::neueId(), 800100, null, [['d', str_repeat('a', 64), 0, 400000], ['d', str_repeat('b', 64), 400000, 400000]], true);
		$this->pdo->exec("UPDATE ks_block SET marke = $epoche WHERE id = '" . str_repeat('a', 64) . "'");
		$r->packEintragen($name = Namen::neueId(), 200, bin2hex(random_bytes(16)), [['d', str_repeat('c', 64), 0, 100]], false);
		$weichen = fn (bool $eng): array => $this->dienst(Umpacker::class)->schritt([], $epoche, $eng)['stand']['verwerfen'];
		self::assertSame([$name], $weichen(true));
		self::assertSame([], $weichen(false), 'nur am vollen Ziel');
		$this->ziel->dateien['index/' . Namen::neueId($this->jetzt)] = 'x';
		self::assertSame([], $weichen(true));
	}

	/** Neue Packs werden so groß, wie es zur Ablage passt: in einer kleinen klein, sonst passte beim Umpacken am vollen Ziel keiner mehr hin. */
	public function testGroesseDerPacks(): void {
		$mib = 1048576;
		foreach ([[0, 1], [500 * $mib, 1], [8000 * $mib, 4], [32000 * $mib, 16], [2000000 * $mib, 16]] as [$bestand, $soll]) {
			self::assertSame($soll * $mib, PackDatei::ziel($bestand));
		}
		$this->datei('alice/files/gross.bin', random_bytes(9 * $mib));
		self::assertSame('fertig', $this->lauf()[0]);
		$groessen = array_map(fn (string $n): int => strlen($this->ziel->dateien[$n]), $this->ziel->namen('packs'));
		self::assertGreaterThan(5, count($groessen));
	}

	/** Bestand vortäuschen: Den Pack gibt es nicht, gezählt wird er */
	private function bestand(int $bytes): void {
		$this->pdo->exec("DELETE FROM ks_lauf_pack WHERE name = 'gross'");
		$this->pdo->exec("INSERT INTO ks_lauf_pack (name, groesse, zustand, im_index, vorgemerkt, gesehen, geprueft) VALUES ('gross', $bytes, 0, 1, 0, 0, 0)");
	}

	/** @return list<int> */
	private function reserve(): array {
		return array_map(fn (string $n): int => strlen($this->ziel->dateien[$n]), $this->ziel->namen('reserve'));
	}

	/** Ein Vierzigstel der Ablage bleibt frei fürs Umpacken. Am vollen Ziel bekommt die Sicherung ein Drittel davon, beim zweiten Mal das Umpacken alles. */
	public function testReserve(): void {
		$mib = 1048576;
		$r = $this->dienst(Platzreserve::class);
		$this->bestand(100 * $mib);
		self::assertTrue($r->auffuellen());
		self::assertSame([], $this->reserve(), 'zu klein');
		$this->bestand(480 * $mib);
		self::assertTrue($r->auffuellen());
		self::assertCount(3, $this->reserve());
		self::assertEqualsWithDelta(12 * $mib, array_sum($this->reserve()), 100000);
		$da = $this->ziel->belegt();
		self::assertTrue($r->auffuellen());
		self::assertSame($da, $this->ziel->belegt(), 'steht schon');
		$t = $r->teilen(false);
		self::assertTrue($t['bleibt']);
		self::assertEqualsWithDelta(4 * $mib, $t['frei'], 100000);
		self::assertEqualsWithDelta(8 * $mib, $r->freigeben(), 100000);
		self::assertSame([], $this->reserve());
		// Fehlt schon der Platz dafür, bleibt es, wie es ist, und die Sicherung merkt nichts davon
		$this->ziel->grenze = $this->ziel->belegt() + 5 * $mib;
		self::assertFalse($r->auffuellen());
		$this->ziel->grenze = null;
		$r->freigeben();
		// Sagt das Ziel, wie viel frei ist, füllt sie es nicht bis zum Rand
		$this->ziel->platz = ['belegt' => 1000 * $mib, 'gesamt' => 1200 * $mib];
		self::assertFalse($r->auffuellen());
		self::assertSame([], $this->reserve());
	}

	/** Wird die Ablage klein, geht die Reserve wieder weg. Darf nichts gelöscht werden, bleibt sie liegen. */
	public function testReserveGehtMitDerAblage(): void {
		$this->bestand(480 * 1048576);
		self::assertTrue($this->dienst(Platzreserve::class)->auffuellen());
		$da = $this->reserve();
		self::assertNotSame([], $da);
		$this->bestand(100 * 1048576);
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
		$this->neuerProzess();
		self::assertTrue($this->dienst(Platzreserve::class)->auffuellen());
		self::assertSame($da, $this->reserve());
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = false;
		$this->neuerProzess();
		self::assertTrue($this->dienst(Platzreserve::class)->auffuellen());
		self::assertSame([], $this->reserve());
	}

	/** Der Stand liegt schon am Ziel: Lehnt es die Reserve ab, ist die Sicherung trotzdem gelungen. */
	#[TestWith([ZielFehler::RECHTE])]
	#[TestWith([ZielFehler::EINSTELLUNG])]
	#[TestWith([ZielFehler::VERBINDUNG])]
	public function testReserveAbgelehnt(string $warum): void {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$this->dienst(Konfig::class)->merken('knapp_seit', $this->jetzt);
		$reserve = new class($this->dienst(AblageDienst::class), $this->dienst(Blockregister::class), $this->dienst(Konfig::class), $warum) extends Platzreserve {
			public int $gefragt = 0;

			public function __construct(
				AblageZugang $zugang,
				Blockregister $register,
				Konfig $konfig,
				private string $warum,
			) {
				parent::__construct($zugang, $register, $konfig);
			}

			public function auffuellen(): bool {
				$this->gefragt++;
				throw new ZielFehler($this->warum);
			}
		};
		$this->setzen(Platzreserve::class, $reserve);
		self::assertNull($this->versuche());
		self::assertSame(1, $reserve->gefragt);
		self::assertCount(1, $this->dienst(Staende::class)->namen());
		self::assertSame($this->jetzt, $this->dienst(Konfig::class)->merker('knapp_seit'));
	}

	public function testKeineReserveWennNurAngehaengtWird(): void {
		$this->bestand(1000 * 1048576);
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
		$this->neuerProzess();
		self::assertTrue($this->dienst(Platzreserve::class)->auffuellen());
		self::assertSame([], $this->reserve());
	}
}
