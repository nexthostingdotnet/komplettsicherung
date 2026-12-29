<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Umpacken;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Unerreichbar;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Command\Pruefen;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\Mitschrift;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Viele Tage mit allem, was schiefgehen kann: verlorene und beschädigte Packs und Stände, von denen manche später wieder auftauchen, Abbrüche an
 * beliebiger Stelle, volle Ziele, auch wochenlang, und in den Pausen eines Laufs prüft oder stöbert jemand. Andere Server übernehmen, das Verzeichnis wird neu aufgebaut, eine Zeit lang darf
 * nur angehängt werden, und gelöscht wird in kleinen Portionen. Beurteilt wird an der Ablage selbst (Mitschrift), nicht nach dem, was die App weiß.
 *
 * Die harten Regeln: Die letzte heile Kopie eines Blocks, den ein Stand braucht, wird nie gelöscht, außer die andere wurde innerhalb eines Tages davor
 * noch heil gelesen, oder der Block ist von keinem Stand aus mehr zu finden, und jede Stelle, an der es nicht
 * weitergeht, ist seit mindestens 14 Tagen kaputt. Drei heile Stände bleiben. Jeder Schaden ist spätestens nach dem nächsten vollständigen Durchgang gemeldet, und ein
 * bemerkter bleibt es, auch wenn ein anderer Server übernimmt. Und gilt ein Stand danach als heil, lässt er sich wirklich lesen.
 *
 * Mehr davon: KS_SAAT=17 KS_TAGE=400
 */
final class SimulationTest extends Kerntest {
	private const TAG = 86400;

	private Mitschrift $m;
	private string $schluessel = '';
	/** Bis zu diesem Tag ist das Ziel voll */
	private int $vollBis = 0;
	private int $server = 1;
	/** @var array<string, mixed>|null der vorige Server, falls er noch einmal zurückkommt */
	private ?array $voriger = null;
	private string $verlauf = '';
	private int $dateizeit = 1000000000;
	/** Mitten im Lauf ging etwas verloren, vielleicht erst nach seiner Auflistung */
	private bool $ebenVerloren = false;
	/** So viele Läufe hintereinander sind an Schäden gescheitert */
	private int $gescheitert = 0;
	private bool $indexVerloren = false;
	private bool $indexEbenVerloren = false;
	/** @var list<array{int, string}> Tag, an dem jemand diese Datei aus dem Papierkorb des Speichers holt */
	private array $papierkorb = [];
	/** @var array<string, string> Pfad => Inhalt, was in der Nextcloud liegt */
	private array $da = [];
	/** @var list<array{string, string}> früherer Inhalt, der wiederkommen kann */
	private array $frueher = [];

	/** @return array<string, array{int, int}> */
	public static function saaten(): array {
		$tage = (int)(getenv('KS_TAGE') ?: 60);
		$aus = [];
		foreach (getenv('KS_SAAT') !== false ? [(int)getenv('KS_SAAT')] : [1, 2, 3] as $s) {
			$aus["Saat $s"] = [$s, $tage];
		}
		return $aus;
	}

	#[DataProvider('saaten')]
	public function testVieleTage(int $saat, int $tage): void {
		mt_srand($saat);
		$this->ziel = $this->m = new Mitschrift();
		$this->neuerProzess();
		$this->m->uhr = fn (): int => $this->jetzt;
		// Portionen wie in einer großen Ablage: Jeden Tag geht ein Sechstel weg. Die feste Untergrenze der App wäre hier schon alles auf einmal
		$this->beimMerken['gc_menge'] = fn (int $w): int => $w === 0 ? 0 : max(100000, intdiv((int)$this->pdo->query('SELECT SUM(groesse) FROM ks_lauf_pack WHERE zustand = 2')->fetchColumn(), 6) + 1);
		$this->schluessel = $this->einrichten();
		$this->m->ablage = $this->dienst(AblageDienst::class)->ablage();
		$this->regeln();
		for ($i = 0; $i < 12; $i++) {
			$this->aendern();
		}
		for ($tag = 1; $tag <= $tage; $tag++) {
			$this->verlauf .= "\n$tag:";
			$this->m->tag = $tag;
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			for ($i = mt_rand(0, 4); $i > 0; $i--) {
				$this->aendern();
			}
			if (mt_rand(1, 25) === 1) {
				$this->regeln();
			}
			if (mt_rand(1, 10) === 1) {
				$this->vieleAufEinmal();
			}
			$this->wiederDa($tag);
			if (mt_rand(1, 6) === 1) {
				$this->verlust();
			}
			if (mt_rand(1, 3) !== 1) {
				$this->verlustBeimLoeschen();
			}
			$schaden = mt_rand(1, 25) === 1;
			if ($schaden) {
				$this->grosserSchaden();
			}
			if (mt_rand(1, 60) === 1) {
				$this->vollBis = $tag + mt_rand(10, 40);
				$this->m->grenze = $this->m->belegt() + mt_rand(0, 1500000);
				$this->verlauf .= " voll bis $this->vollBis";
			} elseif ($tag >= $this->vollBis) {
				$this->m->grenze = mt_rand(1, 15) === 1 ? $this->m->belegt() + mt_rand(0, 400000) : (mt_rand(1, 3) === 1 ? null : $this->m->grenze);
			}
			if (mt_rand(1, $this->m->nurAnhaengen ? 8 : 50) === 1) {
				$this->nurAnhaengen(!$this->m->nurAnhaengen);
			}
			// Nach einem Schaden kommt es darauf an, dass ihn keiner vergisst
			if (mt_rand(1, $this->dienst(Konfig::class)->beschaedigteStaende() === [] ? 25 : 6) === 1) {
				$this->neuerAnfang();
			}
			if (mt_rand(1, 40) === 1) {
				$this->gesperrt();
			}
			$this->einTag();
			if ($schaden || mt_rand(1, 20) === 1) {
				$this->allesPruefen();
			}
		}
		// Ruhe: Alles Überflüssige verschwindet, was sich heilen lässt, ist heil, und gemeldet ist genau, was fehlt
		$this->m->grenze = null;
		$this->nurAnhaengen(false);
		$this->neuerProzess();
		$this->allesPruefen();
		for ($i = 0, $ende = 24; $i < $ende; $i++) {
			$this->verlauf .= "\nRuhe $i:";
			$this->m->tag++;
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			self::assertSame('fertig', $this->lauf(false), $this->verlauf);
			$this->m->tagesende();
			$gesperrt = $this->dienst(Unerreichbar::class)->gesperrte();
			if ($gesperrt !== []) {
				// Alles ist gelesen, also läuft jede Frist schon. So lange wird nichts vorgemerkt, danach gilt dasselbe wie sonst
				self::assertLessThan(16, $i, 'Das Löschen bleibt gesperrt' . json_encode($gesperrt) . $this->verlauf);
				$ende = $i + 25;
			}
		}
		$this->allesPruefen();
		// Eine Woche bis zum nächsten Durchgang, eine Woche Frist, dann die Portionen. Was erst vor Kurzem frei wurde, etwa mit einem Monatsstand, wartet noch
		// Ausnahme: Steht ein Pack nach einem Neuaufbau in keinem Index mehr und ist auch sein Verzeichnis kaputt, weiß keiner, was in ihm liegt. Er bleibt
		$bekannt = $this->pdo->query('SELECT name FROM ks_lauf_pack WHERE groesse > 0')->fetchAll(\PDO::FETCH_COLUMN);
		$zuViel = array_filter($this->m->ueberfluessig(22), fn (string $p): bool => $this->m->verzeichnisHeil($p) || in_array(basename($p), $bekannt, true), ARRAY_FILTER_USE_KEY);
		self::assertSame([], $zuViel, $this->verlauf . "\n" . implode("\n", array_map($this->m->zumPack(...), array_keys($zuViel))) . $this->register(array_keys($zuViel)));
		// Was der letzte Durchgang noch fand, ersetzt der nächste Lauf oder heilt es aus einem vorgemerkten Pack
		for ($i = 0; $i < 2; $i++) {
			$this->jetzt += self::TAG;
			$this->m->tag++;
			$this->neuerProzess();
			self::assertSame('fertig', $this->lauf(false), $this->verlauf);
		}
		// Ist ein Pack an einer Stelle beschädigt, gilt er vorsichtshalber ganz als schadhaft; darüber hinaus gibt es keinen falschen Alarm.
		// Außer nach dem Verlust einer Index-Datei: Danach kann ein Block doppelt liegen, und das Verzeichnis kennt nur einen Ort
		if (!$this->indexVerloren) {
			self::assertSame([], array_values(array_diff($this->dienst(Konfig::class)->beschaedigteStaende(), $this->m->beschaedigte(false, true))), $this->verlauf);
		}
		$staende = $this->m->namen('staende');
		sort($staende);
		$inhalt = $this->inhalt(basename($staende[count($staende) - 1]));
		foreach ($this->da as $pfad => $soll) {
			self::assertSame(md5($soll), md5($inhalt['daten/' . $pfad] ?? ''), $pfad . $this->verlauf);
		}
	}

	private function regeln(?int $nurTage = null): void {
		foreach ($nurTage !== null ? ['tage' => $nurTage, 'wochen' => 0, 'monate' => 0] : ['tage' => mt_rand(1, 9), 'wochen' => mt_rand(0, 3), 'monate' => mt_rand(0, 2)] as $k => $v) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $k] = $v;
		}
	}

	/** Neue, geänderte, gelöschte und wiedergekommene Dateien */
	private function aendern(): void {
		$pfad = 'alice/files/o' . mt_rand(0, 3) . '/' . mt_rand(0, 9) . '.bin';
		$was = mt_rand(1, 10);
		if (isset($this->da[$pfad])) {
			$this->frueher[] = [$pfad, $this->da[$pfad]];
		}
		if ($was <= 3 && isset($this->da[$pfad])) {
			unlink($this->daten . '/' . $pfad);
			unset($this->da[$pfad]);
			return;
		}
		$inhalt = random_bytes(mt_rand(1, 4) === 1 ? mt_rand(200000, 900000) : mt_rand(10, 60000));
		if ($was <= 6 && $this->frueher !== []) {
			[$pfad, $inhalt] = $this->frueher[mt_rand(max(0, count($this->frueher) - 30), count($this->frueher) - 1)];
		}
		$this->da[$pfad] = $inhalt;
		// Jede Änderung hat ihre eigene Zeit, sonst gälte die Datei als unverändert
		$this->datei($pfad, $inhalt, $this->dateizeit++);
	}

	/** Viele Dateien in einem Pack, von denen bald nur noch ein Teil gebraucht wird: Dann lohnt sich das Umpacken */
	private function vieleAufEinmal(): void {
		$this->verlauf .= ' viele Dateien';
		for ($i = 0; $i < 10; $i++) {
			$pfad = 'alice/files/o' . mt_rand(0, 3) . '/' . mt_rand(0, 9) . '.bin';
			$this->da[$pfad] = random_bytes(mt_rand(100000, 300000));
			$this->datei($pfad, $this->da[$pfad], $this->dateizeit++);
		}
	}

	/**
	 * Der Pack, den die meisten Stände brauchen, geht verloren, und in der Quelle ist inzwischen alles anders: Heil sind dann nur die neuen Stände.
	 * Manchmal soll gerade dann auch nur noch wenig aufbewahrt werden.
	 */
	private function grosserSchaden(): void {
		$n = $this->m->wichtigster();
		if ($n === null) {
			return;
		}
		$this->verlauf .= ' alles neu,';
		foreach (array_keys($this->da) as $pfad) {
			$this->da[$pfad] = random_bytes(mt_rand(10, 60000));
			$this->datei($pfad, $this->da[$pfad], $this->dateizeit++);
		}
		$this->verlieren($n);
		if (mt_rand(1, 2) === 1) {
			$this->regeln(1);
		}
	}

	private function verlust(): void {
		$ordner = ['index', 'index', 'staende', 'staende'][mt_rand(0, 15)] ?? 'packs';
		$namen = $this->m->namen($ordner);
		if ($namen === []) {
			return;
		}
		$n = $namen[mt_rand(0, count($namen) - 1)];
		$this->verlieren($n);
	}

	/** Mitten im Löschen über mehrere Tage geht der Pack kaputt, in den umgepackt wurde, was in den alten noch steckt, und genau an so einer Stelle */
	private function verlustBeimLoeschen(): void {
		$alte = array_map(\OCA\Komplettsicherung\Ablage\Namen::pack(...), $this->pdo->query('SELECT name FROM ks_lauf_pack WHERE zustand = 2')->fetchAll(\PDO::FETCH_COLUMN));
		$neue = $alte === [] ? [] : $this->m->zweite($alte);
		if ($neue !== []) {
			$this->verlauf .= ' beim Löschen';
			$this->verlieren(...$neue[mt_rand(0, count($neue) - 1)]);
		}
	}

	/** @param int|null $wo dort kippt ein Byte; null = irgendwo, oder die Datei ist ganz weg */
	private function verlieren(string $n, ?int $wo = null): void {
		$ordner = strstr($n, '/', true);
		$this->ebenVerloren = true;
		$this->indexVerloren = $this->indexVerloren || $ordner === 'index';
		if ($wo === null && mt_rand(1, 2) === 1) {
			unset($this->m->dateien[$n]);
			$this->verlauf .= ' verloren ' . substr($n, 0, 15);
		} else {
			$wo ??= mt_rand(0, strlen($this->m->dateien[$n]) - 1);
			$this->m->dateien[$n][$wo] = chr(ord($this->m->dateien[$n][$wo]) ^ 1);
			$this->verlauf .= ' gekippt ' . substr($n, 0, 15);
		}
		if (mt_rand(1, 3) === 1 && $ordner !== 'index') {
			$this->papierkorb[] = [$this->m->tag + mt_rand(1, 35), $n];
		}
	}

	private function wiederDa(int $tag): void {
		foreach ($this->papierkorb as $i => [$wann, $n]) {
			if ($wann <= $tag) {
				unset($this->papierkorb[$i]);
				if ($this->m->zurueck($n)) {
					$this->verlauf .= ' wieder da ' . substr($n, 0, 15);
				}
			}
		}
	}

	private function einTag(): void {
		$umgepackt = $this->dienst(Konfig::class)->merker('umpacken_zuletzt');
		$this->verlauf .= ' ' . $this->lauf(mt_rand(1, 2) === 1);
		if ($this->dienst(Konfig::class)->merker('umpacken_zuletzt') !== $umgepackt && mt_rand(1, 3) === 1) {
			// Das Umgepackte hat den letzten Platz genommen, und seine Größe nennt das Ziel nicht
			$this->vollBis = $this->m->tag + mt_rand(5, 12);
			$this->m->grenze = $this->m->belegt() + mt_rand(0, 400000);
			$this->verlauf .= " nach dem Umpacken voll bis $this->vollBis";
		}
		if (mt_rand(1, 10) === 1) {
			$this->jetzt += 3600;
			$this->neuerProzess();
			$this->verlauf .= ' noch ein Lauf ' . $this->lauf(false);
		}
		$this->m->tagesende();
	}

	/**
	 * Der Vertrag endet, oft mitten in einem Lauf, und geht nach 30 Tagen weiter: Solange lehnt der Speicher alles ab. Für die Mitschrift vergeht dabei
	 * kein Tag, denn an der Ablage ändert sich nichts, und Fristen laufen nicht weiter.
	 */
	private function gesperrt(): void {
		$this->verlauf .= ' 30 Tage gesperrt';
		$sperren = function (): void {
			$this->ziel->fehler = ZielFehler::GESPERRT;
			$this->ziel->fehlerZahl = PHP_INT_MAX;
		};
		$this->neuerProzess();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->ziel->beiAufruf = [mt_rand(1, 120), $sperren];
		for ($i = 0; $i < 400 && $this->dienst(Laufablage::class)->lesen($id)['beendet'] === null; $i++) {
			$this->neuerProzess();
			$this->jetzt++;
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		}
		$this->ziel->beiAufruf = null;
		$sperren();
		$this->neuerProzess();
		$k = $this->dienst(Konfig::class);
		$vorher = [$k->schadenOffen(), $k->beschaedigteStaende(), $k->aufgegebeneStaende($this->jetzt)];
		$dateien = $this->ziel->dateien;
		for ($i = 0; $i < 30; $i++) {
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			$l = $this->dienst(Laufablage::class)->lesen($id);
			self::assertSame(['fehler', 'gesperrt'], [$l['zustand'] ?? '', $l['fehler'] ?? ''], $this->verlauf);
		}
		self::assertSame(1, $this->pruefen(['--alles' => true]), $this->verlauf);
		$this->neuerProzess();
		$k = $this->dienst(Konfig::class);
		self::assertSame($vorher, [$k->schadenOffen(), $k->beschaedigteStaende(), $k->aufgegebeneStaende($this->jetzt - 30 * self::TAG)], $this->verlauf);
		self::assertSame($dateien, $this->ziel->dateien, $this->verlauf);
		$this->ziel->fehlerZahl = 0;
		$this->neuerProzess();
	}

	private function nurAnhaengen(bool $an): void {
		$this->m->nurAnhaengen = $an;
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = $an;
		$this->verlauf .= $an ? ' nur anhängen' : ' wieder löschen';
	}

	/** Was dieser Server über die Ablage weiß, ist weg oder überholt, oder ein anderer führt sie weiter */
	private function neuerAnfang(): void {
		$this->m->neueSicht();
		switch (mt_rand(1, 5)) {
			case 1:
				$this->verlauf .= ' überholte Sicht';
				$this->dienst(Konfig::class)->merken('sicht_alt', 1);
				break;
			case 2:
				$this->verlauf .= ' an Ort und Stelle zurückgeholt';
				$this->dienst(Blockregister::class)->leeren();
				$this->dienst(Konfig::class)->merken('sicht_alt', 1);
				$this->dienst(Konfig::class)->merken('nummer_offen', 1);
				break;
			default:
				$this->andererServer();
		}
		$this->neuerProzess();
	}

	/** Ein neuer Server mit denselben Dateien übernimmt, oder der vorige kommt mit seinem alten Wissen zurück */
	private function andererServer(): void {
		if ($this->m->nurAnhaengen && $this->m->grenze !== null) {
			// Nichts zu löschen und kein Platz: Dann kann er seine Liste nicht erneuern, und der Nächste weiß nur, was in der alten steht
			$this->m->vergessen();
		}
		$voriger = $this->voriger;
		$this->voriger = ['pdo' => $this->pdo, 'einstellungen' => $this->einstellungen, 'daten' => $this->daten, 'system' => $this->system];
		$von = $this->daten;
		$regeln = array_filter($this->einstellungen, static fn (string $k): bool => str_contains($k, 'aufbewahren_') || str_contains($k, 'nur_anhaengen'), ARRAY_FILTER_USE_KEY);
		if ($voriger !== null && mt_rand(1, 2) === 1) {
			$this->verlauf .= ' der vorige Server übernimmt';
			foreach ($voriger as $k => $v) {
				$this->$k = $v;
			}
			$this->einstellungen = $regeln + $this->einstellungen;
		} else {
			$this->verlauf .= ' neuer Server übernimmt';
			$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
			$this->tabellen();
			$this->einstellungen = $regeln;
			$this->daten = $this->wurzel . '/daten-' . ++$this->server;
			mkdir($this->daten);
			touch($this->daten . '/.ncdata');
			$this->system = ['datadirectory' => $this->daten, 'instanceid' => 'octest' . $this->server] + $this->system;
		}
		self::weg($this->daten . '/alice');
		foreach (array_keys($this->da) as $pfad) {
			$this->datei($pfad, $this->da[$pfad], (int)filemtime($von . '/' . $pfad));
		}
		$this->neuerProzess();
		if (!$this->dienst(AblageDienst::class)->eingerichtet()) {
			$this->dienst(AblageDienst::class)->verbinden($this->schluessel);
		}
		if (mt_rand(1, 3) === 1) {
			// Erst einmal nur nachsehen
			$this->m->fuehrt = false;
			$this->verlauf .= ' prüft vorher=' . $this->pruefen(mt_rand(1, 2) === 1 ? ['--alles' => true] : []);
			$this->m->fuehrt = true;
		}
		try {
			$this->dienst(AblageDienst::class)->kopfPruefen();
		} catch (AblageFehler) {
		}
		$besitz = $this->dienst(Besitzwechsel::class);
		try {
			$besitz->bestaetigen($this->dienst(AblageDienst::class)->besitzstand());
		} catch (ZielFehler $e) {
			// Ohne ein freies Byte geht die Übernahme nicht. Der Admin sieht den Fehler und schafft etwas Platz
			self::assertSame(ZielFehler::VOLL, $e->getMessage());
			$this->verlauf .= ' erst Platz schaffen';
			$this->m->grenze = $this->m->belegt() + 10000;
			$besitz->bestaetigen($this->dienst(AblageDienst::class)->besitzstand());
		}
	}

	/** Ein Lauf bis zum Ende. @param bool $unruhe mit Abbrüchen, Pausen und anderen, die dazwischenkommen */
	private function lauf(bool $unruhe): string {
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$tode = 0;
		$unbemerkt = $this->m->unbemerkt();
		$this->ebenVerloren = false;
		$this->indexEbenVerloren = false;
		for ($i = 0; $i < 400; $i++) {
			$this->neuerProzess();
			$l = $this->dienst(Laufablage::class)->lesen($id);
			self::assertNotNull($l);
			if ($l['beendet'] !== null) {
				$erlaubt = [['fertig', null], ['fehler', 'voll'], ['abgebrochen', 'abgebrochen']];
				if ($this->ebenVerloren || $this->indexEbenVerloren || $this->gescheitert + 1 < $unbemerkt) {
					// Einmal setzt ein Lauf nach einem Schaden neu an. Geht dann noch etwas verloren, schafft es erst der nächste, und der muss. Dasselbe gilt,
					// wenn vorher schon mehr als ein Pack kaputt war, ohne dass es jemand wusste: Jeder Lauf bemerkt mindestens einen davon
					$erlaubt = [...$erlaubt, ['fehler', 'block_fehlt'], ['fehler', 'beschaedigt'], ['fehler', 'lueckenhaft']];
				}
				self::assertContains([$l['zustand'], $l['fehler']], $erlaubt, $this->verlauf);
				$this->gescheitert = in_array($l['fehler'], ['block_fehlt', 'beschaedigt', 'lueckenhaft'], true) ? $this->gescheitert + 1 : 0;
				if ($l['fehler'] === 'voll') {
					$this->nichtWegenUmpacken();
				}
				$this->nachDemLauf($l['zustand']);
				return $l['zustand'];
			}
			$this->jetzt = max($this->jetzt + 1, $l['naechster']);
			if ($unruhe && $tode < 3 && mt_rand(1, 3) === 1) {
				$tode++;
				$n = mt_rand(1, 60);
				if (mt_rand(1, 3) === 1) {
					$this->dbTodBei = 12 * $n;
				} else {
					$this->ziel->todBei = $n;
					$this->ziel->todDanach = mt_rand(0, 1) === 1;
				}
			}
			$stuecke = $unruhe && $i < 60 && mt_rand(1, 3) !== 1 ? mt_rand(1, 40) : 0;
			try {
				for ($k = 0; $k < $stuecke; $k++) {
					$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(0));
				}
				if ($stuecke === 0) {
					$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
				}
				$this->m->angekommen();
			} catch (Tod) {
				$this->m->gestorben();
				$this->verlauf .= " tot$i";
			}
			if ($unruhe && mt_rand(1, 4) === 1) {
				$this->neuerProzess();
				$this->dazwischen();
			}
		}
		self::fail('Der Lauf endet nicht' . $this->verlauf);
	}

	/** Was in der Pause zwischen zwei Stücken geschehen kann */
	private function dazwischen(): void {
		switch (mt_rand(1, 6)) {
			case 1:
				$this->verlauf .= ' pruefen=' . $this->pruefen([]);
				break;
			case 2:
				$this->verlust();
				break;
			case 3:
				$this->verlauf .= ' stöbern';
				$namen = $this->m->namen('index');
				if ($namen !== [] && mt_rand(1, 2) === 1) {
					unset($this->m->dateien[$namen[mt_rand(0, count($namen) - 1)]]);
					$this->verlauf .= ' ohne Index';
					$this->indexVerloren = $this->indexEbenVerloren = true;
				}
				$this->dienst(Verzeichnis::class)->laden(new Zeitbudget(null));
				break;
			case 4:
				if (mt_rand(1, 3) === 1) {
					$this->verlauf .= ' abbrechen';
					$this->dienst(Laufdienst::class)->abbrechen();
				}
				break;
			default:
				$this->dienst(Laufdienst::class)->uebersicht();
		}
		$this->neuerProzess();
	}

	/** Fehlt ein Pack ganz, sieht das jeder Lauf, der fertig wird: Jeder betroffene Stand steht in der Liste, oder die Zuordnung ist noch offen. */
	private function nachDemLauf(string $zustand): void {
		$k = $this->dienst(Konfig::class);
		self::assertSame([], $this->m->verstoesse, $this->verlauf . "\nder App bekannt: " . implode(' ', $k->beschaedigteStaende()) . $this->register());
		if ($zustand === 'fertig' && !$this->ebenVerloren && !$k->schadenOffen()) {
			self::assertSame([], array_values(array_diff($this->m->beschaedigte(true), $k->beschaedigteStaende())), 'nicht gemeldet' . $this->verlauf);
			$vergessen = array_values(array_diff($this->m->beschaedigteBemerkt(), $k->beschaedigteStaende()));
			self::assertSame([], $vergessen, 'wieder vergessen' . $this->verlauf . "\n" . implode("\n", array_map($this->m->zumStand(...), $vergessen)) . $this->register());
		}
	}

	/**
	 * Ist das Ziel voll und die Sicherung gescheitert, darf dort nichts mehr doppelt liegen, was vorher nur zum Platzsparen neu gepackt wurde. Außer es
	 * passt nicht einmal eine kleine Index-Datei hin, oder der Index ging mitten in diesem Lauf verloren: Dann weiß es erst der nächste.
	 */
	private function nichtWegenUmpacken(): void {
		if ($this->indexEbenVerloren || $this->m->nurAnhaengen || $this->m->grenze === null || $this->m->grenze - $this->m->belegt() < 100000) {
			return;
		}
		$voll = $this->dienst(Konfig::class)->merker('platz_voll');
		$alte = $this->pdo->query("SELECT name FROM ks_lauf_pack WHERE nr LIKE '>%' AND zustand = 0 AND vorgemerkt > 0 AND vorgemerkt < $voll")->fetchAll(\PDO::FETCH_COLUMN);
		foreach ($alte as $p) {
			$orte = $this->dienst(Blockregister::class)->orte($this->m->inHeilem(Namen::pack($p)));
			$neue = array_column($this->dienst(Blockregister::class)->nachfolger($p), 'pack');
			$doppelt = array_filter($orte, static fn (array $o): bool => in_array($o['pack'], $neue, true));
			self::assertSame([], $doppelt, "Umgepacktes aus $p nimmt den Platz" . $this->verlauf);
		}
	}

	/** Zum Nachsehen: was die App über schadhafte und die genannten Packs weiß. @param list<string> $packs */
	private function register(array $packs = []): string {
		$aus = '';
		foreach ($this->pdo->query('SELECT * FROM ks_lauf_pack')->fetchAll() as $z) {
			if ((int)$z['zustand'] !== 0 || in_array(\OCA\Komplettsicherung\Ablage\Namen::pack($z['name']), $packs, true)) {
				$aus .= "\nRegister " . json_encode($z);
			}
		}
		return $aus;
	}

	/** @param array<string, bool> $mit */
	private function pruefen(array $mit): int {
		$this->neuerProzess();
		$this->setzen(IFactory::class, $this->sprachen());
		$code = $this->dienst(Pruefen::class)->run(new ArrayInput($mit), new BufferedOutput());
		$this->m->angekommen();
		$this->neuerProzess();
		return $code;
	}

	/** Alles lesen: Danach ist jeder Schaden gemeldet. */
	private function allesPruefen(): void {
		$fehlt = $this->m->beschaedigte();
		$code = $this->pruefen(['--alles' => true]);
		$this->verlauf .= ' alles geprüft';
		$gemeldet = $this->dienst(Konfig::class)->beschaedigteStaende();
		self::assertSame([], array_values(array_diff($fehlt, $gemeldet)), implode("\n", $this->m->fehlt()) . $this->verlauf);
		self::assertTrue($fehlt === [] || $code === 1, $this->verlauf);
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			if (!in_array($s, $gemeldet, true)) {
				self::assertNotSame([], $this->inhalt($s), $s . $this->verlauf);
			}
		}
		$this->neuerProzess();
	}
}
