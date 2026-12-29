<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/**
 * Benachrichtigt die Admins, wenn sich am Nexthosting-Speicher etwas ändert, und nimmt die Meldung zurück, wenn es vorbei ist.
 * Derselbe Zustand wird nur einmal gemeldet, auch wenn er wochenlang anhält.
 *
 * @psalm-import-type Standdaten from Antworten
 * @psalm-api
 */
class Meldungen {
	public const OBJEKT = 'nexthosting';
	/** Neu verbunden, mit welchem Kundenkonto: So fällt auch den anderen Admins ein fremdes Konto auf */
	public const VERBUNDEN = 'verbunden';
	public const GETRENNT = 'getrennt';
	/** gesperrt, beendet oder „beendet:Zeitpunkt“, solange die Sicherungen noch aufgehoben werden */
	public const VERTRAG = 'vertrag';
	public const ENDE = 'ende';
	public const PLATZ = 'platz';
	public const SCHLUESSEL = 'schluessel';
	public const BEREICH = 'bereich';

	public function __construct(
		private IManager $notifications,
		private IGroupManager $gruppen,
		private Merker $merker,
		private ITimeFactory $zeit,
	) {
	}

	/** @param Standdaten|null $stand */
	public function aktualisieren(?array $stand, bool $tokenUngueltig): void {
		$alt = $this->merker->gemeldet();
		$neu = $alt;
		foreach (self::soll($stand, $tokenUngueltig, $alt[self::PLATZ] ?? '', $this->zeit->getTime()) as $art => $stufe) {
			$bisher = $alt[$art] ?? '';
			if ($stufe === null || $stufe === $bisher) {
				continue;
			}
			if ($bisher !== '') {
				$this->zuruecknehmenArt($art);
			}
			if ($stufe === '') {
				unset($neu[$art]);
				continue;
			}
			$neu[$art] = $stufe;
			// Von 95 zurück auf 80 Prozent ist eine Besserung, keine neue Nachricht
			if ($art !== self::PLATZ || (int)$stufe > (int)$bisher) {
				$this->melden($art, $stufe);
			}
		}
		if ($neu !== $alt) {
			$this->merker->gemeldetMerken($neu);
		}
	}

	/** Einmal nach dem Verbinden, nicht beim Tausch des Schlüssels. */
	public function verbunden(?string $konto): void {
		$this->melden(self::VERBUNDEN, $konto ?? '');
		$this->merker->gemeldetMerken([self::VERBUNDEN => $konto ?? ''] + $this->merker->gemeldet());
	}

	/** @param bool $auchVerbunden auch die Nachricht über das Kundenkonto */
	public function zuruecknehmen(bool $auchVerbunden = true): void {
		$bleibt = [];
		foreach ($this->merker->gemeldet() as $art => $stufe) {
			if ($art === self::VERBUNDEN && !$auchVerbunden) {
				$bleibt[$art] = $stufe;
				continue;
			}
			$this->zuruecknehmenArt($art);
		}
		$this->merker->gemeldetMerken($bleibt);
	}

	/**
	 * Füllstand in Stufen, mit etwas Abstand beim Zurückgehen, damit es an der Grenze nicht hin und her meldet.
	 *
	 * @return ''|'80'|'95'
	 */
	public static function stufe(?int $belegt, ?int $paket, string $bisher = ''): string {
		if ($belegt === null || $paket === null || $paket <= 0) {
			return '';
		}
		$prozent = $belegt / $paket * 100;
		return match (true) {
			$prozent >= 95, $bisher === '95' && $prozent >= 90 => '95',
			$prozent >= 80, $bisher !== '' && $prozent >= 75 => '80',
			default => '',
		};
	}

	/**
	 * Bis wann die Sicherungen nach dem Vertragsende noch aufgehoben werden. Ein verstrichener Tag zählt nicht: Dann ist hier nicht
	 * bekannt, was noch da ist.
	 *
	 * @param Standdaten $s
	 */
	public static function aufbewahrtBis(array $s, int $jetzt): ?int {
		return $s['vertrag'] === 'beendet' && $s['aufbewahrt_bis'] !== null && $s['aufbewahrt_bis'] > $jetzt ? $s['aufbewahrt_bis'] : null;
	}

	/** Der Tag dieses Zeitpunkts in Deutschland, für IL10N::l(): Der steht auch in der Mail und im Kundenbereich, egal wo dieser Server steht */
	public static function tag(int $zeit): \DateTime {
		return (new \DateTime('@' . (string)$zeit))->setTimezone(new \DateTimeZone('Europe/Berlin'));
	}

	/**
	 * @param Standdaten|null $s
	 * @return array<string, string|null> '' = kein Anlass, null = gerade nicht bekannt, also nichts ändern
	 */
	private static function soll(?array $s, bool $tokenUngueltig, string $platzBisher, int $jetzt): array {
		$nichts = [self::VERTRAG => '', self::ENDE => '', self::PLATZ => '', self::SCHLUESSEL => '', self::BEREICH => ''];
		if ($tokenUngueltig || $s === null || $s['status'] === 'getrennt') {
			// Mit dem Zugang können dort auch die Sicherungen gelöscht sein
			return [self::GETRENNT => !$tokenUngueltig && ($s['grund'] ?? '') === 'speicher' ? 'speicher' : 'getrennt'] + $nichts;
		}
		if ($s['vertrag'] === 'beendet') {
			$bis = self::aufbewahrtBis($s, $jetzt);
			return [self::GETRENNT => '', self::VERTRAG => $bis === null ? 'beendet' : 'beendet:' . (string)$bis] + $nichts;
		}
		$aktiv = $s['vertrag'] === 'aktiv';
		return [
			self::GETRENNT => '',
			self::VERTRAG => $aktiv ? '' : 'gesperrt',
			self::ENDE => $s['endet_am'] === null ? '' : (string)$s['endet_am'],
			self::PLATZ => $s['speicher'] === null ? null : self::stufe($s['speicher']['belegt'], $s['speicher']['paket'], $platzBisher),
			self::SCHLUESSEL => match (true) {
				$s['bereich_vorhanden'] === false || !$aktiv => '',
				$s['schluessel_gueltig'] === null => null,
				default => $s['schluessel_gueltig'] ? '' : 'ungueltig',
			},
			self::BEREICH => $s['bereich_vorhanden'] === null ? null : ($s['bereich_vorhanden'] ? '' : 'geloescht'),
		];
	}

	private function melden(string $art, string $stufe): void {
		foreach ($this->gruppen->get('admin')?->getUsers() ?? [] as $admin) {
			if (!$admin->isEnabled()) {
				continue;
			}
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($admin->getUID())
				->setDateTime(new \DateTime('@' . (string)$this->zeit->getTime()))
				->setObject(self::OBJEKT, $art)
				->setSubject($art, ['stufe' => $stufe]);
			$this->notifications->notify($n);
		}
	}

	private function zuruecknehmenArt(string $art): void {
		$n = $this->notifications->createNotification();
		$n->setApp(Application::APP_ID)->setObject(self::OBJEKT, $art);
		$this->notifications->markProcessed($n);
	}
}
