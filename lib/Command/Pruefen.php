<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Aufraeumer;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Schadensliste;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Unerreichbar;
use OCA\Komplettsicherung\Ablage\Verweisgang;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @psalm-api */
class Pruefen extends Grundbefehl {
	/** Sekunden zwischen zwei Lebenszeichen */
	private const STUECK = 20;
	/** @var array<array-key, mixed> aus Unerreichbar::dazu() */
	private array $unlesbares = [];
	private ?ZielFehler $verweigert = null;

	public function __construct(
		IFactory $sprachen,
		private AblageDienst $dienst,
		private Besitzwechsel $besitz,
		private Index $index,
		private Pruefung $pruefung,
		private Schadensliste $schaeden,
		private Unerreichbar $unerreichbar,
		private Staende $staende,
		private Verweisgang $verweise,
		private Blockregister $register,
		private Aufraeumer $aufraeumer,
		private Konfig $konfig,
		private Laufablage $laeufe,
		private Vermietung $miete,
	) {
		parent::__construct($sprachen);
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:pruefen')
			->setDescription($this->l->t('Check the storage: list all data, read a part of it and fetch 20 random files'))
			->addOption('alles', null, InputOption::VALUE_NONE, $this->l->t('Read all data completely. This downloads the whole backup.'))
			->addOption('fehlende-vergessen', null, InputOption::VALUE_NONE, $this->l->t('No longer expect backups that have disappeared from the storage. Otherwise no data is removed there for 14 days.'))
			->addOption('unlesbares-freigeben', null, InputOption::VALUE_REQUIRED, $this->l->t('Name of a backup with parts that can no longer be read: remove the data that can no longer be found because of this now, not only after 14 days.'))
			->addOption('bestaetigen', null, InputOption::VALUE_REQUIRED, $this->l->t('Together with --fehlende-vergessen or --unlesbares-freigeben: really do it, with the value that the command shows without this option.'));
	}

	#[\Override]
	protected function ausfuehren(InputInterface $input, OutputInterface $output): int {
		if (!$this->miete->nehmen()) {
			throw new LaufFehler(LaufFehler::BELEGT);
		}
		$this->verweise->pulsSetzen($this->miete->verlaengern(...));
		try {
			if ($this->laeufe->offen() !== null) {
				// Auch zwischen zwei Stücken: Der Lauf hat sich schon gemerkt, was gebraucht wird, und die Prüfung zählte von vorn
				throw new LaufFehler(LaufFehler::BELEGT);
			}
			$fuehrt = true;
			$vergessen = 0;
			try {
				$this->dienst->kopfPruefen();
				if ($this->besitz->sichtAlt()) {
					// Sonst meldete die Prüfung als fehlend, was nur umgezogen ist
					$this->besitz->vonVorn();
				}
			} catch (AblageFehler $e) {
				if ($e->getMessage() !== AblageFehler::ANDERER_SERVER) {
					throw $e;
				}
				// Lesen und prüfen darf auch, wer die Ablage nicht führt. Was der andere inzwischen umgepackt oder gelöscht hat, fehlt aber nicht
				$fuehrt = false;
				$this->besitz->vonVorn();
			}
			// Was der Index nennt, muss da sein. Ohne ihn fiele nach dem Wechsel des Servers nichts auf: Ein leeres Verzeichnis vermisst nichts
			$this->bisFertig(fn (array $_): array => ['fertig' => $this->index->abgleichen(new Zeitbudget(self::STUECK), false)['fertig'], 'stand' => []]);
			/** @var mixed $wert */
			$wert = $input->getOption('bestaetigen');
			$wert = is_string($wert) ? $wert : '';
			if ($input->getOption('fehlende-vergessen') === true) {
				$vergessen = $this->fehlendeVergessen($wert, $output);
				if ($vergessen === null) {
					return self::INVALID;
				}
			}
			/** @var mixed $frei */
			$frei = $input->getOption('unlesbares-freigeben');
			if (is_string($frei) && !$this->unlesbaresFreigeben($frei, $wert, $output)) {
				return self::INVALID;
			}
			$liste = $this->bisFertig($this->pruefung->auflisten(...));
			$fehler = Zeile::int($liste, 'fehlend') + Zeile::int($liste, 'stand_fehlt');
			$output->writeln($this->l->t('Files in the storage: %1$s missing or changed, %2$s unknown. Missing backups: %3$s.', [(string)Zeile::int($liste, 'fehlend'), (string)Zeile::int($liste, 'fremd'), (string)Zeile::int($liste, 'stand_fehlt')]));
			if (Zeile::int($liste, 'stand_fehlt') > 0) {
				$output->writeln($this->l->t('If you know why the backups are gone, add --fehlende-vergessen. Otherwise no data is removed in the storage for 14 days.'));
			}

			$this->schaedenNennen($fuehrt);

			$alles = $input->getOption('alles') === true;
			$gelesen = $this->bisFertig(fn (array $s): array => $this->pruefung->lesen($s, $alles));
			$fehler += Zeile::int($gelesen, 'fehler');
			$this->schaedenNennen($fuehrt);
			$output->writeln($this->l->t('Read: %1$s packs, %2$s damaged', [(string)Zeile::int($gelesen, 'gelesen'), (string)Zeile::int($gelesen, 'fehler')]));

			$probe = $this->bisFertig($this->pruefung->probe(...));
			$fehler += Zeile::int($probe, 'fehler');
			$output->writeln($this->l->t('Trial restore: %1$s files fetched, %2$s compared with the original, %3$s errors', [(string)Zeile::int($probe, 'dateien'), (string)Zeile::int($probe, 'verglichen'), (string)Zeile::int($probe, 'fehler')]));

			if ($fuehrt) {
				// Was zum Löschen anstand, ist noch da. Braucht es ein wiedergekommener Stand, fehlt ihm nichts, und das nächste Aufräumen entscheidet neu
				$this->aufraeumer->vonVorn();
			}
			// Welche Stände sind betroffen?
			$merken = $this->betroffene();
			if ($fuehrt && $this->register->zuRetten($this->konfig->epoche())) {
				// Sonst vermisste bis zum nächsten Aufräumen niemand, was unter einem wiedergekommenen Verzeichnis verloren geht
				$this->konfig->merken('vormerkungen_alt', 1);
				$this->register->retten($this->konfig->epoche());
			}
			foreach ($merken as $id) {
				$fehler++;
				$output->writeln('<error>' . $this->l->t('Backup %1$s is incomplete: data is missing or damaged', [$id]) . '</error>');
			}
			$this->konfig->beschaedigteStaendeMerken($merken);
			$this->unerreichbar->merken($this->unlesbares);
			$this->gesperrteNennen($output);
			$this->schaedenNennen($fuehrt);
			if ($this->verweigert !== null) {
				throw $this->verweigert;
			}
		} finally {
			$this->verweise->pulsSetzen(null);
			$this->miete->freigeben();
			$this->dienst->schliessen();
		}
		if ($fehler === 0) {
			$output->writeln($vergessen > 0
				? $this->l->t('Backups that are gone and no longer expected: %1$s. The remaining backups are fine.', [(string)$vergessen])
				: '<info>' . $this->l->t('Everything is fine.') . '</info>');
			return self::SUCCESS;
		}
		return self::FAILURE;
	}

	/** @return list<string> Stände, denen etwas fehlt */
	private function betroffene(): array {
		$this->unerreichbar->pauseAnrechnen();
		do {
			$epoche = $this->konfig->neueEpoche();
			$aus = [];
			$vermisst = $this->unerreichbar->vermisste();
			$this->unlesbares = [];
			foreach ($vermisst['weg'] as $id) {
				$this->unlesbares = $this->unerreichbar->dazu($this->unlesbares, $id, [Unerreichbar::WEG . $id]);
			}
			foreach ([...$this->staende->namen(), ...$vermisst['da']] as $id) {
				try {
					$r = $this->verweise->markieren($this->staende->lesen($id), $epoche, new Zeitbudget(null));
				} catch (AblageFehler $e) {
					$r = ['fehlend' => 1, 'unlesbar' => [Unerreichbar::STAND . $id], 'fremd' => !in_array($e->getMessage(), [AblageFehler::BLOCK_FEHLT, AblageFehler::BESCHAEDIGT], true)];
				}
				$this->unlesbares = $this->unerreichbar->dazu($this->unlesbares, $id, $r['unlesbar'], $r['fremd']);
				if ($r['fehlend'] > 0) {
					$aus[] = $id;
				}
			}
			// Fiel dabei ein neuer Schaden auf, galten vorher durchgegangene Verzeichnisse noch als heil
		} while ($this->konfig->epoche() !== $epoche);
		return $aus;
	}

	/** Was hier an Schäden auffiel, soll auch der nächste Besitzer wissen. Die Prüfung kann lange dauern: noch einmal nachsehen, ob dieser Server die Ablage führt. */
	private function schaedenNennen(bool $fuehrt): void {
		if ($fuehrt && $this->dienst->besitzBelegt()) {
			try {
				$this->schaeden->schreiben();
			} catch (ZielFehler $e) {
				if ($e->voruebergehend()) {
					throw $e;
				}
				// Der Speicher lässt die alte Liste nicht löschen. Erst fertig prüfen und merken, wen es trifft
				$this->verweigert = $e;
			}
		}
	}

	/**
	 * Ein Stand, der verschwunden ist, hält das Löschen 14 Tage lang auf, oder bis jemand sagt, dass das so sein soll. Danach wird gelöscht, was nur er brauchte. Deshalb
	 * jeden einzeln nachfragen (eine lückenhafte Auflistung ist kein Beweis), mit Namen nennen und erst mit dem Wert vergessen, der zu genau diesen gehört.
	 *
	 * @return int|null so viele sind vergessen; null = die Bestätigung fehlt oder galt anderen
	 * @throws ZielFehler
	 */
	private function fehlendeVergessen(string $wert, OutputInterface $output): ?int {
		$vermisst = $this->unerreichbar->vermisste();
		foreach ($vermisst['da'] as $id) {
			$output->writeln($this->l->t('Still there, but the storage does not list it: backup %1$s from %2$s. It is still expected.', [$id, self::zeit(Namen::standZeit($id) ?? 0)]));
		}
		$weg = $vermisst['weg'];
		foreach ($weg as $id) {
			$output->writeln($this->l->t('Gone: backup %1$s from %2$s', [$id, self::zeit(Namen::standZeit($id) ?? 0)]));
		}
		if ($weg === []) {
			$output->writeln($this->l->t('There is no backup to forget.'));
			return 0;
		}
		sort($weg);
		$soll = substr(hash('sha256', implode("\n", $weg)), 0, 16);
		if (!hash_equals($soll, $wert)) {
			$output->writeln($this->l->t('If you confirm, these backups are no longer expected, and data that only they need is removed from the storage. They can then no longer be restored, even if they reappear.'));
			$output->writeln($this->l->t('To continue, add: %1$s', ['--bestaetigen=' . $soll]));
			return null;
		}
		$this->laeufe->standWeg($weg);
		$this->konfig->fremdeStaendeMerken(array_values(array_diff($this->konfig->fremdeStaende(), $weg)));
		return count($weg);
	}

	/** Solange ein Stand das Löschen aufhält, steht er hier mit Datum und Frist. */
	private function gesperrteNennen(OutputInterface $output): void {
		foreach ($this->unerreichbar->gesperrte() as $id => $bis) {
			$output->writeln($this->l->t('Data belonging to backup %1$s from %2$s can no longer be found. Until %3$s, nothing is removed from the storage, so that you can bring it back, for example from the trash bin of the storage.', [$id, self::zeit(Namen::standZeit($id) ?? 0), self::zeit($bis)]));
		}
	}

	/**
	 * Verzeichnisse dieses Stands sind nicht lesbar, und der Admin will die Frist nicht abwarten. Der Wert gehört zu genau diesem Stand und dem, was ihm
	 * bis jetzt fehlt.
	 *
	 * @return bool false = die Bestätigung fehlt, oder dieser Stand hält nichts auf
	 */
	private function unlesbaresFreigeben(string $stand, string $wert, OutputInterface $output): bool {
		if (in_array($stand, $this->unerreichbar->vermisste()['weg'], true)) {
			$output->writeln($this->l->t('If you know why the backups are gone, add --fehlende-vergessen. Otherwise no data is removed in the storage for 14 days.'));
			return false;
		}
		$bis = $this->unerreichbar->gesperrte()[$stand] ?? null;
		if ($bis === null) {
			$output->writeln($this->l->t('Backup %1$s does not stop any data from being removed.', [$stand]));
			return false;
		}
		$soll = substr(hash('sha256', $stand . "\n" . $bis), 0, 16);
		if (!hash_equals($soll, $wert)) {
			$output->writeln($this->l->t('Parts of backup %1$s from %2$s can no longer be read. If you confirm, data that can no longer be found because of this and that no other backup needs is removed from the storage. It can then no longer be restored, even if the missing parts reappear. Everything in this backup that can still be read is kept.', [$stand, self::zeit(Namen::standZeit($stand) ?? 0)]));
			$output->writeln($this->l->t('To continue, add: %1$s', ['--bestaetigen=' . $soll]));
			return false;
		}
		$this->unerreichbar->freigeben($stand);
		return true;
	}

	/**
	 * @param \Closure(array<array-key, mixed>): array{fertig: bool, stand: array<array-key, mixed>} $schritt
	 * @return array<array-key, mixed>
	 */
	private function bisFertig(\Closure $schritt): array {
		$stand = [];
		do {
			$r = $schritt($stand);
			$stand = $r['stand'];
			$this->miete->verlaengern();
		} while (!$r['fertig']);
		return $stand;
	}
}
