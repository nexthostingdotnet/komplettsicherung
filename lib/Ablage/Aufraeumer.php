<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Stoppuhr;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Alte Stände nach den Regeln löschen und danach, höchstens einmal je Woche, Packs aussortieren, die keiner mehr braucht (Plan 4):
 * alle Stände durchgehen → in die reifen Packs noch einmal hineinsehen (Gegenprobe) → fast leere Packs umpacken (Umpacker) → ungebrauchte Packs vormerken → frühestens 7 Tage später, nach einem weiteren vollständigen Durchgang,
 * neuen Index ohne sie schreiben → alten Index löschen → Packs löschen, jeden erst nach einem letzten Blick, auf mehrere Tage verteilt: Viele Speicher heben Gelöschtes
 * noch eine Weile auf, und auch das braucht Platz.
 *
 * Ist ein Stand oder ein Verzeichnis nicht lesbar oder ein Stand verschwunden, wird bis zu einer Frist nichts vorgemerkt und kein Pack gelöscht:
 * Was darunter liegt, wäre sonst verloren, obwohl es sich vielleicht noch retten lässt (Unerreichbar).
 *
 * Ist ein Schaden gemeldet, wird nichts gelöscht, bis die nächste Sicherung alles neu gelesen und ersetzt hat, was sich ersetzen lässt. Was dann
 * noch fehlt, liegt auch in keinem vorgemerkten Pack mehr, und es darf weitergehen: Sonst wüchse die Ablage, solange ein beschädigter Stand bleibt.
 * Ist das Ziel voll, wartet das Löschen reifer Packs nur, bis der Schaden zugeordnet ist.
 *
 * Lehnt das Ziel ein Löschen ab (ZielFehler::VOLL, sein Papierkorb ist voll), darf der Aufrufer hier abbrechen. Alles Gelöschte ist
 * dann einzeln verbucht, der Rest bleibt vorgemerkt, und der nächste Lauf macht an derselben Stelle weiter.
 */
class Aufraeumer {
	public const FRIST = 604800;
	/**
	 * Bleibt das Ziel voll, gilt für umgepackte Packs diese: Was aus ihnen gebraucht wird, liegt ganz im neuen, und der ist bis zum Löschen zweimal gelesen.
	 * Am vollen Ziel bringt jedes Umpacken nur wenig Platz für das nächste. Mit einer Woche dazwischen wüchse das Fehlende schneller als er
	 */
	private const FRIST_UMGEPACKT = 72000;
	private const ABSTAND = 604800;
	/** In so vielen Portionen wird gelöscht, eine am Tag; bis zum nächsten Durchgang ist alles weg */
	private const PORTIONEN = 6;
	private const PORTION_MINDESTENS = 67108864;
	private const PORTION_ABSTAND = 72000;
	/** So lange wird am Stück gelöscht, bevor der Aufrufer nachsieht, ob die Ablage noch uns gehört */
	private const STUECK = 60.0;
	/** Nicht jedes Ziel nennt seine Größe. War es voll, wird so lange nicht umgepackt, denn das braucht erst einmal mehr Platz */
	private const NACH_VOLL = 2592000;
	/** Ab diesem Füllstand des Ziels wird alles auf einmal gelöscht */
	private const KNAPP = 0.9;

	public function __construct(
		private AblageZugang $zugang,
		private Staende $staende,
		private Verweisgang $verweise,
		private Blockregister $register,
		private Index $index,
		private Gegenprobe $gegenprobe,
		private Umpacker $umpacker,
		private Pruefung $pruefung,
		private Unerreichbar $unerreichbar,
		private Konfig $konfig,
		private Laufablage $laeufe,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Ein überschaubares Stück Arbeit. Der Stand gehört zwischen den Aufrufen gesichert; jedes Stück darf wiederholt werden.
	 *
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf; ['eng' => true], wenn am Ziel kein Platz mehr ist: Dann geht alles Überflüssige sofort seinen Weg, und alles Reife wird auf einmal gelöscht. Dazu 'gescheitert' = die Sicherung hat danach schon noch einmal nicht gepasst, 'luft' = anderswo ist schon etwas frei geworden
	 * @return array{fertig: bool, stand: array<array-key, mixed>} am Ende stehen in stand: geloescht, packs_geloescht, bytes_geloescht, geheilt (Blöcke, die wieder im alten Pack gelten), umpacken (Ergebnis des Umpackers), vorgemerkt, unlesbar, zukunft, blockiert, beschaedigt (Stände, denen etwas fehlt)
	 * @throws ZielFehler
	 */
	public function schritt(array $stand, Zeitbudget $budget): array {
		$jetzt = $this->zeit->getTime();
		$schritt = Zeile::str($stand, 'schritt');
		if (in_array($schritt, ['verweise', 'gegenprobe', 'umpacken', 'vormerken'], true) && !$this->epocheGilt($stand)) {
			// Seit dem Markieren ist ein Schaden gemeldet oder das Verzeichnis neu aufgebaut worden. Was als gebraucht gilt, stimmt dann nicht mehr
			return ['fertig' => false, 'stand' => $this->durchgang($stand)];
		}
		if ($schritt === '' && ($this->pruefung->nichtAllesNachgelesen() || ((Zeile::bool($stand, 'eng') || $this->konfig->merker('alles_lesen') > 0) && !Zeile::bool($stand, 'aufgelistet')))) {
			// Dem Verzeichnis fehlen vielleicht Packs, die am Ziel liegen. Was in ihnen steht, sähe sonst aus wie nicht mehr erreichbar. Nach einer
			// Sicherung ist gerade erst aufgelistet worden, am vollen Ziel vielleicht seit Wochen nicht. Und wer alles
			// lesen muss, liest nur, was er kennt: Fehlt auch der Index, kennt er bis dahin keinen Pack
			$r = $this->pruefung->auflisten(Zeile::feld($stand, 'liste'));
			$stand['liste'] = $r['fertig'] ? [] : $r['stand'];
			$stand['aufgelistet'] = $r['fertig'];
			return ['fertig' => false, 'stand' => $stand];
		}
		if ($schritt === '' && $this->konfig->merker('alles_lesen') > 0) {
			// Was der Vorgänger über Schäden wusste, war nicht zu erfahren. Bevor hier jemand etwas löscht, einmal alles lesen
			$r = $this->pruefung->lesen(Zeile::feld($stand, 'lesen'), true);
			$stand['lesen'] = $r['fertig'] ? [] : $r['stand'];
			return ['fertig' => false, 'stand' => $stand];
		}
		switch ($schritt) {
			case '':
				if ($this->konfig->nurAnhaengen()) {
					if (!$this->konfig->schadenOffen() && $this->konfig->merker('stand_ungeprueft') === 0 && abs($jetzt - $this->konfig->merker('gc_zuletzt')) < self::ABSTAND && !$this->nachsehen($this->staende->liste())) {
						return ['fertig' => true, 'stand' => $stand];
					}
					// Nur nachsehen, welchen Ständen etwas fehlt
					$stand = $this->durchgang(['nur_nachsehen' => true]);
					break;
				}
				// Vor den Regeln: Für sie zählt, wessen Frist um ist
				$this->unerreichbar->pauseAnrechnen();
				// Alle, auch die eines Vorgängers: In eine Ablage schreibt nur ihr Besitzer, sonst räumte sie keiner mehr auf
				$alle = $this->staende->liste();
				$a = Aufbewahrung::auswaehlen($alle, $this->konfig->aufbewahren(), $this->konfig->zeitzone(), $this->konfig->aufgegebeneStaende($jetzt));
				// Solange nicht feststeht, welche Stände ein Schaden trifft, könnte der letzte heile darunter sein. Und gibt es kaum heile, geht auch von den
				// beschädigten keiner weg, egal ob nach den Regeln oder für Platz: Als beschädigt gilt ein Stand schon, wenn an seinem Pack irgendwo etwas
				// nicht stimmt. Vielleicht ist er doch lesbar, und ob je wieder eine Sicherung gelingt, steht nicht fest. Ein Stand, der eben erst wieder
				// aufgetaucht ist, zählt noch nicht als heil: Was er braucht, kann längst weg sein. Und wer die Ablage eben erst kennenlernt, weiß von keinem
				// Stand, ob er heil ist, solange er nicht alle durchgegangen ist
				$bleiben = $this->konfig->schadenOffen() || $this->konfig->merker('stand_ungeprueft') === 1 || $a['heil'] < Aufbewahrung::MINDESTENS
					|| in_array(true, array_column($alle, 'ungeklaert'), true) || $this->unerreichbar->unerwartet(array_column($alle, 'id'));
				$this->konfig->merken('wenig_heile', $a['heil'] < Aufbewahrung::MINDESTENS ? 1 : 0);
				$stand = ['schritt' => 'staende', 'loeschen' => $bleiben ? [] : $a['loeschen'], 'geloescht' => 0, 'packs_geloescht' => 0, 'vorgemerkt' => 0,
					'unlesbar' => $a['unlesbar'], 'zukunft' => $a['zukunft'], 'blockiert' => false, 'beschaedigt' => [], 'eng' => Zeile::bool($stand, 'eng'), 'gescheitert' => Zeile::bool($stand, 'gescheitert'), 'luft' => Zeile::bool($stand, 'luft'),
					'frei' => Zeile::intOderNull($stand, 'frei'),
					'brauchbar' => array_values(array_diff(array_column(array_filter($alle, static fn (array $s): bool => $s['lesbar'] && !$s['zukunft']), 'id'), $bleiben ? [] : $a['loeschen'])),
					'nachsehen' => $this->nachsehen($alle)];
				break;

			case 'staende':
				foreach (Zeile::texte($stand, 'loeschen') as $id) {
					// Vorher verbuchen: Bricht es dazwischen ab, gälte ein gelöschter Stand sonst für immer als verschwunden und hielte alles Weitere auf
					$this->laeufe->standWeg([$id]);
					$this->konfig->fremdeStaendeMerken(array_values(array_diff($this->konfig->fremdeStaende(), [$id])));
					try {
						$this->staende->loeschen($id);
					} catch (ZielFehler $e) {
						// Der Papierkorb des Ziels ist voll, das Löschen verboten oder der Speicher gesperrt: Liegt er noch dort, ist er keiner, der eben erst
						// wieder aufgetaucht ist
						if (!$e->voruebergehend() || $this->zugang->ablage()->ziel->groesse(Namen::STAENDE . '/' . $id) !== null) {
							$this->laeufe->standDa([$id]);
							$this->konfig->fremdeStaendeMerken([...$this->laeufe->fremdeStaende([$id]), ...$this->konfig->fremdeStaende()]);
						}
						throw $e;
					}
					$stand['geloescht'] = Zeile::int($stand, 'geloescht') + 1;
					if (!$this->konfig->schadenOffen() && in_array($id, $this->konfig->beschaedigteStaende(), true)) {
						// Sonst stünde er bis zum nächsten Durchgang noch als beschädigt in der Übersicht
						$this->konfig->beschaedigteStaendeMerken(array_values(array_diff($this->konfig->beschaedigteStaende(), [$id])));
					}
				}
				$stand['loeschen'] = [];
				if ($this->konfig->merker('gc_rest') === 1
					&& (!$this->loeschenErlaubt() || Zeile::bool($stand, 'nachsehen') || array_diff($this->laeufe->fremdeStaende($this->staende->namen()), $this->konfig->fremdeStaende()) !== []
						|| $this->verweise->wiederLesbar($this->unerreichbar->bloecke()))) {
					// Solange der alte Index noch dort lag, kann der neue Stand einer anderen Nextcloud darin genannte Packs wieder brauchen. Und nach
					// einem Schaden liegt in ihnen vielleicht die letzte heile Kopie. Dasselbe gilt für einen Stand oder ein Verzeichnis, das wieder aufgetaucht ist
					$this->vonVorn();
				}
				if ($this->konfig->merker('gc_rest') === 1) {
					// Beim letzten Mal ging das Löschen nicht zu Ende. Der neue Index steht schon am Ziel, es fehlt nur der Rest
					$stand['schritt'] = 'alter_index';
					break;
				}
				// Fehlt der Platz, beginnt für alles Überflüssige sofort die Frist
				if (!Zeile::bool($stand, 'eng') && !Zeile::bool($stand, 'nachsehen') && !$this->faellig($jetzt)) {
					return ['fertig' => true, 'stand' => $stand];
				}
				$stand = $this->durchgang($stand);
				break;

			case 'verweise':
				$offen = Zeile::texte($stand, 'offen');
				$id = array_shift($offen);
				if ($id === null) {
					$this->konfig->beschaedigteStaendeMerken(Zeile::texte($stand, 'beschaedigt'));
					$this->konfig->merken('stand_ungeprueft', 0);
					$this->unerreichbar->merken(Zeile::feld($stand, 'unerreichbar'));
					// Ab jetzt werden sie erwartet. Vorher nicht: Bräche der Durchgang ab, hielte der nächste Lauf einen wiedergekommenen für geprüft
					$da = Zeile::texte($stand, 'da');
					$this->laeufe->standDa($da);
					$this->konfig->fremdeStaendeMerken([...$this->laeufe->fremdeStaende($da), ...array_values(array_diff($this->konfig->fremdeStaende(), $da))]);
					$stand['blockiert'] = $this->unerreichbar->gesperrt(Zeile::feld($stand, 'unerreichbar'));
					if (Zeile::bool($stand, 'nur_nachsehen')) {
						$this->konfig->merken('gc_zuletzt', $jetzt);
						return ['fertig' => true, 'stand' => $stand];
					}
					$this->konfig->merken('wenig_heile', count(array_diff(Zeile::texte($stand, 'brauchbar'), Zeile::texte($stand, 'beschaedigt'))) < Aufbewahrung::MINDESTENS ? 1 : 0);
					$stand['schritt'] = 'gegenprobe';
					// Danach gelöscht wird nur, was hier schon reif war und angesehen wurde
					$stand['reif_vor'] = $jetzt - self::FRIST;
					$stand['nach'] = 0;
					break;
				}
				try {
					$r = $this->verweise->markieren($this->staende->lesen($id), Zeile::int($stand, 'epoche'), $budget);
				} catch (AblageFehler $e) {
					$r = ['fertig' => true, 'fehlend' => 1, 'unlesbar' => [Unerreichbar::STAND . $id], 'fremd' => !in_array($e->getMessage(), [AblageFehler::BLOCK_FEHLT, AblageFehler::BESCHAEDIGT], true)];
				}
				if ($r['fehlend'] > 0) {
					$stand['beschaedigt'] = array_values(array_unique([...Zeile::texte($stand, 'beschaedigt'), $id]));
				}
				if ($r['fertig']) {
					$stand['offen'] = $offen;
					$stand['unerreichbar'] = $this->unerreichbar->dazu(Zeile::feld($stand, 'unerreichbar'), $id, $r['unlesbar'], $r['fremd']);
				}
				break;

			case 'gegenprobe':
				$stand = $this->gegenproben($stand, $budget);
				break;

			case 'umpacken':
				$u = $this->umpacker->schritt(Zeile::feld($stand, 'umpacken'), Zeile::int($stand, 'epoche'), Zeile::bool($stand, 'eng'), Zeile::intOderNull($stand, 'frei'));
				$stand['umpacken'] = $u['stand'];
				if ($u['fertig']) {
					if (Zeile::int($u['stand'], 'packs') > 0) {
						$this->konfig->merken('umpacken_zuletzt', $jetzt);
					}
					$stand['schritt'] = 'vormerken';
				}
				break;

			case 'vormerken':
				$this->konfig->merken('gc_zuletzt', $jetzt);
				if (Zeile::bool($stand, 'eng') && !$this->konfig->schadenOffen() && Zeile::texte($stand, 'beschaedigt') === []) {
					$this->geleerteVormerken($jetzt);
				}
				if (!Zeile::bool($stand, 'blockiert')) {
					// Am vollen Ziel gelingt die volle Sicherung nicht, auf die das Löschen nach einem Schaden sonst wartet. Hier darf es trotzdem weitergehen:
					// Welche Stände es trifft, steht seit eben fest, und was ihnen fehlte, ist aus den vorgemerkten Packs schon zurückgeholt
					$darf = $this->loeschenErlaubt() || (Zeile::bool($stand, 'eng') && !$this->konfig->schadenOffen());
					$this->konfig->merken('gc_ab', Zeile::int($stand, 'epoche'));
					$v = $this->register->vormerken(Zeile::int($stand, 'epoche'), $jetzt, $darf ? Zeile::int($stand, 'reif_vor') : 0, $darf ? $this->schnell($stand) : [0, 0]);
					$stand['vorgemerkt'] = $v['neu'];
					$this->index->vormerkungenSchreiben($jetzt);
				} elseif ($this->register->zuRetten(Zeile::int($stand, 'epoche')) || $this->konfig->merker('vormerkungen_alt') === 1) {
					// Neu vorgemerkt wird nichts, aber was wieder gebraucht wird, etwa nach dem Zurücknehmen des Umpackens, steht nicht länger zum Löschen an
					$this->konfig->merken('vormerkungen_alt', 1);
					$this->register->retten(Zeile::int($stand, 'epoche'));
					$this->index->vormerkungenSchreiben($jetzt);
				}
				$stand['schritt'] = $this->register->zuLoeschen() !== [] || $this->index->zuViele() ? 'index' : 'ende';
				break;

			case 'index':
				try {
					$i = $this->index->neuSchreiben(Zeile::feld($stand, 'index'));
					$stand['index'] = $i['stand'];
					if ($i['fertig']) {
						$this->portionieren();
						$this->konfig->merken('gc_rest', 1);
						$stand['schritt'] = 'alter_index';
					}
				} catch (ZielFehler $e) {
					if ($e->getMessage() !== ZielFehler::VOLL || Zeile::bool($stand, 'vor_index') || $this->register->zuLoeschen() === []) {
						throw $e;
					}
					// Nicht einmal der neue Index passt noch hin: Dann zuerst löschen. Baut inzwischen jemand das Verzeichnis aus dem alten Index auf,
					// nennt der die gelöschten Packs noch; die Liste der Vormerkungen sagt ihm, dass sie keiner vermisst
					$stand['vor_index'] = true;
					$stand['schritt'] = 'packs';
					// Bricht es vor dem neuen Index ab, holt ihn das nächste Aufräumen nach
					$this->index->veraltet();
				}
				break;

			case 'alter_index':
				$this->index->alteLoeschen();
				$stand['schritt'] = 'packs';
				break;

			case 'packs':
				$packs = $this->register->zuLoeschen();
				if ($packs === []) {
					$nachholen = Zeile::bool($stand, 'vor_index') && $this->konfig->merker('gc_rest') === 0;
					$this->konfig->merken('gc_rest', 0);
					$stand['schritt'] = $nachholen ? 'index' : 'ende';
					break;
				}
				$menge = Zeile::bool($stand, 'eng') || Zeile::bool($stand, 'vor_index') ? 0 : $this->konfig->merker('gc_menge');
				if ($menge > 0 && !isset($stand['bytes_geloescht'])) {
					if (abs($jetzt - $this->konfig->merker('gc_portion')) < self::PORTION_ABSTAND) {
						// Die heutige Portion ist schon weg
						$stand['schritt'] = 'ende';
						break;
					}
					$this->konfig->merken('gc_portion', $jetzt);
				}
				$seit = new Stoppuhr();
				foreach ($packs as $p => $groesse) {
					if (!$this->gegenprobe->darfWeg($p, $groesse, $this->konfig->merker('gc_ab'), $this->konfig->beschaedigteStaende() !== [])) {
						// Ab hier entscheidet ein neuer Durchgang, und der holt aus ihm zurück, was anderswo nicht mehr heil ist
						$this->vonVorn();
						$stand['schritt'] = 'ende';
						break;
					}
					if ($seit->vergangen() > self::STUECK) {
						// Das Lesen hat gedauert: Erst nachsehen lassen, wem die Ablage gehört. Beim zweiten Mal geht es schnell
						break;
					}
					$this->zugang->ablage()->ziel->loeschen(Namen::pack($p));
					$this->register->packVergessen($p);
					$stand['packs_geloescht'] = Zeile::int($stand, 'packs_geloescht') + 1;
					$stand['bytes_geloescht'] = Zeile::int($stand, 'bytes_geloescht') + $groesse;
					if ($menge > 0 && $stand['bytes_geloescht'] >= $menge && $this->register->zuLoeschen() !== []) {
						$stand['schritt'] = 'ende';
						break;
					}
					if ($budget->abgelaufen() || $seit->vergangen() > self::STUECK) {
						break;
					}
				}
				break;

			default:
				if (Zeile::bool($stand, 'eng') && !isset($stand['epoche']) && $this->register->umgepacktesDa($this->konfig->merker('platz_voll'))) {
					// Bis hier ging es nur um den Rest vom letzten Mal. Platz bringt auch, das Umpacken zurückzunehmen
					$stand = $this->durchgang($stand);
					break;
				}
				return ['fertig' => true, 'stand' => $stand];
		}
		return ['fertig' => false, 'stand' => $stand];
	}

	/**
	 * Alle Stände von vorn durchgehen, mit neuer Epoche. Was schon gezählt ist, bleibt im Stand.
	 *
	 * @param array<array-key, mixed> $stand
	 * @return array<array-key, mixed>
	 */
	private function durchgang(array $stand): array {
		// Rest eines abgebrochenen Durchgangs: Die Vormerkung bleibt, entschieden wird neu
		$this->register->loeschenZuruecknehmen();
		$stand['epoche'] = $this->konfig->neueEpoche();
		$offen = $this->staende->namen();
		$this->unerreichbar->pauseAnrechnen();
		$vermisst = $this->unerreichbar->vermisste();
		$stand['da'] = $offen;
		// Auch wen die Auflistung verschweigt: Er braucht seine Packs
		$stand['offen'] = [...$offen, ...$vermisst['da']];
		$stand['unerreichbar'] = [];
		foreach ($vermisst['weg'] as $id) {
			$stand['unerreichbar'] = $this->unerreichbar->dazu($stand['unerreichbar'], $id, [Unerreichbar::WEG . $id]);
		}
		$stand['beschaedigt'] = [];
		$stand['schritt'] = 'verweise';
		if (isset($stand['umpacken'])) {
			$stand['umpacken'] = ['offen' => []] + Zeile::feld($stand, 'umpacken');
		}
		return $stand;
	}

	/** @param list<array{id: string, lesbar: bool, ...}> $staende aus Staende::liste() */
	private function nachsehen(array $staende): bool {
		return $this->unerreichbar->faellig(array_column($staende, 'id'), array_column(array_filter($staende, static fn (array $s): bool => !$s['lesbar']), 'id'));
	}

	/** @param array<array-key, mixed> $stand */
	private function epocheGilt(array $stand): bool {
		// Was dieser Prozess früher gelesen hat, gilt nicht: Geändert haben kann sie ein anderer
		$this->konfig->auffrischen();
		return $this->konfig->epoche() === Zeile::int($stand, 'epoche');
	}

	/** Erst wenn feststeht, wen ein Schaden trifft, und die nächste Sicherung ersetzt hat, was sich ersetzen lässt */
	private function loeschenErlaubt(): bool {
		return !$this->konfig->schadenOffen() && $this->konfig->merker('voll_noetig') === 0;
	}

	/**
	 * Vor dem Löschen in die reifen Packs hineinsehen, nach einem Schaden in alle vorgemerkten und in alle, in denen nach dem Verzeichnis nichts mehr
	 * gilt. Ist der Schaden neu, einmal in alle: Kam ein verlorener Pack wieder, liegt darin manches, was das Verzeichnis inzwischen anderswo führt. Kommt dabei etwas zurück, geht alles noch einmal von vorn: Unter einem wiedergefundenen Verzeichnis kann mehr liegen, das gebraucht wird.
	 *
	 * @param array<array-key, mixed> $stand
	 * @return array<array-key, mixed>
	 */
	private function gegenproben(array $stand, Zeitbudget $budget): array {
		$schaden = Zeile::texte($stand, 'beschaedigt') !== [];
		$eng = Zeile::bool($stand, 'eng');
		$suchen = $schaden && $this->konfig->merker('suchen') === 1;
		$seit = new Stoppuhr();
		do {
			$p = $this->register->vorgemerkterNach(Zeile::int($stand, 'nach'), $schaden || $eng ? null : Zeile::int($stand, 'reif_vor'), $schaden, $suchen);
			if ($p === null) {
				if (Zeile::int($stand, 'zurueck') > 0) {
					// Erst in den Index: Die alte Zeile dieser Packs nennt nicht mehr alles
					if ($this->index->schreibenNeue()) {
						$stand['geheilt'] = Zeile::int($stand, 'geheilt') + Zeile::int($stand, 'zurueck');
						$stand['zurueck'] = 0;
						return $this->durchgang($stand);
					}
					return $stand;
				}
				$this->konfig->merken('suchen', 0);
				// Fehlt der Platz und wird sonst keiner frei, gleich, denn bis er da ist, vergeht die Frist: Vielleicht hält ein großer Pack nur noch ein paar kleine Dateien. Wurde etwas
				// frei, versucht es erst die Sicherung. Reicht es ihr nicht, kommt der Lauf mit „gescheitert“ noch einmal hierher. Geleerte Packs vom Zurücknehmen
				// gehen gleich danach: Starb der Prozess dazwischen, sieht man es nur noch an ihnen
				$jetzt = $this->zeit->getTime();
				$voll = $this->konfig->merker('platz_voll');
				$umpacken = !Zeile::bool($stand, 'blockiert') && $this->loeschenErlaubt() && (!$eng || $this->register->geleerte() === []) && ($eng
					? Zeile::bool($stand, 'gescheitert') || (!Zeile::bool($stand, 'luft') && Zeile::int($stand, 'geheilt') + Zeile::int($stand, 'geloescht') === 0 && !$this->register->reifeDa(Zeile::int($stand, 'reif_vor'), $this->schnell($stand)))
					: abs($jetzt - $this->konfig->merker('umpacken_zuletzt')) >= self::ABSTAND && abs($jetzt - abs($voll)) >= self::NACH_VOLL);
				$stand['schritt'] = $umpacken ? 'umpacken' : 'vormerken';
				return $stand;
			}
			$schnell = $this->schnell($stand);
			$reif = $p['vorgemerkt'] <= Zeile::int($stand, 'reif_vor') || ($p['umgepackt'] && $p['vorgemerkt'] >= $schnell[0] && $p['vorgemerkt'] <= $schnell[1]);
			// Das letzte Umpacken hat den Platz genommen, der jetzt fehlt. Ist die Frist um, macht der alte Pack mehr frei. Was erst am vollen Ziel umgepackt
			// wurde, bleibt so: Sonst käme der Platz nie
			$n = 0;
			if ($eng && $p['umgepackt'] && $p['vorgemerkt'] > 0 && $p['vorgemerkt'] < $this->konfig->merker('platz_voll') && (!$reif || Zeile::bool($stand, 'blockiert'))) {
				// Vorher: Danach steht er am Ziel zu Unrecht in der Liste der Vormerkungen
				$this->konfig->merken('vormerkungen_alt', 1);
				$n = $this->gegenprobe->umpackenZuruecknehmen($p);
			}
			if ($n === 0 && ($schaden || $reif)) {
				$n = $this->gegenprobe->pack($p, Zeile::int($stand, 'epoche'), $schaden);
			}
			$stand['zurueck'] = Zeile::int($stand, 'zurueck') + $n;
			$stand['nach'] = $p['id'];
		} while (!$budget->abgelaufen() && $seit->vergangen() < self::STUECK && $this->epocheGilt($stand));
		return $stand;
	}

	/**
	 * Zwischen diesen Zeitpunkten umgepackt: jetzt schon reif, weil das Ziel seitdem voll ist oder wieder wurde. Nach einem Schaden gilt für alle die lange Frist.
	 *
	 * @param array<array-key, mixed> $stand
	 * @return array{int, int}
	 */
	private function schnell(array $stand): array {
		$voll = $this->konfig->merker('knapp_seit');
		return Zeile::bool($stand, 'eng') && $voll > 0 && $this->loeschenErlaubt() && Zeile::texte($stand, 'beschaedigt') === []
			? [$voll, Zeile::int($stand, 'reif_vor') + self::FRIST - self::FRIST_UMGEPACKT] : [0, 0];
	}

	/** Erst muss am Ziel stehen, dass die alten Packs wieder gelten. Passt nicht einmal das hin, haben die neuen ihre Frist wie alle. */
	private function geleerteVormerken(int $jetzt): void {
		if ($this->register->geleerte() === []) {
			return;
		}
		try {
			while (!$this->index->schreibenNeue());
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return;
		}
		$this->register->geleerteVormerken($jetzt);
	}

	/** Nicht mit dem weitermachen, was vor einer Pause galt: Ein inzwischen geschriebener Stand kann Packs brauchen, die hier schon zum Löschen anstanden. */
	public function vonVorn(): void {
		if ($this->konfig->merker('gc_rest') === 1 || $this->register->zuLoeschen() !== []) {
			$this->register->loeschenZuruecknehmen();
			$this->konfig->merken('gc_rest', 0);
			$this->konfig->merken('gc_zuletzt', 0);
		}
	}

	/** Festlegen, wie viel am Tag gelöscht wird; 0 = alles auf einmal */
	private function portionieren(): void {
		$s = $this->konfig->feld('speicher_stand');
		$knapp = Zeile::int($s, 'gesamt') > 0 && Zeile::int($s, 'belegt') >= self::KNAPP * Zeile::int($s, 'gesamt');
		$this->konfig->merken('gc_menge', $knapp ? 0 : max(self::PORTION_MINDESTENS, intdiv($this->register->mengeZuLoeschen(), self::PORTIONEN) + 1));
		$this->konfig->merken('gc_portion', 0);
	}

	private function faellig(int $jetzt): bool {
		return $this->konfig->schadenOffen() || $this->konfig->merker('stand_ungeprueft') === 1 || $this->register->reifeDa($jetzt - self::FRIST) || $this->index->zuViele()
			|| abs($jetzt - $this->konfig->merker('gc_zuletzt')) >= self::ABSTAND;
	}
}
