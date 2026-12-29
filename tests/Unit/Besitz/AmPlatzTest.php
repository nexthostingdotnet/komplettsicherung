<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Besitz;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Kopf;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackLeser;
use OCA\Komplettsicherung\Ablage\Serverkennung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Sicherungslauf;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Rueckholung\Ganz\Nacharbeit;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Eine Nextcloud wird an Ort und Stelle durch einen ihrer Stände ersetzt (Zustand „neu“), und die Rückholung wird zurückgenommen (wieder
 * Zustand „alt“). Beide haben dieselbe Kennung und laufen nie zugleich, aber jede hat ihre eigene Sicht auf die Ablage.
 */
final class AmPlatzTest extends Mehrserver {
	/** @var array<string, string> Dateien, die in jedem Zustand gleich bleiben */
	private array $soll = [];

	protected function setUp(): void {
		parent::setUp();
		$this->wer = 'alt';
		$this->einrichten();
		$this->regeln(1);
		for ($i = 0; $i < 6; $i++) {
			// Umgepackt werden nur Packs einer gewissen Größe; wo es darum nicht geht, reicht wenig
			$inhalt = random_bytes(str_starts_with($this->name(), 'testStirbt') ? 3000 : 150000);
			$this->datei("alice/files/$i.bin", $inhalt);
			if ($i % 3 === 0) {
				$this->soll["daten/alice/files/$i.bin"] = $inhalt;
			}
		}
		$this->tag();
	}

	/** @return array<array-key, mixed> was das Aufräumen getan hat */
	private function tag(): array {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$e = $this->sichere();
		self::assertSame(0, $e['pruefung_fehler'], json_encode($e));
		return $e['pruefung']['aufraeumen'] ?? [];
	}

	/** Vier von sechs Dateien weg, und so viele Tage, bis ihr Pack umgepackt und der alte gelöscht ist */
	private function umpackenUndLoeschen(): void {
		$packs = $this->ziel->namen('packs');
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		$um = 0;
		for ($i = 0; $i < 14; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(300000));
			$um += $this->tag()['umpacken']['packs'] ?? 0;
		}
		self::assertGreaterThan(0, $um);
		self::assertNotSame([], array_diff($packs, $this->ziel->namen('packs')));
	}

	private function kopie(): \PDO {
		$datei = $this->wurzel . '/db-' . bin2hex(random_bytes(4));
		$this->pdo->exec("VACUUM INTO '$datei'");
		return new \PDO('sqlite:' . $datei, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
	}

	/**
	 * Was GanzRueckholung tut: Dateien aus dem Stand, Einstellungen dieser App über Nacharbeit, Kennung nur bei belegtem Besitz.
	 *
	 * @param \PDO|null $db Tabellen dieser App; null = leer, so stehen sie in der Sicherung
	 */
	private function zurueckholen(string $stand, ?\PDO $db = null, bool $trotzdem = false): bool {
		$this->ist($this->wer);
		$inhalt = $this->inhalt($stand);
		$besitz = $this->dienst(AblageDienst::class)->besitzBelegt() || $trotzdem;
		$neu = $this->wurzel . '/daten-neu-' . bin2hex(random_bytes(4));
		mkdir($neu);
		touch($neu . '/.ncdata');
		$this->dienst(Serverkennung::class)->uebergeben($neu, 'octest', $besitz);
		$zeilen = [];
		foreach ($this->einstellungen as $k => $v) {
			$zeilen[] = ['appid' => Application::APP_ID, 'configkey' => explode('/', $k, 2)[1], 'configvalue' => $v];
		}
		$this->andere[$this->wer] = $this->zustand();
		$this->wer = 'neu';
		if ($db === null) {
			$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
			$this->tabellen();
		} else {
			$this->pdo = $db;
		}
		$this->einstellungen = [];
		foreach (Nacharbeit::mitNeuerSicht($zeilen) as $z) {
			$this->einstellungen[Application::APP_ID . '/' . $z['configkey']] = isset($z['type']) ? (int)$z['configvalue'] : $z['configvalue'];
		}
		$this->daten = $neu;
		$this->system['datadirectory'] = $neu;
		foreach ($inhalt as $p => $i) {
			if (str_starts_with($p, 'daten/alice/')) {
				$this->datei(substr($p, 6), $i);
			}
		}
		$this->neuerProzess();
		return $besitz;
	}

	/** Alle Stände mit der Sicht dieses Servers und mit einer frischen lesbar, und die bleibenden Dateien stimmen */
	private function pruefen(string $wo = ''): void {
		$this->neuerProzess();
		$namen = $this->dienst(Staende::class)->namen();
		sort($namen);
		self::assertNotSame([], $namen, $wo);
		foreach ($namen as $s) {
			$da = $this->inhalt($s);
		}
		foreach ($this->soll as $p => $inhalt) {
			self::assertTrue(($da[$p] ?? '') === $inhalt, $wo . ' ' . $p);
		}
		$this->allesHeil();
	}

	public function testBleibtBesitzer(): void {
		$nummer = json_decode($this->ziel->dateien[Namen::KOPF], true)['nummer'];
		self::assertTrue($this->zurueckholen($this->letzter()));
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
		self::assertTrue($this->sichere()['voll']);
		self::assertSame($nummer + 1, json_decode($this->ziel->dateien[Namen::KOPF], true)['nummer']);
		// Danach ist alles wie immer
		self::assertFalse($this->sichere()['voll']);
		self::assertSame($nummer + 1, json_decode($this->ziel->dateien[Namen::KOPF], true)['nummer']);
		$this->pruefen();
	}

	/** Nur was am Ziel steht, zählt: anderer Besitzer, beschädigter, fehlender oder älterer Kopf */
	public function testSonstEinNeuerServer(): void {
		$alt = $this->ziel->dateien[Namen::KOPF];
		$this->dienst(AblageDienst::class)->passwortSetzen('ein langes Passwort');
		$jetzt = $this->ziel->dateien[Namen::KOPF];
		$fremd = json_decode($jetzt, true);
		$fremd['besitzer'] = bin2hex(random_bytes(16));
		foreach (['älter' => $alt, 'verändert' => json_encode($fremd), 'kaputt' => 'x', 'weg' => null] as $was => $text) {
			$this->ist('alt');
			if ($text === null) {
				unset($this->ziel->dateien[Namen::KOPF]);
			} else {
				$this->ziel->dateien[Namen::KOPF] = $text;
			}
			self::assertFalse($this->dienst(AblageDienst::class)->besitzBelegt(), $was);
			$this->ziel->dateien[Namen::KOPF] = $jetzt;
		}
		// Ein anderer hat übernommen, dieser Server weiß es noch nicht
		$haupt = $this->dienst(AblageDienst::class)->ablage()->haupt();
		$this->ziel->dateien[Namen::KOPF] = Kopf::lesen($jetzt)->mitBesitzer(bin2hex(random_bytes(16)), 'c', $this->jetzt, $haupt)->text();
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
		self::assertFalse($this->zurueckholen($this->letzter()));
		$this->geaendert();
		self::assertNotNull($this->dienst(Besitzwechsel::class)->noetig());
		self::assertSame(AblageFehler::ANDERER_SERVER, $this->versuche());
		self::assertSame([], $this->geaendert());
		$this->uebernehmen('neu');
		self::assertNull($this->versuche());
		$this->pruefen();
	}

	/** Zwischen dem Stand und der Rückholung wurde aufgeräumt und umgepackt; die zurückgeholte Datenbank kennt nur die alten Orte. */
	public function testDazwischenAufgeraeumtUndUmgepackt(): void {
		$db = $this->kopie();
		$this->umpackenUndLoeschen();
		$this->zurueckholen($this->letzter(), $db);
		for ($i = 0; $i < 12; $i++) {
			$this->datei('alice/files/neu.bin', random_bytes(300000));
			$this->tag();
		}
		$this->pruefen();
	}

	private function letzter(): string {
		$namen = $this->dienst(Staende::class)->namen();
		rsort($namen);
		return $namen[0];
	}

	/** @return array<string, array{string}> */
	public static function stellen(): array {
		$aus = [];
		foreach (['kein Lauf', Sicherungslauf::DATEIEN, Sicherungslauf::NACHSEHEN, Sicherungslauf::ABSCHLIESSEN, 'vormerken', 'index', 'alter_index', 'packs'] as $s) {
			$aus[$s] = [$s];
		}
		return $aus;
	}

	/** Zurückgenommen, nachdem die zurückgeholte gesichert, aufgeräumt und umgepackt hat. Der alte Zustand hat oft noch einen Lauf offen. */
	#[DataProvider('stellen')]
	public function testZurueckgenommen(string $stelle): void {
		$inhalt = random_bytes(200000);
		$this->datei('alice/files/kommt-wieder.bin', $inhalt);
		$stand = $this->sichere()['stand'];
		$id = 0;
		if ($stelle !== 'kein Lauf') {
			unlink($this->daten . '/alice/files/kommt-wieder.bin');
			$reif = false;
			for ($tag = 0; $tag < 24 && !$reif; $tag++) {
				$this->jetzt += self::TAG;
				$this->neuerProzess();
				$id = $this->bis(static function (string $z, array $d) use ($stelle, &$reif): bool {
					$reif = $z === $stelle || ($z === Sicherungslauf::AUFRAEUMEN && ($d['schritt'] ?? '') === 'aufraeumen' && ($d['st']['schritt'] ?? '') === $stelle);
					return $reif || in_array($z, ['fertig', 'fehler', 'abgebrochen'], true);
				});
			}
			self::assertTrue($reif, $stelle);
			$stand = $this->letzter();
		}
		$this->jetzt += 7200;
		self::assertTrue($this->zurueckholen($stand));
		// Ein Block, den der alte Zustand gerade löschen wollte, wird wieder gebraucht
		$this->datei('alice/files/wieder-da.bin', $inhalt);
		for ($i = 1; $i < 6; $i++) {
			if ($i !== 3) {
				@unlink($this->daten . "/alice/files/$i.bin");
			}
		}
		$um = 0;
		for ($i = 0; $i < 14; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(300000));
			$um += $this->tag()['umpacken']['packs'] ?? 0;
		}
		self::assertGreaterThan(0, $um);
		$neuer = $this->letzter();

		$this->jetzt += 7200;
		$this->ist('alt');
		self::assertNull($this->dienst(Besitzwechsel::class)->noetig());
		// Lesen geht sofort, auch mit der alten Sicht
		self::assertSame($inhalt, $this->inhalt($neuer)['daten/alice/files/wieder-da.bin']);
		$this->neuerProzess();
		if ($id !== 0) {
			$this->zuEnde($id);
			self::assertSame($inhalt, $this->inhalt($neuer)['daten/alice/files/wieder-da.bin']);
		}
		self::assertSame(0, $this->einstellungen['komplettsicherung/sicht_alt'] ?? 0);
		$this->pruefen($stelle);
		for ($i = 0; $i < 12; $i++) {
			$this->tag();
			if ($i % 4 === 3) {
				$this->pruefen($stelle . $i);
			}
		}
	}

	/** Alle Blöcke sind bekannt, aber ihr Pack ist umgezogen: Lesen findet den neuen Ort auch ohne vorherigen Lauf. */
	public function testLesenNachDemUmpacken(): void {
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		$this->tag();
		$kennt = array_column($this->pdo->query('SELECT id FROM ks_block')->fetchAll(), 'id');
		$this->zurueckholen($this->letzter());
		$packs = $this->ziel->namen('packs');
		for ($i = 0; $i < 20; $i++) {
			$this->tag();
		}
		self::assertNotSame([], array_diff($packs, $this->ziel->namen('packs')));
		$umgezogen = 0;
		foreach ($this->soll as $p => $inhalt) {
			$this->ist('alt');
			$id = $this->dienst(AblageDienst::class)->ablage()->krypto->id('d', $inhalt);
			self::assertContains($id, $kennt);
			$ort = $this->dienst(Blockregister::class)->finden($id);
			$umgezogen += isset($this->ziel->dateien[Namen::pack($ort['pack'])]) ? 0 : 1;
			self::assertTrue($this->dienst(PackLeser::class)->holen('d', $id) === $inhalt, $p);
		}
		self::assertSame(1, $umgezogen);
	}

	/** Hat die zurückgeholte noch nichts geändert, ist die alte Sicht nicht überholt. */
	public function testZurueckgenommenOhneLauf(): void {
		$this->zurueckholen($this->letzter());
		$this->ist('alt');
		$this->sichere();
		self::assertArrayNotHasKey('komplettsicherung/sicht_alt', $this->einstellungen);
		self::assertFalse($this->sichere()['voll']);
	}

	/** @return array<string, array{string}> */
	public static function abbrueche(): array {
		return ['vor der Wirkung' => ['ziel'], 'nach der Wirkung' => ['danach'], 'Datenbank' => ['db']];
	}

	/** Der erste Lauf stirbt an jeder Stelle: nach der Rückholung und nach dem Zurücknehmen. */
	#[DataProvider('abbrueche')]
	public function testStirbtUeberall(string $was): void {
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		$this->tag();
		$sprung = $was === 'db' && getenv('KS_JEDE_STELLE') !== '1' ? 17 : 1;
		$fest = [$this->zustand(), $this->ziel->dateien, $this->jetzt];
		foreach (['neu', 'alt'] as $wer) {
			for ($n = 1; ; $n += $sprung) {
				[$alt, $this->ziel->dateien, $this->jetzt] = $fest;
				$this->andere['alt'] = $alt;
				$this->wer = '';
				$this->ist('alt');
				$this->pdo = $this->kopie();
				$this->zurueckholen($this->letzter());
				if ($wer === 'alt') {
					$this->tag();
					$this->jetzt += 7200;
					$this->ist('alt');
				}
				$this->jetzt += self::TAG;
				if ($was === 'db') {
					$this->dbTodBei = $n;
				} else {
					$this->ziel->todBei = $n;
					$this->ziel->todDanach = $was === 'danach';
				}
				try {
					$this->dienst(Laufdienst::class)->sichern('occ');
					$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
				} catch (Tod) {
				}
				$tot = $this->ziel->leben->tot;
				if (!$tot) {
					break;
				}
				if ($wer === 'neu' && $n % 2 === 0) {
					// Der Admin gibt auf und nimmt sie zurück
					$this->jetzt += 7200;
					$this->ist('alt');
				}
				$this->neuerProzess();
				$offen = $this->dienst(Laufablage::class)->offen();
				if ($offen !== null) {
					$this->zuEnde($offen['id']);
				}
				$this->tag();
				$this->pruefen("$wer $n");
			}
			self::assertGreaterThan(15, $n);
		}
	}

	/** Ein volles Ziel lässt kopf.json gerade nicht überschreiben: Gesichert wird trotzdem, und die Nummer wird nachgeholt. */
	public function testVollesZiel(): void {
		$this->zurueckholen($this->letzter());
		$this->ziel->papierkorb = 0;
		self::assertNull($this->versuche());
		self::assertSame(1, $this->einstellungen['komplettsicherung/nummer_offen']);
		self::assertSame(0, $this->einstellungen['komplettsicherung/sicht_alt']);
		$this->ziel->papierkorb = null;
		$this->jetzt += self::TAG;
		self::assertNull($this->versuche());
		self::assertSame(0, $this->einstellungen['komplettsicherung/nummer_offen']);
		$this->pruefen();
	}

	/** Ein liegen gebliebener Lauf der alten hat noch seine Sperre am Ziel: Die zurückgeholte hält sie nicht für ihre. */
	public function testAlteSperreGiltWeiter(): void {
		$this->bis(static fn (string $z): bool => $z === Sicherungslauf::DATEIEN);
		self::assertArrayHasKey(Namen::SPERRE, $this->ziel->dateien);
		$this->zurueckholen($this->letzter());
		$this->geaendert();
		self::assertSame(AblageFehler::BELEGT, $this->versuche());
		self::assertSame([], $this->geaendert());
		$this->jetzt += 3600;
		$offen = $this->dienst(Laufablage::class)->offen();
		self::assertNotNull($offen);
		$this->zuEnde($offen['id']);
		$this->pruefen();
	}
}
