<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

use OCA\Komplettsicherung\Ablage\Ablage;
use OCA\Komplettsicherung\Ablage\Aufbewahrung;
use OCA\Komplettsicherung\Ablage\PackDatei;
use OCA\Komplettsicherung\Krypto\Umschlag;

/**
 * Merkt sich am Register der App vorbei, was je am Ziel lag, und weiß deshalb genau, welcher Block wo noch heil ist, welcher Stand ihn braucht
 * und ob die App gerade die letzte heile Kopie löscht. Was die App weiß, spielt hier keine Rolle, nur was sie gesehen haben muss: Einen Schaden
 * hat sie bemerkt, wenn sie den Pack nach dem Schaden ganz gelesen oder ohne ihn aufgelistet hat. Vergessen darf sie das nie mehr. Geht in einem
 * schadhaften Pack später noch ein Block kaputt, ist das ein neuer Schaden.
 *
 * Auch welcher Block über keinen Weg mehr zu finden ist, rechnet sie selbst aus, von jedem Stand aus durch die Verzeichnisse. Durch ein kaputtes geht
 * es noch bis zum Ende der Frist weiter; was danach keiner mehr findet, darf weg. Verschwundene Stände zählen mit, bis ein anderer Server übernimmt, der nie von ihnen wusste.
 */
final class Mitschrift extends RamZiel {
	/** So viele Tage bleibt auch, was keiner mehr finden kann. Mit Absicht nicht aus der App übernommen */
	private const FRIST = 14;

	public ?Ablage $ablage = null;
	public int $tag = 0;
	/** @var (\Closure(): int)|null */
	public ?\Closure $uhr = null;
	/** Die App darf hier nichts löschen */
	public bool $nurAnhaengen = false;
	/** Sagt das Ziel, wie viel frei ist? */
	public bool $nenntPlatz = false;
	/** Wer gerade arbeitet, führt die Ablage; was andere bemerken, müssen sie niemandem sagen */
	public bool $fuehrt = true;
	/** @var array<string, array{string, ?string}> schadhafte Packs und Stände, von denen die App weiß => wo es ihr auffiel, und was dort lag */
	private array $bemerkt = [];
	/** @var array<string, array{string, ?string}> eben gesehen, aber der Prozess kann noch sterben, bevor er es festhält */
	private array $gesehen = [];
	/** @var array<string, int> Pack => Tag, seit dem ihn kein Stand mehr braucht */
	private array $frei = [];
	/** @var list<string> Verstöße der App */
	public array $verstoesse = [];
	/** @var array<string, string> Pack => Inhalt, wie er geschrieben wurde */
	private array $echt = [];
	/** @var array<string, list<array{0: string, 1: string, 2: int, 3: int}>> Pack => Blöcke */
	private array $bloecke = [];
	/** @var array<string, int> Block => Länge */
	private array $laenge = [];
	/** @var array<string, array<string, true>> Block => Packs, in denen er steht */
	private array $orte = [];
	/** @var array<string, true> Packs, die die App gelöscht hat */
	private array $weg = [];
	/** @var array<string, int> Pack => wann ihn die App zuletzt ganz und heil gelesen hat */
	private array $gelesen = [];
	/** @var array<string, array<string, true>> Stand => alle Blöcke, die er braucht */
	private array $braucht = [];
	/** @var array<string, string> Stand => Inhalt, wie er geschrieben wurde */
	private array $staende = [];
	/** @var array<string, true> verschwundene Stände, von denen der jetzige Server nichts weiß, auch wieder aufgetauchte, die er noch nicht gesehen hat */
	private array $abgeschrieben = [];
	/** @var array<string, list<string>> Block oder Stand => was direkt darunter steht */
	private array $kinder = [];
	/** @var array<string, array{seit: int, wieder: int}> Stand oder Block => seit welchem Tag er nicht lesbar ist, und seit wie vielen Tagen doch wieder */
	private array $unlesbar = [];

	#[\Override]
	public function schreiben(string $name, string $inhalt): void {
		try {
			parent::schreiben($name, $inhalt);
		} finally {
			// Auch wenn der Prozess gleich nach dem Hochladen stirbt, liegt es dort
			if (($this->dateien[$name] ?? null) === $inhalt) {
				$this->vermerken($name, $inhalt);
			}
		}
	}

	#[\Override]
	public function lesen(string $name): string {
		$t = parent::lesen($name);
		$this->ganzGelesen($name, $t);
		return $t;
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$t = parent::lesenTeil($name, $ab, $laenge);
		if ($ab === 0 && $laenge === strlen($this->dateien[$name])) {
			$this->ganzGelesen($name, $t);
		}
		return $t;
	}

	#[\Override]
	public function platz(): array {
		return $this->nenntPlatz ? ['belegt' => $this->belegt(), 'gesamt' => $this->grenze] : parent::platz();
	}

	private function ganzGelesen(string $name, string $inhalt): void {
		if (isset($this->staende[$name]) && $this->fuehrt && $inhalt !== $this->staende[$name]) {
			$this->gesehen[$name] = [$this->woher(), $inhalt];
		}
		// Wer nur einen Block braucht und den Rest vorsorglich mitliest, prüft ihn nicht
		if (!isset($this->echt[$name]) || !$this->fuehrt || !str_contains($this->woher(), 'PackDatei::pruefen')) {
			return;
		}
		if ($inhalt === $this->echt[$name]) {
			$this->gelesen[$name] = ($this->uhr)();
		} else {
			$this->gesehen[$name] = [$this->woher(), $inhalt];
		}
	}

	private function woher(): string {
		$aus = [];
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $z) {
			if (str_contains($z['class'] ?? '', '\\Komplettsicherung\\') && !str_contains($z['class'], '\\Tests\\')) {
				$aus[] = substr(strrchr($z['class'], '\\'), 1) . '::' . $z['function'];
			}
		}
		return "Tag $this->tag " . implode(' < ', array_slice($aus, 0, 9));
	}

	#[\Override]
	public function auflisten(string $ordner): \Generator {
		foreach (parent::auflisten($ordner) as $name => $groesse) {
			unset($this->abgeschrieben[$name]);
			yield $name => $groesse;
		}
		if ($ordner === 'packs' && $this->fuehrt) {
			foreach (array_diff_key($this->echt, $this->dateien, $this->weg) as $name => $_) {
				$this->gesehen[(string)$name] ??= [$this->woher(), null];
			}
		}
	}

	/** Der Prozess lebt noch: Was er gesehen hat, hat er auch festgehalten */
	public function angekommen(): void {
		$this->bemerkt = array_replace($this->bemerkt, $this->gesehen);
		$this->gesehen = [];
	}

	public function gestorben(): void {
		$this->gesehen = [];
	}

	/** So viele Packs sind schadhaft, ohne dass die App das schon bemerkt haben muss */
	public function unbemerkt(): int {
		$n = 0;
		foreach (array_diff_key($this->echt, $this->weg) as $name => $echt) {
			$jetzt = $this->dateien[$name] ?? null;
			$n += $jetzt !== $echt && ($this->bemerkt[$name][1] ?? $echt) !== $jetzt ? 1 : 0;
		}
		return $n;
	}

	/** Dieser Server konnte dem nächsten nicht sagen, was er weiß */
	public function vergessen(): void {
		$this->bemerkt = [];
	}

	/** Ein anderer Server führt weiter, oder dieser fängt mit einer zurückgeholten Datenbank neu an. Was bis dahin verschwunden ist, vermisst er nicht */
	public function neueSicht(): void {
		$this->abgeschrieben = array_fill_keys(array_keys(array_diff_key($this->staende, $this->dateien, $this->weg)), true);
	}

	/** Jemand holt eine verlorene oder beschädigte Datei aus dem Papierkorb des Speichers. Was die App selbst gelöscht hat, bleibt weg */
	public function zurueck(string $name): bool {
		$inhalt = $this->echt[$name] ?? $this->staende[$name] ?? null;
		if ($inhalt === null || isset($this->weg[$name]) || ($this->dateien[$name] ?? null) === $inhalt) {
			return false;
		}
		$this->dateien[$name] = $inhalt;
		unset($this->bemerkt[$name], $this->gesehen[$name]);
		return true;
	}

	private function vermerken(string $name, string $inhalt): void {
		unset($this->weg[$name]);
		if (str_starts_with($name, 'packs/') && $this->ablage !== null && !isset($this->echt[$name])) {
			$this->echt[$name] = $inhalt;
			$eigen = new RamZiel();
			$eigen->dateien[$name] = $inhalt;
			$this->bloecke[$name] = PackDatei::verzeichnisLesen(new Ablage($this->ablage->id, $eigen, $this->ablage->haupt()), basename($name), strlen($inhalt));
			foreach ($this->bloecke[$name] as $b) {
				$this->orte[$b[1]][$name] = true;
			}
		}
		if (str_starts_with($name, 'staende/')) {
			$this->staende[$name] = $inhalt;
			foreach (array_keys($this->brauchtStand($name)) as $b) {
				if (array_diff_key($this->orte[$b], $this->weg) === []) {
					$this->verstoesse[] = "Neuer Stand $name braucht Block $b, den die App gelöscht hat";
				}
			}
		}
	}

	#[\Override]
	public function loeschen(string $name): void {
		if ($this->nurAnhaengen && $name !== 'sperre.json') {
			$this->verstoesse[] = "$name gelöscht, obwohl nur angehängt werden darf";
		}
		// Ohne sein Verzeichnis am Ende weiß niemand mehr, was in einem Pack liegt
		if (isset($this->dateien[$name], $this->echt[$name]) && $this->verzeichnisHeil($name)) {
			$gebraucht = $this->gebraucht();
			$geschuetzt = null;
			foreach ($this->bloecke[$name] as $b) {
				if (isset($gebraucht[$b[1]]) && $this->heileOrte($b[1]) === [$name] && !$this->ebenGelesen($b[1], $name)) {
					$geschuetzt ??= $this->geschuetzt();
					if (!isset($geschuetzt[$b[1]])) {
						continue;
					}
					$this->verstoesse[] = "Letzte heile Kopie ($b[0]) gelöscht: " . $this->ort($b[1]) . ' jetzt ' . substr($name, 0, 15) . $this->wer($b[1]);
				}
			}
		}
		$da = isset($this->dateien[$name]);
		// Nach einem Abbruch wird noch einmal gelöscht, was schon weg ist
		if ($da && str_starts_with($name, 'staende/')) {
			// Am Ziel gemessen. Einen Schaden, den sie noch nicht sehen konnte, darf die App nicht wissen; jeden anderen muss sie berücksichtigen
			$kaputt = $this->beschaedigteBemerkt();
			$heil = array_diff(array_map('basename', $this->namen('staende')), $kaputt);
			if (count($heil) <= Aufbewahrung::MINDESTENS && (in_array(basename($name), $heil, true) || count($heil) + count($kaputt) <= Aufbewahrung::MINDESTENS)) {
				$this->verstoesse[] = "Stand $name gelöscht, obwohl es nur " . count($heil) . ' heile gab: ' . implode(' ', $heil) . "\nbeschädigt:\n"
					. implode("\n", array_map(fn (string $s): string => $s . "\n" . $this->zumStand($s), $kaputt));
			}
		}
		try {
			parent::loeschen($name);
		} finally {
			// Auch wenn der Prozess gleich danach stirbt, ist sie weg
			if ($da && !isset($this->dateien[$name])) {
				$this->weg[$name] = true;
			}
		}
	}

	/** @return list<string> Blöcke in diesem Pack, wenn er ganz heil dort liegt, sonst keine */
	public function inHeilem(string $name): array {
		return isset($this->echt[$name]) && ($this->dateien[$name] ?? null) === $this->echt[$name] ? array_column($this->bloecke[$name], 1) : [];
	}

	/** Was erst nach dem letzten Lesen kaputtging, kann keiner wissen: Die App muss es innerhalb eines Tages vor dem Löschen heil gelesen haben */
	private function ebenGelesen(string $block, string $ausser): bool {
		foreach (array_map('strval', array_keys($this->orte[$block])) as $p) {
			if ($p !== $ausser && isset($this->dateien[$p]) && ($this->gelesen[$p] ?? 0) >= ($this->uhr)() - 86400) {
				return true;
			}
		}
		return false;
	}

	public function verzeichnisHeil(string $name): bool {
		$letzter = $this->bloecke[$name][count($this->bloecke[$name]) - 1];
		$ende = $letzter[2] + $letzter[3];
		return strlen($this->dateien[$name]) === strlen($this->echt[$name]) && substr($this->dateien[$name], $ende) === substr($this->echt[$name], $ende);
	}

	/** @return list<string> */
	private function heileOrte(string $block): array {
		return array_values(array_filter(array_map('strval', array_keys($this->orte[$block] ?? [])), fn (string $p): bool => $this->heilIn($block, $p, $this->dateien[$p] ?? null)));
	}

	/** Steht der Block in diesem Inhalt des Packs noch richtig? */
	private function heilIn(string $block, string $pack, ?string $inhalt): bool {
		foreach ($inhalt !== null ? $this->bloecke[$pack] : [] as $b) {
			if ($b[1] === $block && substr($inhalt, $b[2], $b[3]) === substr($this->echt[$pack], $b[2], $b[3])) {
				return true;
			}
		}
		return false;
	}

	/** Weiß die App, dass der Block in diesem Pack nicht mehr heil ist? */
	private function kaputtBemerkt(string $block, string $pack): bool {
		return isset($this->weg[$pack]) || (isset($this->bemerkt[$pack]) && !$this->heilIn($block, $pack, $this->bemerkt[$pack][1]));
	}

	private function heil(string $block): bool {
		return $this->heileOrte($block) !== [];
	}

	/** @return list<string> Stände, die es gibt oder geben müsste */
	private function erwartet(): array {
		return array_map('strval', array_keys(array_diff_key($this->staende, $this->weg, array_diff_key($this->abgeschrieben, $this->dateien))));
	}

	/** @return array<string, true> alles, was die Stände brauchen, auch die verschwundenen */
	public function gebraucht(): array {
		$aus = [];
		foreach ($this->erwartet() as $s) {
			$aus += $this->brauchtStand($s);
		}
		return $aus;
	}

	/** So viel Platz bräuchten die Stände, wenn jeder Block nur einmal dort läge und sonst nichts */
	public function gebrauchteBytes(): int {
		$summe = 0;
		foreach ($this->gebraucht() as $id => $_) {
			$p = array_key_first($this->orte[$id]);
			$summe += $this->laenge[$id] ??= array_column($this->bloecke[$p], 3, 1)[$id];
		}
		return $summe;
	}

	/** @return array<string, true> alles, was von irgendeinem Stand aus noch zu finden ist oder wofür die Frist noch läuft */
	private function geschuetzt(): array {
		$aus = [];
		$offen = $this->erwartet();
		while ($offen !== []) {
			$id = array_pop($offen);
			if (!isset($aus[$id])) {
				$aus[$id] = true;
				$kinder = $this->kinder($id);
				if ($kinder !== [] && ($this->lesbar($id) || $this->tag - ($this->unlesbar[$id]['seit'] ?? $this->tag) < self::FRIST)) {
					array_push($offen, ...$kinder);
				}
			}
		}
		return $aus;
	}

	/** @param string $id Stand oder Block */
	private function lesbar(string $id): bool {
		return isset($this->staende[$id]) ? ($this->dateien[$id] ?? null) === $this->staende[$id] : $this->heil($id);
	}

	/** @return list<string> */
	private function kinder(string $von): array {
		if (!isset($this->kinder[$von])) {
			$aus = [];
			if (isset($this->staende[$von])) {
				$aus = $this->ids($this->ablage->oeffnen(Umschlag::STAND, basename($von), $this->staende[$von], PHP_INT_MAX));
			} else {
				$pack = (string)array_key_first($this->orte[$von]);
				foreach ($this->bloecke[$pack] as $b) {
					if ($b[1] === $von && $b[0] !== 'd') {
						$aus = $this->ids($this->ablage->krypto->entschluesseln($b[0], $von, substr($this->echt[$pack], $b[2], $b[3])));
					}
				}
			}
			$this->kinder[$von] = $aus;
		}
		return $this->kinder[$von];
	}

	/** @return array<string, true> */
	private function brauchtStand(string $name): array {
		if (!isset($this->braucht[$name])) {
			$aus = [];
			$offen = $this->kinder($name);
			while ($offen !== []) {
				$id = array_pop($offen);
				if (isset($aus[$id])) {
					continue;
				}
				$aus[$id] = true;
				array_push($offen, ...$this->kinder($id));
			}
			$this->braucht[$name] = $aus;
		}
		return $this->braucht[$name];
	}

	/** @return list<string> alle Block-IDs, die in diesem Text stehen, ohne das Format zu kennen */
	private function ids(string $text): array {
		preg_match_all('/(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])/', $text, $m);
		return array_values(array_filter(array_unique($m[0]), fn (string $id): bool => isset($this->orte[$id])));
	}

	/**
	 * Stände, denen wirklich etwas fehlt.
	 *
	 * @param bool $nurFehlende true = nur, wessen Block in keinem Pack mehr liegt, auch nicht in einem kaputten
	 * @param bool $ganzePacks true = auch, wer etwas aus einem Pack braucht, der an anderer Stelle beschädigt ist
	 * @return list<string>
	 */
	public function beschaedigte(bool $nurFehlende = false, bool $ganzePacks = false): array {
		$aus = [];
		foreach ($this->namen('staende') as $s) {
			if ($this->dateien[$s] !== $this->staende[$s]) {
				$aus[] = basename($s);
				continue;
			}
			foreach (array_keys($this->brauchtStand($s)) as $b) {
				$b = (string)$b;
				$gut = array_filter($this->heileOrte($b), fn (string $p): bool => !$ganzePacks || $this->dateien[$p] === $this->echt[$p]);
				if ($gut === [] && !($nurFehlende && array_intersect_key($this->orte[$b], $this->dateien) !== [])) {
					$aus[] = basename($s);
					break;
				}
			}
		}
		sort($aus);
		return $aus;
	}

	/**
	 * Stände, denen etwas fehlt, und die App hat jede schadhafte Stelle schon gesehen: Sie müssen gemeldet sein.
	 *
	 * @return list<string>
	 */
	public function beschaedigteBemerkt(): array {
		$aus = [];
		foreach ($this->namen('staende') as $s) {
			if ($this->dateien[$s] !== $this->staende[$s] && isset($this->bemerkt[$s])) {
				$aus[] = basename($s);
				continue;
			}
			foreach (array_keys($this->brauchtStand($s)) as $b) {
				$b = (string)$b;
				if (!$this->heil($b) && array_filter(array_map('strval', array_keys($this->orte[$b])), fn (string $p): bool => !$this->kaputtBemerkt($b, $p)) === []) {
					$aus[] = basename($s);
					break;
				}
			}
		}
		return $aus;
	}

	private function wer(string $block): string {
		$aus = [];
		foreach ($this->erwartet() as $s) {
			if (isset($this->brauchtStand($s)[$block])) {
				$aus[] = substr($s, 8, 20) . (isset($this->dateien[$s]) ? ($this->dateien[$s] === $this->staende[$s] ? '' : ' unlesbar') : ' verschwunden');
			}
		}
		return ', gebraucht von ' . implode(', ', $aus);
	}

	private function ort(string $b): string {
		$gut = $this->heileOrte($b);
		$aus = substr($b, 0, 12);
		foreach (array_map('strval', array_keys($this->orte[$b])) as $p) {
			$aus .= ' ' . substr($p, 0, 15) . ' ' . (isset($this->dateien[$p]) ? (in_array($p, $gut, true) ? 'heil' : 'kaputt') : (isset($this->weg[$p]) ? 'gelöscht' : 'verloren'));
		}
		return $aus;
	}

	/** Zum Nachsehen, wenn etwas nicht stimmt. @return list<string> */
	public function fehlt(): array {
		$aus = [];
		foreach (array_keys($this->gebraucht()) as $b) {
			$b = (string)$b;
			if (!$this->heil($b)) {
				$aus[] = $this->ort($b);
			}
		}
		return $aus;
	}

	/** Zum Nachsehen: alles über einen Pack */
	public function zumPack(string $name): string {
		return ($this->bemerkt[$name][0] ?? 'nicht bemerkt') . (!isset($this->dateien[$name]) ? ', nicht da' : ($this->dateien[$name] === $this->echt[$name] ? ', heil' : ($this->verzeichnisHeil($name) ? ', kaputt' : ', Verzeichnis kaputt')));
	}

	/** Zum Nachsehen: was dem Stand fehlt und seit wann die App das weiß */
	public function zumStand(string $stand): string {
		$aus = [];
		foreach (array_keys($this->brauchtStand('staende/' . $stand)) as $b) {
			$b = (string)$b;
			if (!$this->heil($b)) {
				foreach (array_keys($this->orte[$b]) as $p) {
					$aus[$p] = substr($b, 0, 12) . " in $p: " . $this->zumPack((string)$p) . (isset($this->weg[$p]) ? ', gelöscht' : '');
				}
			}
		}
		return implode("\n", $aus);
	}

	/** Am Ende jedes Tages: Was ist seit wann nicht lesbar, und welche Packs braucht seit wann keiner mehr? */
	public function tagesende(): void {
		$alle = $this->gebraucht() + array_fill_keys($this->erwartet(), true);
		$this->unlesbar = array_intersect_key($this->unlesbar, $alle);
		foreach (array_map('strval', array_keys($alle)) as $id) {
			if (!$this->lesbar($id)) {
				$this->unlesbar[$id] = ['seit' => $this->unlesbar[$id]['seit'] ?? $this->tag, 'wieder' => 0];
			} elseif (isset($this->unlesbar[$id]) && ++$this->unlesbar[$id]['wieder'] > 7) {
				// So lange kann es dauern, bis die App merkt, dass es wieder da war
				unset($this->unlesbar[$id]);
			}
		}
		$gebraucht = $this->geschuetzt();
		$frei = [];
		foreach ($this->namen('packs') as $p) {
			if (!array_filter($this->bloecke[$p] ?? [], static fn (array $b): bool => isset($gebraucht[$b[1]]))) {
				$frei[$p] = $this->frei[$p] ?? $this->tag;
			}
		}
		$this->frei = $frei;
	}

	/**
	 * Wo Blöcke liegen, die gebraucht werden und sonst nur noch in einem dieser Packs heil sind: Geht es dort kaputt, kommt es auf diese an.
	 *
	 * @param list<string> $andere
	 * @return list<array{string, int}> Pack und eine Stelle in dem Block
	 */
	public function zweite(array $andere): array {
		$gebraucht = $this->gebraucht();
		$aus = [];
		foreach ($andere as $p) {
			foreach ($this->bloecke[$p] ?? [] as $b) {
				$orte = isset($gebraucht[$b[1]]) ? $this->heileOrte($b[1]) : [];
				if (count($orte) === 2 && in_array($p, $orte, true)) {
					$neu = $orte[0] === $p ? $orte[1] : $orte[0];
					foreach (in_array($neu, $andere, true) ? [] : $this->bloecke[$neu] as $c) {
						if ($c[1] === $b[1]) {
							$aus[] = [$neu, $c[2] + intdiv($c[3], 2)];
						}
					}
				}
			}
		}
		return $aus;
	}

	/** @return string|null der Pack, den die meisten Stände brauchen */
	public function wichtigster(): ?string {
		$zahl = [];
		foreach ($this->namen('staende') as $s) {
			$packs = [];
			foreach (array_keys($this->brauchtStand($s)) as $b) {
				$packs += array_fill_keys($this->heileOrte((string)$b), 1);
			}
			foreach (array_keys($packs) as $p) {
				$zahl[$p] = ($zahl[$p] ?? 0) + 1;
			}
		}
		arsort($zahl);
		return $zahl === [] ? null : (string)array_key_first($zahl);
	}

	/** @return array<string, int> Packs, die seit mindestens so vielen Tagen keiner braucht => seit wie vielen */
	public function ueberfluessig(int $tage): array {
		return array_filter(array_map(fn (int $seit): int => $this->tag - $seit, $this->frei), static fn (int $n): bool => $n >= $tage);
	}
}
