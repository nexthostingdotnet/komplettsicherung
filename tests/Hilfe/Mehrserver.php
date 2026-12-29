<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Schaden;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Verweisgang;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;

/** Mehrere Nextclouds an einer Ablage, jede mit eigener Datenbank, eigenen Einstellungen und eigenem Datenverzeichnis */
abstract class Mehrserver extends Kerntest {
	protected const TAG = 86400;

	protected string $wer = 'a';
	/** @var array<string, array<string, mixed>> */
	protected array $andere = [];

	protected function regeln(int $tage): void {
		foreach (['tage' => $tage, 'wochen' => 0, 'monate' => 0] as $k => $v) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $k] = $v;
		}
	}

	/** @return array<string, mixed> */
	protected function zustand(): array {
		return ['pdo' => $this->pdo, 'einstellungen' => $this->einstellungen, 'daten' => $this->daten, 'system' => $this->system];
	}

	/** Ab hier ist es ein neuer Prozess dieser Nextcloud */
	protected function ist(string $wer): void {
		if ($wer !== $this->wer) {
			// Ein gestorbener Prozess lässt seine Transaktion offen: verwerfen, solange es noch seine Datenbank ist
			$this->neuerProzess();
			$this->andere[$this->wer] = $this->zustand();
			foreach ($this->andere[$wer] as $k => $v) {
				$this->$k = $v;
			}
			$this->wer = $wer;
		}
		$this->neuerProzess();
	}

	/** @return array<string, int> Stände je Nextcloud */
	protected function zahl(): array {
		return array_count_values(array_map(fn (string $id): string => $this->dienst(Staende::class)->lesen($id)['instanceid'], $this->dienst(Staende::class)->namen()));
	}

	/** Bis zu diesem Zustand arbeiten und stehen bleiben. Schritt für Schritt geht das nur, weil Zeitbudget(0) auch dann endet, wenn die Uhr zurückspringt (UhrTest). */
	protected function bis(callable $da): int {
		// Ohne Zeit käme der Durchgang durch die Verweise nie voran; alles andere geht Schritt für Schritt
		$this->setzen(Verweisgang::class, new class($this->dienst(BaumLeser::class), $this->dienst(Blockregister::class), $this->dienst(Schaden::class)) extends Verweisgang {
			public function markieren(array $stand, int $epoche, Zeitbudget $budget): array {
				return parent::markieren($stand, $epoche, new Zeitbudget(null));
			}
		});
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		for ($i = 0; $i < 5000; $i++) {
			$l = $this->dienst(Laufablage::class)->lesen($id);
			if ($da($l['zustand'] ?? '', $this->dienst(Laufablage::class)->daten($id))) {
				return $id;
			}
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(0));
		}
		self::fail('nicht erreicht: ' . json_encode($l) . json_encode($this->dienst(Laufablage::class)->daten($id)));
	}

	/** Alles in allen Ständen lesbar, mit einem frisch aus dem Ziel aufgebauten Verzeichnis */
	protected function allesHeil(): void {
		$this->neuerProzess();
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			self::assertNotSame([], $this->inhalt($s));
		}
	}

	/** Der Admin sieht nach, wer die Ablage jetzt führt: Das gehört zu Besitzwechsel::bestaetigen() */
	protected function hinsehen(): string {
		try {
			$this->dienst(AblageDienst::class)->kopfPruefen();
		} catch (AblageFehler) {
		}
		return $this->dienst(AblageDienst::class)->besitzstand();
	}

	/** Erst fragen, dann ausdrücklich übernehmen */
	protected function uebernehmen(string $wer): void {
		$this->ist($wer);
		$gesehen = $this->hinsehen();
		self::assertNotNull($this->dienst(Besitzwechsel::class)->noetig());
		$this->dienst(Besitzwechsel::class)->bestaetigen($gesehen);
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
	}

	/** @return string|null Fehler des letzten Laufs */
	protected function versuche(): ?string {
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		return $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null;
	}

	/** @return list<string> alles, was seit dem letzten Aufruf am Ziel geändert wurde */
	protected function geaendert(): array {
		$p = array_values(preg_grep('/^(schreiben|loeschen) /', $this->ziel->protokoll) ?: []);
		$this->ziel->protokoll = [];
		return $p;
	}
}
