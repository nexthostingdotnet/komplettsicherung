<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Packt Packs neu, von deren Inhalt nur noch ein Teil gebraucht wird (Plan 4). Sonst wächst der Platz am Ziel weit über das hinaus,
 * was die Stände brauchen, denn ein Pack wird erst gelöscht, wenn keiner mehr etwas daraus braucht.
 *
 * Gelöscht wird hier nichts. Ein Block bekommt seinen neuen Ort erst, wenn der neue Pack am Ziel liegt, wieder gelesen und geprüft ist.
 * Der alte Pack hat danach keinen gebrauchten Block mehr, wird wie jeder andere vorgemerkt und verschwindet frühestens nach sieben Tagen,
 * einem weiteren Durchgang durch alle Stände und einem neu geschriebenen Index. Bis dahin liegt alles doppelt am Ziel; ein Abbruch
 * an jeder Stelle hinterlässt höchstens einen neuen Pack, den keiner braucht.
 */
class Umpacker {
	/** Ein Pack kommt in Frage, wenn mindestens dieser Teil seines Inhalts nicht mehr gebraucht wird … */
	private const AB = 0.25;
	/** Am vollen Ziel lohnt auch weniger */
	private const AB_ENG = 0.1;
	/** … und es geht nur so lange weiter, bis der Überhang aller Packs unter diesem Teil des Gebrauchten liegt */
	private const BIS = 0.08;
	private const BIS_ENG = 0.02;
	/** Je Runde (höchstens eine in der Woche) wird höchstens dieser Teil des Gebrauchten neu geschrieben */
	private const JE_RUNDE = 0.03;
	private const JE_RUNDE_MINDESTENS = 67108864;
	/** Weniger lohnt den Verkehr nicht */
	private const LOHNT = 262144;
	private const HOECHSTENS_PACKS = 5000;
	/** So viel bleibt am Ziel mindestens frei */
	private const RESERVE = 268435456;
	/** Passt am vollen Ziel auch so wenig nicht mehr hin, lohnt kein weiterer Versuch */
	private const KLEINSTER = 65536;
	/** Lücken bis zu dieser Größe werden mitgelesen, statt einzeln anzufragen */
	private const LUECKE = 262144;

	public function __construct(
		private AblageZugang $zugang,
		private Blockregister $register,
		private Index $index,
		private Schaden $schaden,
	) {
	}

	/**
	 * Ein neuer Pack je Aufruf. Nur nach einem vollständigen Durchgang durch alle Stände mit dieser Epoche aufrufen. Lässt sich ein Pack nicht
	 * öffnen, ist der Schaden danach gemeldet, und die Epoche gilt nicht mehr.
	 *
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf
	 * @param bool $eng true = das Ziel ist voll, und dieser Lauf ist schon gescheitert: Mit dem, was noch frei ist, zuerst das, was am meisten Platz bringt.
	 *                  Den Platz dafür haben meist die Packs, die der Lauf eben erst hochgeladen hat. Zu einem Stand gehören sie nicht, deshalb gehen davon
	 *                  so viele wieder weg, wie das Umpacken braucht: Blieben sie bis zum Ende ihrer Frist, bekäme es nie genug
	 * @param ?int $frei so viel darf es dafür höchstens nehmen, null = was da ist
	 * @return array{fertig: bool, stand: array<array-key, mixed>} am Ende: packs (ausgeräumte), bytes (neu geschrieben), beschaedigt (Packs, die sich nicht öffnen ließen), platz (true = am Ziel ist zu wenig frei), misslungen, verworfen (so viele Packs dieses Laufs)
	 * @throws ZielFehler
	 */
	public function schritt(array $stand, int $epoche, bool $eng = false, ?int $frei = null): array {
		if ($stand === []) {
			$stand = $this->auswaehlen($epoche, $eng, $frei);
			return ['fertig' => false, 'stand' => $stand];
		}
		$verwerfen = Zeile::texte($stand, 'verwerfen');
		if ($verwerfen !== []) {
			return ['fertig' => false, 'stand' => $this->verwerfen($verwerfen, Zeile::int($stand, 'verworfen')) + $stand];
		}
		$offen = Zeile::zahlen($stand, 'offen');
		if ($offen === [] && $eng && Zeile::int($stand, 'packs') === 0) {
			// Im Index brauchten die Packs dieses Laufs ihre Frist
			return ['fertig' => true, 'stand' => $stand];
		}
		if ($offen === []) {
			// Alles Umgezogene steht im Index, bevor die Frist der alten Packs beginnt
			try {
				return ['fertig' => $this->index->schreibenNeue(), 'stand' => $stand];
			} catch (ZielFehler $e) {
				if ($e->getMessage() !== ZielFehler::VOLL) {
					throw $e;
				}
				// Holt die nächste Sicherung nach, bevor sie ihren Stand schreibt. Das Löschen danach darf daran nicht scheitern, es schafft den Platz
				return ['fertig' => true, 'stand' => ['platz' => true] + $stand];
			}
		}
		$ablage = $this->zugang->ablage();
		$passt = Zeile::intOderNull($stand, 'passt') ?? PHP_INT_MAX;
		// Ein neuer Pack wird nicht viel größer als ein gewöhnlicher
		$ziel = PackDatei::ziel($this->register->summe()['bytes']);
		$voll = min($passt, $ziel + intdiv($ziel, 4));
		$inhalt = '';
		$bloecke = [];
		$aus = [];
		$art = '';
		while ($offen !== []) {
			$p = $this->register->gebrauchtes($offen[0], $epoche);
			if ($p === null || $p['bloecke'] === []) {
				array_shift($offen);
				continue;
			}
			$menge = array_sum(array_column($p['bloecke'], 3));
			if ($eng && $menge > $passt) {
				// Ein kleinerer passt vielleicht noch
				array_shift($offen);
				continue;
			}
			$klasse = PackSchreiber::klasse($p['bloecke'][0][0]);
			if ($aus !== [] && ($klasse !== $art || strlen($inhalt) + $menge > $voll || count($bloecke) + count($p['bloecke']) > PackDatei::BLOECKE)) {
				break;
			}
			array_shift($offen);
			try {
				$neu = $this->lesen($ablage, $p['name'], $p['bloecke']);
			} catch (AblageFehler $e) {
				// Nicht zu entschlüsseln: Der Pack bleibt, wie er ist, und die nächste Sicherung liest alles neu, um ihn zu ersetzen
				$this->schaden->amPack($p['name'], Schaden::zustand($e));
				$stand['beschaedigt'] = Zeile::int($stand, 'beschaedigt') + 1;
				break;
			}
			foreach ($p['bloecke'] as $i => [$a, $id]) {
				$bloecke[] = [$a, $id, strlen($inhalt), strlen($neu[$i])];
				$inhalt .= $neu[$i];
			}
			unset($neu);
			$aus[] = $p['id'];
			$art = $klasse;
		}
		if ($aus !== []) {
			['id' => $id, 'schluss' => $schluss] = PackDatei::schluss($ablage, $inhalt, $bloecke);
			$inhalt .= $schluss;
			$groesse = strlen($inhalt);
			try {
				$ablage->ziel->schreiben(Namen::pack($id), $inhalt);
			} catch (ZielFehler $e) {
				if ($e->getMessage() !== ZielFehler::VOLL) {
					throw $e;
				}
				if ($eng && $groesse > self::KLEINSTER) {
					// Wie viel frei ist, sagt das Ziel nicht: mit der Hälfte noch einmal, und dieselben Packs sind wieder dabei
					$stand['passt'] = intdiv($groesse, 2);
					return ['fertig' => false, 'stand' => $stand];
				}
				// Kein Platz zum Umpacken: Das Löschen danach schafft welchen
				return ['fertig' => false, 'stand' => ['offen' => [], 'platz' => true] + $stand];
			}
			unset($inhalt, $schluss);
			try {
				PackDatei::pruefen($ablage, $id);
			} catch (AblageFehler) {
				// Kam nicht heil an. Die Blöcke bleiben, wo sie sind; auf den neuen Pack verweist noch nichts
				try {
					$ablage->ziel->loeschen(Namen::pack($id));
				} catch (ZielFehler) {
				}
				return ['fertig' => false, 'stand' => ['offen' => [], 'misslungen' => true] + $stand];
			}
			$this->register->umziehen($id, $groesse, $bloecke, $aus);
			$stand['packs'] = Zeile::int($stand, 'packs') + count($aus);
			$stand['bytes'] = Zeile::int($stand, 'bytes') + $groesse;
		}
		$stand['offen'] = $offen;
		return ['fertig' => false, 'stand' => $stand];
	}

	/**
	 * @param non-empty-list<string> $packs
	 * @return array{verwerfen: list<string>, verworfen: int}
	 */
	private function verwerfen(array $packs, int $bisher): array {
		$name = array_shift($packs);
		// Erst hier vergessen: Bricht es dazwischen ab, liegt dort nur eine Datei, die keiner kennt. Umgekehrt sähe es aus, als wäre etwas verloren
		$this->register->packVergessen($name);
		try {
			$this->zugang->ablage()->ziel->loeschen(Namen::pack($name));
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return ['verwerfen' => [], 'verworfen' => $bisher];
		}
		return ['verwerfen' => $packs, 'verworfen' => $bisher + 1];
	}

	/** @return array{offen: list<int>, packs: int, bytes: int, beschaedigt: int, platz: bool, verwerfen: list<string>} */
	private function auswaehlen(int $epoche, bool $eng, ?int $hoechstens): array {
		$aus = ['offen' => [], 'packs' => 0, 'bytes' => 0, 'beschaedigt' => 0, 'platz' => false, 'verwerfen' => []];
		$gut = 0;
		$tot = 0;
		$frage = [];
		foreach ($this->register->nutzung($epoche) as $p) {
			$gut += $p['gut'];
			$weg = $p['alles'] - $p['gut'];
			$tot += $weg;
			if ($weg >= ($eng ? self::AB_ENG : self::AB) * $p['alles']) {
				$frage[$p['id']] = ['gut' => $p['gut'], 'weg' => $weg, 'anteil' => $p['gut'] / $p['alles'], 'klasse' => PackSchreiber::klasse($p['art'])];
			}
		}
		if ($tot < self::LOHNT) {
			return $aus;
		}
		$grenze = max(self::JE_RUNDE * $gut, self::JE_RUNDE_MINDESTENS);
		if ($hoechstens !== null) {
			$grenze = min($grenze, $hoechstens);
		}
		$gescheiterte = $eng && $this->index->alleBekannt() ? $this->register->gescheiterte($epoche) : [];
		$platz = $this->zugang->ablage()->ziel->platz();
		if ($platz['belegt'] !== null && $platz['gesamt'] !== null) {
			// Neu schreiben kommt vor dem Löschen. Die Hälfte des Freien gehört den nächsten Sicherungen, außer es gelingt schon keine mehr
			$frei = $eng ? $platz['gesamt'] - $platz['belegt'] + array_sum($gescheiterte) : ($platz['gesamt'] - $platz['belegt'] - self::RESERVE) / 2;
			$aus['platz'] = $frei < $grenze;
			$grenze = min($grenze, $frei);
		}
		// Am meisten bringt, was fast leer ist
		uasort($frage, static fn (array $a, array $b): int => $a['anteil'] <=> $b['anteil']);
		$wahl = [];
		$menge = 0;
		foreach ($frage as $id => $p) {
			if ($tot <= ($eng ? self::BIS_ENG : self::BIS) * $gut || (!$eng && $menge + $p['gut'] > $grenze) || count($wahl) >= self::HOECHSTENS_PACKS) {
				break;
			}
			if ($menge + $p['gut'] > $grenze) {
				continue;
			}
			$wahl[$id] = $p['klasse'];
			$menge += $p['gut'];
			$tot -= $p['weg'];
		}
		// Je Klasse und in der Reihenfolge, in der sie entstanden: Was gleich alt ist, wird auch eher gleichzeitig frei
		$ids = array_keys($wahl);
		if (!$eng) {
			usort($ids, static fn (int $a, int $b): int => [$wahl[$a], $a] <=> [$wahl[$b], $b]);
		}
		$aus['offen'] = $ids;
		foreach ($gescheiterte as $name => $groesse) {
			if ($menge <= 0) {
				break;
			}
			$aus['verwerfen'][] = $name;
			$menge -= $groesse;
		}
		return $aus;
	}

	/**
	 * Die genannten Blöcke eines Packs, verschlüsselt wie sie sind, aber jeder einmal geöffnet und geprüft.
	 *
	 * @param non-empty-list<array{0: string, 1: string, 2: int, 3: int}> $bloecke nach Beginn sortiert
	 * @return list<string>
	 * @throws AblageFehler|ZielFehler
	 */
	private function lesen(Ablage $ablage, string $pack, array $bloecke): array {
		$aus = [];
		$stuecke = [];
		$bis = 0;
		foreach ($bloecke as $b) {
			if ($stuecke === [] || $b[2] - $bis > self::LUECKE) {
				$stuecke[] = [];
				$bis = 0;
			}
			$stuecke[count($stuecke) - 1][] = $b;
			$bis = max($bis, $b[2] + $b[3]);
		}
		foreach ($stuecke as $s) {
			$ab = $s[0][2];
			$bis = $ab;
			foreach ($s as $b) {
				$bis = max($bis, $b[2] + $b[3]);
			}
			try {
				$daten = $ablage->ziel->lesenTeil(Namen::pack($pack), $ab, $bis - $ab);
			} catch (ZielFehler $e) {
				throw $e->getMessage() === ZielFehler::FEHLT ? new AblageFehler(AblageFehler::BLOCK_FEHLT, Namen::pack($pack), $e) : $e;
			}
			foreach ($s as $b) {
				$teil = substr($daten, $b[2] - $ab, $b[3]);
				$ablage->krypto->entschluesseln($b[0], $b[1], $teil);
				$aus[] = $teil;
			}
		}
		return $aus;
	}
}
