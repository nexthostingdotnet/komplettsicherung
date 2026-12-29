<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Das Verzeichnis kennt von jedem Block nur einen Ort. Wird ein verlorener Pack ersetzt und kommt dann wieder, liegt manches doppelt am Ziel. Geht nun der Ersatz verloren,
 * muss die App das andere finden, bevor die Frist um ist: Sonst löscht sie unter einem Verzeichnis, das heil am Ziel liegt, die Dateien.
 */
final class ZweiOrteTest extends Mehrserver {
	/** @return array<string, array{bool, bool}> */
	public static function lagen(): array {
		$aus = [];
		foreach (['fehlte' => false, 'war beschädigt' => true] as $was => $gekippt) {
			foreach (['vorher' => true, 'nachher' => false] as $wann => $vorher) {
				$aus["$was, kommt $wann wieder"] = [$gekippt, $vorher];
			}
		}
		return $aus;
	}

	private function allesLesen(): void {
		$this->neuerProzess();
		for ($st = [], $fertig = false; !$fertig; ['fertig' => $fertig, 'stand' => $st] = $this->dienst(Pruefung::class)->lesen($st, true));
		$this->neuerProzess();
	}

	/** @param bool $vorher true = der erste ist schon wieder da, bevor der Ersatz verloren geht */
	#[DataProvider('lagen')]
	public function testFindetDieAndereKopie(bool $gekippt, bool $vorher): void {
		$this->regeln(200);
		$this->einrichten();
		$this->datei('alice/files/sub/x.bin', random_bytes(400000));
		$this->datei('alice/files/b.txt', 'b');
		$erster = null;
		$tag = function () use (&$erster): array {
			$alt = $this->ziel->dateien;
			$stand = $this->sichere()['stand'];
			$erster ??= $stand;
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			return array_filter(array_diff_key($this->ziel->dateien, $alt), static fn (string $n): bool => str_starts_with($n, 'packs/'), ARRAY_FILTER_USE_KEY);
		};
		$erste = $tag();
		$inhalt = $this->inhalt((string)$erster);
		$this->datei('alice/files/b.txt', 'bb');
		$tag();
		$klein = array_filter($erste, static fn (string $t): bool => strlen($t) < 300000);
		foreach ($klein as $n => $t) {
			unset($this->ziel->dateien[$n]);
			if ($gekippt) {
				// Alles außer dem Verzeichnis am Ende
				$this->ziel->dateien[$n] = strrev(substr($t, 0, 40)) . substr($t, 40);
			}
		}
		if ($gekippt) {
			$this->allesLesen();
		}
		$ersatz = $tag();
		self::assertNotSame([], $ersatz);
		unlink($this->daten . '/alice/files/sub/x.bin');
		rmdir($this->daten . '/alice/files/sub');
		$zurueck = function () use ($klein): void {
			$this->ziel->dateien = $klein + $this->ziel->dateien;
			$this->allesLesen();
		};
		if ($vorher) {
			$zurueck();
		}
		// Mindestens ein Durchgang, bei dem allen noch alles da ist
		for ($i = 0; $i < 10; $i++) {
			$tag();
		}
		$this->ziel->dateien = array_diff_key($this->ziel->dateien, $ersatz);
		$tag();
		if (!$vorher) {
			$zurueck();
		}
		for ($i = 0; $i < 60; $i++) {
			$tag();
		}
		self::assertSame($inhalt, $this->inhalt((string)$erster));
		self::assertNotContains($erster, $this->dienst(Konfig::class)->beschaedigteStaende());
	}
}
