<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Oberflaeche\Einrichtung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\RamZiel;
use OCA\Komplettsicherung\Ziel\EingabeFehler;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\ZielQuelle;
use OCP\IL10N;
use OCP\L10N\IFactory;

/** Der ganze Kern über Attrappen, dazu mehrere Speicher zum Wechseln: Jeder heißt nach seinem Feld „pfad“. */
abstract class Oberflaechentest extends Kerntest {
	/** @var array<string, RamZiel> */
	protected array $speicher = [];
	protected ?string $gewaehlt = null;

	protected function neuerProzess(): void {
		parent::neuerProzess();
		$f = $this->createStub(ZielFabrik::class);
		$f->method('oeffnen')->willReturnCallback(fn (): Speicherziel => $this->gewaehlt === null ? throw new ZielFehler(ZielFehler::EINSTELLUNG) : $this->speicher($this->gewaehlt));
		$f->method('entwurf')->willReturnCallback(fn (string $_art, array $w): Speicherziel => ($w['pfad'] ?? '') === '' ? throw new EingabeFehler(['pfad' => 'Pflicht']) : $this->speicher($w['pfad']));
		$f->method('speichern')->willReturnCallback(function (string $_art, array $w): void {
			$this->gewaehlt = $w['pfad'];
		});
		$f->method('gespeichert')->willReturnCallback(fn (): ?array => $this->gewaehlt === null ? null
			: ['art' => 'ordner', 'werte' => ['pfad' => $this->gewaehlt], 'gesetzt' => [], 'fingerabdruck' => '', 'hinweise' => []]);
		$f->method('vergessen')->willReturnCallback(function (): void {
			$this->gewaehlt = null;
		});
		$f->method('arten')->willReturn([['art' => 'ordner', 'titel' => 'Ordner', 'beschreibung' => '', 'verfuegbar' => true, 'grund' => '', 'felder' => []]]);
		$this->setzen(ZielFabrik::class, $f);
		$this->setzen(ZielQuelle::class, $f);
		$ganz = $this->createStub(GanzRueckholung::class);
		$ganz->method('protokoll')->willReturnCallback(fn (): Protokoll => new Protokoll($this->daten));
		$ganz->method('wurzel')->willReturn('/srv/nextcloud');
		$this->setzen(GanzRueckholung::class, $ganz);
		$this->setzen(IL10N::class, $this->l());
		$sprachen = $this->createStub(IFactory::class);
		$sprachen->method('get')->willReturn($this->l());
		$this->setzen(IFactory::class, $sprachen);
	}

	protected function l(): IL10N {
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, $werte = []): string => $werte === [] ? $text : vsprintf($text, (array)$werte));
		return $l;
	}

	protected function speicher(string $name): RamZiel {
		if (!isset($this->speicher[$name])) {
			$this->speicher[$name] = new RamZiel();
			$this->speicher[$name]->leben = $this->ziel->leben;
		}
		return $this->speicher[$name];
	}

	/** Beide abgefragten Gruppen richtig eingeben */
	protected function bestaetige(string $schluessel): bool {
		$gruppen = explode('-', $schluessel);
		$e = $this->dienst(Einrichtung::class);
		return $e->bestaetigen(array_combine($e->fragen(), array_map(static fn (int $n): string => strtolower($gruppen[$n - 1]), $e->fragen())));
	}

	protected function sicherungVormerken(): int {
		self::assertTrue($this->dienst(AblageDienst::class)->bestaetigt());
		return $this->dienst(Laufdienst::class)->sichern('hand');
	}
}
