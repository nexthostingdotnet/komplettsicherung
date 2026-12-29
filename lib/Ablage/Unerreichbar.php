<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Ist ein Verzeichnis nicht lesbar oder ein Stand verschwunden, weiß niemand mehr, welche Daten darunter liegen. Vielleicht kommt es zurück, aus der
 * nächsten vollen Sicherung, aus einem vorgemerkten Pack oder weil der Admin es aus dem Papierkorb des Speichers holt. So lange wird nichts
 * vorgemerkt und kein Pack gelöscht. Für immer geht das nicht: Ein voller Speicher nähme dann nie wieder eine Sicherung an.
 *
 * Deshalb gilt für jede solche Stelle eine Frist ab dem ersten Melden. Danach schützt sie nichts mehr, und was über keinen Weg mehr erreichbar
 * ist, darf weg. Eine Stelle, die später dazukommt, hat ihre eigene Frist, auch im selben Stand. War eine Stelle zwischendurch wieder lesbar, beginnt
 * die Frist beim nächsten Mal neu.
 *
 * Kommt das Fehlende erst nach der Frist wieder, gilt der Stand trotzdem als beschädigt, bis ein Durchgang alles darunter gefunden hat.
 */
class Unerreichbar {
	/** Papierkorb und alte Fassungen halten bei den meisten Speichern 7 Tage und mehr */
	public const FRIST = 1209600;
	/** Mehr Stellen werden nicht einzeln gemerkt */
	public const HOECHSTENS = 20000;
	/** Art der Stelle, vorn in ihrem Schlüssel: ein Block, ein Stand, der dort liegt und nicht lesbar ist, ein verschwundener Stand */
	public const BLOCK = 'b';
	public const STAND = 's';
	public const WEG = 'w';
	private const VIELE = 'viele';
	/** Durchgegangen wird mindestens einmal je Woche. Liegt es länger zurück, kam der Server nicht an den Speicher, oder er war aus */
	private const PAUSE = 777600;
	/** So viel davon zählt doch, wenn auch die Pause davor schon so lang war: Dann wird hier nur selten gesichert, und die Frist endete sonst nie */
	private const ANTEIL = 604800;
	/** Kürzer ist es nur derselbe Durchgang, der noch einmal ansetzt */
	private const SELBER = 43200;
	/** Zu diesem Zeitpunkt endet eine Frist, die nicht endet */
	private const NIE = 253402300799;

	public function __construct(
		private AblageZugang $zugang,
		private Staende $staende,
		private Laufablage $laeufe,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Stände, die es geben müsste, die aber in der Auflistung fehlen. Eine lückenhafte Auflistung ist kein Beweis, deshalb wird jeder einzeln nachgefragt.
	 *
	 * @return array{da: list<string>, weg: list<string>} da = liegt doch dort und ist zu lesen wie jeder andere
	 * @throws ZielFehler
	 */
	public function vermisste(): array {
		$aus = ['da' => [], 'weg' => []];
		foreach (array_unique(array_diff([...$this->laeufe->bekannteStaende(), ...$this->konfig->fremdeStaende()], $this->staende->namen())) as $id) {
			$aus[$this->zugang->ablage()->ziel->groesse(Namen::STAENDE . '/' . $id) === null ? 'weg' : 'da'][] = $id;
		}
		return $aus;
	}

	/**
	 * Vor einem Durchgang: Solange der Speicher gesperrt oder der Server aus war, konnte auch der Admin nichts zurückholen. Diese Zeit zählt bei keiner
	 * Frist mit, die beim letzten Durchgang noch lief. Folgt eine lange Pause auf die andere, zählt von jeder weiteren eine Woche: Dann haben mehrere
	 * Durchgänge über mehr als 14 Tage denselben Ausfall gesehen, bevor die Frist um ist.
	 */
	public function pauseAnrechnen(): void {
		$alt = $this->konfig->feld('unerreichbar');
		$zeit = Zeile::int($alt, 'zeit');
		$jetzt = $this->zeit->getTime();
		$pause = $jetzt - $zeit;
		if ($zeit === 0 || $pause <= self::PAUSE) {
			return;
		}
		$pause -= isset($alt['lange']) ? self::ANTEIL : 0;
		$alt['lange'] = true;
		$weiter = static fn (mixed $seit): mixed => is_int($seit) && $seit > 0 && $seit <= $zeit && $seit + self::FRIST > $zeit ? $seit + $pause : $seit;
		$alt['stellen'] = array_map($weiter, Zeile::feld($alt, 'stellen'));
		$alt['frei'] = array_map($weiter, Zeile::feld($alt, 'frei'));
		$alt['staende'] = array_map(static fn (mixed $bis): mixed => is_int($bis) && $bis > $zeit && $bis !== self::NIE ? $bis + $pause : $bis, Zeile::feld($alt, 'staende'));
		$alt['zeit'] = $jetzt;
		$this->konfig->feldMerken('unerreichbar', $alt);
	}

	/**
	 * Beim Durchgehen aller Stände: Diesem Stand fehlen diese Stellen.
	 *
	 * @param array<array-key, mixed> $bisher leer beim ersten Stand
	 * @param list<string> $stellen aus Verweisgang, oder Art und ID des Stands
	 * @param bool $fremd true = nichts ist kaputt, nur diese Fassung der App ist zu alt. Das hält ohne Frist
	 * @return array<array-key, mixed> für gesperrt() und merken()
	 */
	public function dazu(array $bisher, string $stand, array $stellen, bool $fremd = false): array {
		if ($stellen === []) {
			return $bisher;
		}
		$jetzt = $this->zeit->getTime();
		$alt = $this->konfig->feld('unerreichbar');
		$bekannt = Zeile::feld($alt, 'stellen');
		$frei = Zeile::int(Zeile::feld($alt, 'frei'), $stand);
		$frei = $frei <= $jetzt ? $frei : 0;
		$alle = Zeile::feld($bisher, 'stellen');
		$seit = 0;
		foreach ($stellen as $s) {
			if (!isset($alle[$s]) && count($alle) >= self::HOECHSTENS) {
				$s = self::VIELE;
			}
			if (!isset($alle[$s])) {
				$wann = Zeile::int($bekannt, $s);
				// In der Zukunft: Damals ging die Uhr falsch
				$alle[$s] = $wann > 0 && $wann <= $jetzt ? $wann : $jetzt;
			}
			$wann = Zeile::int($alle, $s);
			if ($wann > $frei) {
				$seit = max($seit, $wann);
			}
		}
		$bis = $fremd ? self::NIE : ($seit > 0 ? $seit + self::FRIST : 0);
		return ['stellen' => $alle, 'staende' => [$stand => $bis] + Zeile::feld($bisher, 'staende')];
	}

	/** @param array<array-key, mixed> $stand aus dazu(), nach einem vollständigen Durchgang */
	public function gesperrt(array $stand): bool {
		$staende = Zeile::feld($stand, 'staende');
		return $staende !== [] && max($staende) > $this->zeit->getTime();
	}

	/**
	 * Stände, wegen denen nach dem letzten Durchgang nichts gelöscht wird, und bis wann. Ohne die, für die diese Fassung der App zu alt ist
	 *
	 * @psalm-api occ
	 * @return array<string, int>
	 */
	public function gesperrte(): array {
		$aus = [];
		/** @var mixed $bis */
		foreach (Zeile::feld($this->konfig->feld('unerreichbar'), 'staende') as $id => $bis) {
			if (is_int($bis) && $bis > $this->zeit->getTime() && $bis !== self::NIE) {
				$aus[(string)$id] = $bis;
			}
		}
		return $aus;
	}

	/** @param array<array-key, mixed> $stand aus dazu(), nach einem vollständigen Durchgang */
	public function merken(array $stand): void {
		$staende = Zeile::feld($stand, 'staende');
		$alt = $this->konfig->feld('unerreichbar');
		$frei = array_intersect_key(Zeile::feld($alt, 'frei'), $staende);
		$jetzt = $this->zeit->getTime();
		// War die Pause vor diesem Durchgang lang, steht pauseAnrechnen() eben erst in zeit. Sonst folgt keine lange mehr auf die andere. Entschieden wird
		// das nur hier: Eine Sicherung ohne Durchgang dazwischen sagt nichts darüber, und wer alle fünf Tage sichert, geht nur alle zehn alles durch
		$lange = $jetzt - Zeile::int($alt, 'zeit') <= self::SELBER ? array_intersect_key($alt, ['lange' => true]) : [];
		$this->konfig->feldMerken('unerreichbar', $staende === [] ? [] : ['zeit' => $jetzt, 'stellen' => Zeile::feld($stand, 'stellen'), 'staende' => $staende, 'frei' => $frei] + $lange);
	}

	/**
	 * Liegt dort ein Stand, von dem hier niemand (mehr) weiß?
	 *
	 * @param list<string> $da Stände, die dort liegen
	 */
	public function unerwartet(array $da): bool {
		return array_diff($da, $this->laeufe->bekannteStaende(), $this->konfig->fremdeStaende()) !== [];
	}

	/** @return list<string> Anfänge der Blöcke, die beim letzten Durchgang nicht lesbar waren, für Verweisgang::wiederLesbar() */
	public function bloecke(): array {
		$aus = [];
		foreach (array_keys(Zeile::feld($this->konfig->feld('unerreichbar'), 'stellen')) as $s) {
			if ((string)$s !== self::VIELE && ((string)$s)[0] === self::BLOCK) {
				$aus[] = substr((string)$s, 1);
			}
		}
		return $aus;
	}

	/**
	 * Hat sich seit dem letzten Durchgang etwas geändert, das nicht warten soll? Eine Frist ist um, ein Stand ist neu verschwunden oder unlesbar, oder er
	 * ist wieder da. Auch einer, von dem hier niemand mehr weiß: Was er braucht, kann inzwischen gelöscht sein.
	 *
	 * @param list<string> $da Stände, die dort liegen
	 * @param list<string> $unlesbar davon die, die nicht lesbar sind
	 * @throws ZielFehler
	 */
	public function faellig(array $da, array $unlesbar): bool {
		if ($this->unerwartet($da)) {
			return true;
		}

		$alt = $this->konfig->feld('unerreichbar');
		$zeit = Zeile::int($alt, 'zeit');
		foreach (Zeile::zahlen($alt, 'staende') as $bis) {
			if ($bis > $zeit && $bis <= $this->zeit->getTime()) {
				return true;
			}
		}
		$vermisst = $this->vermisste();
		foreach ($vermisst['da'] as $id) {
			// Die Auflistung verschweigt ihn, und liste() hat ihn deshalb nicht angesehen
			try {
				$this->staende->lesen($id);
			} catch (AblageFehler) {
				$unlesbar[] = $id;
			}
		}
		$soll = [...array_map(static fn (string $s): string => self::STAND . $s, $unlesbar), ...array_map(static fn (string $s): string => self::WEG . $s, $vermisst['weg'])];
		$ist = array_filter(array_map('strval', array_keys(Zeile::feld($alt, 'stellen'))), static fn (string $s): bool => $s !== self::VIELE && $s[0] !== self::BLOCK);
		return array_diff($soll, $ist) !== [] || array_diff($ist, $soll) !== [];
	}

	/**
	 * Der Admin will nicht warten: Was diesem Stand beim letzten Durchgang fehlte und ihm genannt wurde, schützt nichts mehr. Alles, was erst danach
	 * auffällt, hat seine eigene Frist.
	 *
	 * @psalm-api occ
	 */
	public function freigeben(string $stand): void {
		$alt = $this->konfig->feld('unerreichbar');
		// So lange, wie die jüngste genannte Stelle bekannt ist
		$alt['frei'] = [$stand => Zeile::int(Zeile::feld($alt, 'staende'), $stand) - self::FRIST] + Zeile::feld($alt, 'frei');
		$alt['staende'] = [$stand => 0] + Zeile::feld($alt, 'staende');
		$this->konfig->feldMerken('unerreichbar', $alt);
		// Nicht erst in einer Woche
		$this->konfig->merken('gc_zuletzt', 0);
	}
}
