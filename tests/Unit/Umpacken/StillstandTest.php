<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Umpacken;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Aufbewahrung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\Mitschrift;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ein knapper Speicher, jeden Tag Änderungen, vier Monate lang. Manchmal sagt er, wie groß er ist, meistens nicht (S3). Solange dort mehr als genug liegt, was kein Stand
 * mehr braucht, darf es höchstens rund zwei Wochen dauern, bis wieder eine Sicherung gelingt.
 *
 * Mehr davon: KS_SAAT=17 KS_TAGE=400, und mit KS_MB=250 so groß, dass ein Pack nur ein kleiner Teil davon ist
 */
final class StillstandTest extends Mehrserver {
	private const HOECHSTENS = 15;
	/** So viele Tagesmengen an Änderungen müssen neben allem Gebrauchten noch hinpassen */
	private const VORRAT = 16;

	private Mitschrift $m;
	/** @var array<string, array{string, int}> Pfad => Inhalt (Prüfsumme) und Größe in der Nextcloud */
	private array $da = [];
	/** @var array<string, true> Inhalte im letzten Stand */
	private array $gesichert = [];
	private int $zeit = 1000000000;
	private int $n = 0;

	/** @return array<string, array{int}> */
	public static function saaten(): array {
		$aus = [];
		foreach (getenv('KS_SAAT') !== false ? [(int)getenv('KS_SAAT')] : [2, 6] as $s) {
			$aus["Saat $s"] = [$s];
		}
		return $aus;
	}

	private static function zufall(): float {
		return max(1e-9, mt_rand() / mt_getrandmax());
	}

	/** Viele kleine Dateien und wenige große, wie in echten Ablagen */
	private function neu(string $pfad): int {
		$g = (int)min(3000000, 20000 * exp(1.8 * sqrt(-2 * log(self::zufall())) * cos(2 * M_PI * self::zufall()))) + 1;
		$x = random_bytes($g);
		$this->datei('alice/files/' . $pfad, $x, $this->zeit++);
		$this->da[$pfad] = [md5($x), $g];
		return $g;
	}

	private function aendern(int $bytes): void {
		for ($ist = 0; $ist < $bytes;) {
			$wurf = mt_rand(0, 99);
			$pfad = $this->da === [] ? null : (string)array_rand($this->da);
			if ($wurf < 40 || $pfad === null) {
				$ist += $this->neu('o' . mt_rand(0, 20) . '/' . $this->n++ . '.dat');
			} elseif ($wurf < 70) {
				$ist += $this->neu($pfad);
			} else {
				$ist += $this->da[$pfad][1];
				unlink($this->daten . '/alice/files/' . $pfad);
				unset($this->da[$pfad]);
			}
		}
	}

	#[DataProvider('saaten')]
	public function testKnapperSpeicherStehtNieLangeStill(int $saat): void {
		mt_srand($saat);
		$this->ziel = $this->m = new Mitschrift();
		$this->neuerProzess();
		$this->m->uhr = fn (): int => $this->jetzt;
		$this->einrichten();
		$this->m->ablage = $this->dienst(AblageDienst::class)->ablage();
		foreach (['tage' => mt_rand(2, 7), 'wochen' => mt_rand(0, 4), 'monate' => mt_rand(0, 2)] as $k => $v) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $k] = $v;
		}
		$anfang = (int)(getenv('KS_MB') ?: mt_rand(10, 40)) * 1000000;
		while (array_sum(array_column($this->da, 1)) < $anfang) {
			$this->neu('o' . mt_rand(0, 20) . '/' . $this->n++ . '.dat');
		}
		$jeTag = intdiv($anfang, mt_rand(10, 80));
		$knappAb = mt_rand(15, 40);
		$reihe = $laengste = $gut = $frei = 0;
		$reicht = true;
		$serien = [];
		$verlauf = "Saat $saat, " . json_encode([$anfang, $jeTag, $knappAb]) . ':';
		for ($tag = 1; $tag <= (int)(getenv('KS_TAGE') ?: 120); $tag++) {
			$this->m->tag = $tag;
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$this->aendern($jeTag);
			if ($tag === $knappAb) {
				$this->m->grenze = $this->m->belegt() + mt_rand(0, 3 * $jeTag);
				$this->m->nenntPlatz = mt_rand(1, 3) === 1;
			}
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			$l = $this->dienst(Laufablage::class)->lesen($id);
			self::assertContains([$l['zustand'] ?? '', $l['fehler'] ?? null], [['fertig', null], ['fehler', 'voll']], $verlauf);
			self::assertSame([], $this->m->verstoesse, $verlauf);
			$this->m->angekommen();
			$this->m->tagesende();
			$gebraucht = $this->m->gebrauchteBytes();
			$fehlt = array_sum(array_map(fn (array $d): int => isset($this->gesichert[$d[0]]) ? 0 : $d[1], $this->da));
			if (($l['zustand'] ?? '') === 'fertig') {
				$gut++;
				$reihe = 0;
				$frei = ($this->m->grenze ?? PHP_INT_MAX) - $this->m->belegt();
				$this->gesichert = array_fill_keys(array_column($this->da, 0), true);
				self::assertGreaterThanOrEqual(min($gut, Aufbewahrung::MINDESTENS), count($this->dienst(Staende::class)->namen()));
			} else {
				if ($reihe === 0) {
					// Was sich während des Stillstands ansammelt, ist seine Folge: Ob der Platz reicht, entscheidet der erste Tag
					$ueber = $this->m->grenze - $gebraucht - $fehlt;
					$reicht = $ueber >= self::VORRAT * $jeTag && $frei >= $jeTag;
					$serien[] = [0, round($ueber / $jeTag, 1), round($frei / $jeTag, 1)];
				}
				$serien[count($serien) - 1][0] = ++$reihe;
			}
			$laengste = max($laengste, $reicht ? $reihe : 0);
			$verlauf .= sprintf(' %d%s%d/%d/%d', $tag, $l['zustand'] === 'fertig' ? '+' : ($reicht ? '!' : '-'), $gebraucht / 1e5, $fehlt / 1e5, $this->m->belegt() / 1e5);
			if (getenv('KS_STAT') !== '1') {
				self::assertLessThanOrEqual(self::HOECHSTENS, $laengste, 'Stillstand, obwohl der Platz reicht. Tag, gebraucht/fehlt/belegt in 0,1 MB bei Grenze ' . intdiv($this->m->grenze ?? 0, 100000) . "\n" . $verlauf);
			}
		}
		if (getenv('KS_STAT') === '1') {
			fwrite(STDERR, "\nERG $saat laengste $laengste gut $gut serien " . json_encode($serien) . ' grenze ' . intdiv($this->m->grenze ?? 0, 100000) . "\n$verlauf\n");
		}
		$this->allesHeil();
	}
}
