<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Ablage\Baumflicker;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\PackSchreiber;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Nachliste;

/**
 * Dateien, die sich beim Lesen verändert haben, bis zu dreimal neu lesen und den Baum an diesen Stellen flicken. Was sich
 * danach immer noch ändert, steht mit dem zuletzt gelesenen Inhalt im Stand und als Hinweis dabei.
 */
class Nachsehen {
	private const RUNDEN = 3;
	private const JE_FLICKEN = 2000;

	public function __construct(
		private Nachliste $liste,
		private Luecken $luecken,
		private Dateileser $dateileser,
		private BaumLeser $leser,
		private PackSchreiber $senke,
	) {
	}

	/**
	 * Eine Datei neu lesen oder einen Schwung Änderungen einflicken.
	 *
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf
	 * @param array<array-key, mixed> $wurzeln Wurzeln aus dem Dateigang (pfad base64, baum); wird fortgeschrieben
	 * @param \Closure(int): bool $weiter wie beim Dateileser
	 * @param bool $behalten Verschwundenes bleibt mit dem alten Inhalt im Baum (er war sauber gelesen); sonst kommt es heraus
	 * @return array{fertig: bool, stand: array<array-key, mixed>, wurzeln: array<array-key, mixed>}
	 */
	public function schritt(int $lauf, array $stand, array $wurzeln, \Closure $weiter, bool $behalten = false): array {
		$runde = max(1, Zeile::int($stand, 'runde'));
		if ($runde <= self::RUNDEN) {
			$n = $this->liste->naechste($lauf, Zeile::int($stand, 'nach'), $runde);
			if ($n === null) {
				return ['fertig' => false, 'stand' => ['runde' => $runde + 1], 'wurzeln' => $wurzeln];
			}
			$fortschritt = Zeile::feld($stand, 'datei');
			$w = Zeile::feld($wurzeln, $n['wurzel']);
			$pfad = (string)base64_decode(Zeile::str($w, 'pfad'), true) . '/' . $n['pfad'];
			$r = $this->dateileser->lesen($pfad, basename('/' . $n['pfad']), $this->senke, $fortschritt, $weiter);
			if ($r['ergebnis'] === 'pause') {
				return ['fertig' => false, 'stand' => ['runde' => $runde, 'nach' => Zeile::int($stand, 'nach'), 'datei' => $fortschritt], 'wurzeln' => $wurzeln];
			}
			if ($r['ergebnis'] === 'weg') {
				$this->liste->ergebnis($n['id'], Nachliste::WEG, null);
				$this->luecken->merken($lauf, Luecken::DATEI_WEG, $n['wurzel'] . '/' . $n['pfad']);
			} elseif ($r['eintrag'] !== null) {
				if ($r['stabil']) {
					$this->liste->gelesen($n['id'], $runde, $r['eintrag']);
				} else {
					$this->liste->ergebnis($n['id'], Nachliste::OFFEN, $r['eintrag']);
					if ($runde === self::RUNDEN) {
						$this->luecken->merken($lauf, Luecken::DATEI_UNRUHIG, $n['wurzel'] . '/' . $n['pfad']);
					}
				}
			} else {
				// Beim ersten Mal lesbar, jetzt nicht mehr: Woher der erste Inhalt kam, ist ungewiss, er bleibt nicht im Stand
				$this->liste->ergebnis($n['id'], Nachliste::WEG, null);
				$this->luecken->merken($lauf, $r['ergebnis'] === 'zu_gross' ? Luecken::DATEI_ZU_GROSS : Luecken::DATEI_UNLESBAR, $n['wurzel'] . '/' . $n['pfad']);
			}
			return ['fertig' => false, 'stand' => ['runde' => $runde, 'nach' => $n['id']], 'wurzeln' => $wurzeln];
		}

		$teil = $this->liste->ergebnisse($lauf, Zeile::int($stand, 'nach'), self::JE_FLICKEN);
		if ($teil === []) {
			return ['fertig' => true, 'stand' => [], 'wurzeln' => $wurzeln];
		}
		// Die Verzeichnisse aus dem Dateigang müssen lesbar am Ziel liegen
		$this->senke->alleAbschliessen();
		$flicker = new Baumflicker($this->leser, $this->senke);
		$nach = 0;
		/** @var array<string, array<array-key, mixed>> $je */
		$je = [];
		foreach ($teil as $t) {
			$nach = $t['id'];
			if ($t['zustand'] === Nachliste::WEG ? $behalten : $t['eintrag'] === null) {
				continue;
			}
			$je[$t['wurzel']] = self::einordnen($je[$t['wurzel']] ?? [], explode('/', $t['pfad']), $t['zustand'] === Nachliste::WEG ? null : $t['eintrag']);
		}
		foreach ($je as $k => $aenderungen) {
			$w = Zeile::feld($wurzeln, $k);
			$wurzeln[$k] = $flicker->flicken(Zeile::str($w, 'baum'), $aenderungen) + $w;
		}
		$this->senke->alleAbschliessen();
		return ['fertig' => false, 'stand' => ['runde' => $runde, 'nach' => $nach], 'wurzeln' => $wurzeln];
	}

	/**
	 * @param array<array-key, mixed> $ebene
	 * @param list<string> $teile
	 * @return array<array-key, mixed>
	 */
	private static function einordnen(array $ebene, array $teile, ?array $eintrag): array {
		$name = array_shift($teile) ?? '';
		$ebene[$name] = $teile === [] ? ['neu' => $eintrag] : ['kinder' => self::einordnen(Zeile::feld(Zeile::feld($ebene, $name), 'kinder'), $teile, $eintrag)];
		return $ebene;
	}
}
