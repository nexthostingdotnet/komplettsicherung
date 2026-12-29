<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Notification;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/** Benachrichtigungen an alle Admins. Dieselbe Meldung kommt erst wieder, wenn sie erledigt war oder eine Woche alt ist. */
class Melder {
	public const OBJEKT = 'komplettsicherung';
	public const GESCHEITERT = 'gescheitert';
	public const UEBERFAELLIG = 'ueberfaellig';
	public const PRUEFUNG = 'pruefung';
	public const SPEICHER = 'speicher';
	public const GESPERRT = 'gesperrt';
	public const KOPF_ALT = 'kopf_alt';
	public const ANDERER_SERVER = 'anderer_server';
	public const SCHUTZ_GESENKT = 'schutz_gesenkt';
	private const WIEDER = 604800;
	private bool $sperreGenannt = false;

	public function __construct(
		private IManager $notifications,
		private IGroupManager $gruppen,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	/** @param string $grund Fehlercode (LaufFehler, ZielFehler oder AblageFehler) */
	public function gescheitert(string $grund): void {
		$this->melden(self::GESCHEITERT, $grund, ['grund' => $grund]);
	}

	/** Eine gute Sicherung erledigt alles, was vorher dagegen sprach */
	public function gelungen(): void {
		$this->erledigt(self::GESCHEITERT);
		$this->erledigt(self::GESPERRT);
		$this->erledigt(self::ANDERER_SERVER);
	}

	public function ueberfaellig(int $stunden): void {
		$this->melden(self::UEBERFAELLIG, '', ['stunden' => $stunden]);
	}

	public function nichtUeberfaellig(): void {
		$this->erledigt(self::UEBERFAELLIG);
	}

	public function pruefung(int $fehler): void {
		if ($fehler > 0) {
			$this->melden(self::PRUEFUNG, '', ['fehler' => $fehler]);
		} else {
			$this->erledigt(self::PRUEFUNG);
		}
	}

	public function speicher(?int $belegt, ?int $gesamt): void {
		if ($belegt === null || $gesamt === null || $gesamt <= 0) {
			return;
		}
		$prozent = (int)min(100, floor($belegt / $gesamt * 100));
		if ($prozent < 80) {
			$this->erledigt(self::SPEICHER);
			return;
		}
		$this->melden(self::SPEICHER, $prozent >= 95 ? '95' : '80', ['prozent' => $prozent]);
	}

	/** Vor dem Verbuchen des Laufs: Nennt schon eine andere Benachrichtigung, warum der Speicher gesperrt ist, etwa das Ende des Vertrags? */
	public function sperreGenannt(bool $genannt): void {
		$this->sperreGenannt = $genannt;
	}

	/** Der Anbieter hat den Speicher gesperrt */
	public function gesperrt(): void {
		if ($this->sperreGenannt) {
			$this->erledigt(self::GESPERRT);
			return;
		}
		$this->melden(self::GESPERRT, '', []);
	}

	/** Am Ziel lag eine ältere, echte Fassung von kopf.json: Ersetzte Schlüssel hätten wieder gegolten */
	public function kopfAlt(): void {
		$this->melden(self::KOPF_ALT, '', []);
	}

	/**
	 * Ein anderer Server führt die Ablage, dieser sichert nicht (mehr)
	 *
	 * @param string $name leer = unbekannt
	 * @param bool $getrennt im Shop übergegangen: Dieser Server muss sich erst wieder verbinden
	 */
	public function andererServer(string $name, bool $getrennt = false): void {
		$this->melden(self::ANDERER_SERVER, $name, ['name' => $name, 'getrennt' => $getrennt]);
	}

	public function wiederBesitzer(): void {
		$this->erledigt(self::ANDERER_SERVER);
	}

	/**
	 * Jemand hat die Aufbewahrung gekürzt, den Zeitplan ausgeschaltet oder das Löschen erlaubt. Nennt, was jetzt gilt: So verdeckt eine
	 * zweite, kleine Änderung die erste nicht.
	 *
	 * @param string $wer Anzeigename
	 */
	public function schutzGesenkt(string $wer): void {
		$behalten = $this->konfig->aufbewahren();
		// Jede Senkung zählt, auch die zweite in derselben Woche
		$this->melden(self::SCHUTZ_GESENKT, bin2hex(random_bytes(8)), ['wer' => $wer, 'zeitplan' => $this->konfig->zeitplanAn(), 'nur_anhaengen' => $this->konfig->nurAnhaengen()] + $behalten);
	}

	/** @param array<string, scalar> $parameter */
	private function melden(string $art, string $stufe, array $parameter): void {
		$alle = $this->konfig->feld('gemeldet');
		$alt = Zeile::feld($alle, $art);
		$jetzt = $this->zeit->getTime();
		if ($alt !== [] && Zeile::str($alt, 'stufe') === $stufe && abs($jetzt - Zeile::int($alt, 'zeit')) < self::WIEDER) {
			return;
		}
		$this->zurueckziehen($art);
		foreach ($this->gruppen->get('admin')?->getUsers() ?? [] as $admin) {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($admin->getUID())
				->setDateTime(new \DateTime('@' . $jetzt))
				->setObject(self::OBJEKT, $art)
				->setSubject($art, $parameter);
			$this->notifications->notify($n);
		}
		$alle[$art] = ['stufe' => $stufe, 'zeit' => $jetzt];
		$this->konfig->feldMerken('gemeldet', $alle);
	}

	private function erledigt(string $art): void {
		$alle = $this->konfig->feld('gemeldet');
		if (!isset($alle[$art])) {
			return;
		}
		$this->zurueckziehen($art);
		unset($alle[$art]);
		$this->konfig->feldMerken('gemeldet', $alle);
	}

	private function zurueckziehen(string $art): void {
		$n = $this->notifications->createNotification();
		$n->setApp(Application::APP_ID)->setObject(self::OBJEKT, $art);
		$this->notifications->markProcessed($n);
	}
}
