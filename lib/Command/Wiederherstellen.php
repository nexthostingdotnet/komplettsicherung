<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzText;
use OCA\Komplettsicherung\Rueckholung\Ganz\Nachlauf;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Util;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * occ komplettsicherung:wiederherstellen
 *
 * @psalm-api
 * @psalm-import-type Hinweis from GanzRueckholung
 */
class Wiederherstellen extends Command {
	private IL10N $l;

	public function __construct(
		private GanzRueckholung $rueckholung,
		private Nachlauf $nachlauf,
		IFactory $sprachen,
	) {
		$this->l = $sprachen->get(Application::APP_ID);
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:wiederherstellen')
			->setDescription($this->l->t('Replace this whole Nextcloud with a backup: files, database, apps and settings'))
			->addArgument('stand', InputArgument::OPTIONAL, $this->l->t('ID of the backup, see komplettsicherung:liste'))
			->addOption('vorschau', null, InputOption::VALUE_NONE, $this->l->t('Only show what would happen'))
			->addOption('fortsetzen', null, InputOption::VALUE_NONE, $this->l->t('Continue an interrupted restore'))
			->addOption('zurueck', null, InputOption::VALUE_NONE, $this->l->t('Undo a restore and bring back the previous Nextcloud'))
			->addOption('aufraeumen', null, InputOption::VALUE_NONE, $this->l->t('Delete the safety copy of the previous Nextcloud'))
			->addOption('alle-abmelden', null, InputOption::VALUE_NONE, $this->l->t('Remove all sessions and app passwords; everyone has to sign in again'))
			->addOption('trotz-schaden', null, InputOption::VALUE_NONE, $this->l->t('Restore the backup even if data of it is missing or damaged in the storage'))
			->addOption('ja', null, InputOption::VALUE_NONE, $this->l->t('Do not ask for confirmation'));
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$gezeigt = '';
		$vorher = $this->zurueckgenommen();
		$this->rueckholung->beobachten(function (string $schritt) use ($output, &$gezeigt): void {
			$text = GanzText::schritt($this->l, $schritt);
			if ($text !== null && $text !== $gezeigt) {
				$gezeigt = $text;
				$output->writeln($text . ' …');
			}
		});
		try {
			return match (true) {
				$input->getOption('fortsetzen') === true => $this->fortsetzen($input, $output),
				$input->getOption('zurueck') === true => $this->zurueck($input, $output),
				$input->getOption('aufraeumen') === true => $this->aufraeumen($input, $output),
				default => $this->starten($input, $output),
			};
		} catch (GanzFehler|DatenbankFehler $e) {
			$output->writeln('<error>' . GanzText::fehler($this->l, $e->getMessage(), $e->stelle()) . '</error> [' . trim($e->getMessage() . ' ' . $e->stelle()) . ']');
			if ($e->getMessage() === GanzFehler::KEIN_STAND) {
				$output->writeln($this->l->t('To see all backups with their IDs, run: occ %1$s', ['komplettsicherung:liste']));
			}
			if ($e->getMessage() === GanzFehler::SCHADEN) {
				$output->writeln($this->l->t('To restore it anyway, add --trotz-schaden.'));
			}
			$this->lageNennen($output, $vorher);
			return self::FAILURE;
		} catch (LaufFehler $e) {
			$output->writeln('<error>' . Fehlertext::text($this->l, $e->getMessage()) . '</error> [' . $e->getMessage() . ']');
			if ($e->getMessage() === LaufFehler::NICHT_EINGERICHTET) {
				$output->writeln($this->l->t('Open the settings page of this app, connect the storage that holds the backups, and enter the recovery key or the password. Then try again.'));
			}
			$this->lageNennen($output, $vorher);
			return self::FAILURE;
		} catch (AblageFehler|ZielFehler $e) {
			$output->writeln('<error>' . GanzText::fehler($this->l, $e->getMessage()) . '</error> [' . $e->getMessage() . ']');
			$this->lageNennen($output, $vorher);
			return self::FAILURE;
		}
	}

	private function starten(InputInterface $input, OutputInterface $output): int {
		/** @var mixed $stand */
		$stand = $input->getArgument('stand');
		if (!is_string($stand) || $stand === '') {
			$output->writeln('<error>' . $this->l->t('Name the backup to restore. See komplettsicherung:liste.') . '</error>');
			return self::INVALID;
		}
		$v = $this->rueckholung->vorschau($stand);
		if (!$v['beschaedigt'] && $v['probleme'] === [] && $input->getOption('vorschau') !== true) {
			// Auch wenn hier von keinem Schaden etwas bekannt ist: Gefragt wird erst, wenn am Speicher nachgesehen ist
			$v['beschaedigt'] = $this->rueckholung->klaeren($stand);
			$v['ungeklaert'] = false;
		}
		$output->writeln($this->l->t('Backup of %1$s (%2$s), Nextcloud %3$s, this server runs %4$s', [date('Y-m-d H:i', $v['zeit']), GanzText::alter($this->l, $v['alter']), $v['version'], $v['server']]));
		if ($v['neuester'] !== null) {
			$output->writeln($v['neuester']['zeit'] <= $v['zeit'] ? $this->l->t('This is the newest backup in the storage.')
				: '<comment>' . $this->l->t('There is a newer backup: %1$s of %2$s (%3$s)', [$v['neuester']['id'], date('Y-m-d H:i', $v['neuester']['zeit']), GanzText::alter($this->l, $v['neuester']['alter'])]) . '</comment>');
			$warnung = GanzText::veraltet($this->l, $v['neuester']['alter']);
			if ($warnung !== null) {
				$output->writeln('<comment>' . $warnung . '</comment>');
			}
		}
		if ($v['neuere_unlesbar'] > 0) {
			$output->writeln('<comment>' . $this->l->t('Newer backups that cannot be read: %1$s', [(string)$v['neuere_unlesbar']]) . '</comment>');
		}
		$output->writeln($this->l->t('Database: %1$s tables, %2$s rows', [(string)$v['tabellen'], (string)$v['zeilen']]));
		$output->writeln($this->l->t('Free space needed: %1$s, available: %2$s', [Util::humanFileSize($v['platz_noetig']),
			$v['platz_frei'] < 0 ? '?' : Util::humanFileSize($v['platz_frei'])]));
		$abmelden = $input->getOption('alle-abmelden') === true;
		$output->writeln(GanzText::sitzungen($this->l, $abmelden) . ($abmelden ? '' : ' ' . $this->l->t('Use --alle-abmelden to remove them.')));
		if (!$v['genau']) {
			$output->writeln('<comment>' . $this->l->t('The database in this backup was not read at a single point in time. Single entries may not match each other.') . '</comment>');
		}
		if (!$v['vollstaendig']) {
			$output->writeln('<comment>' . $this->l->t('This backup has gaps. Some files are missing in it.') . '</comment>');
		}
		if ($v['beschaedigt']) {
			$output->writeln('<error>' . $this->l->t('Data of this backup is missing or damaged in the storage. What cannot be read will be missing after the restore.') . '</error>');
		}
		if ($v['ungeklaert']) {
			$output->writeln('<comment>' . $this->l->t('Data in the storage is missing or damaged, and it is not clear yet whether this backup is affected. It is checked before anything is changed. To check all backups, run: occ %1$s', ['komplettsicherung:pruefen']) . '</comment>');
		}
		if ($v['andere_datenbank']) {
			$output->writeln('<comment>' . $this->l->t('This server uses a different type of database than the backup. The data is converted and verified.') . '</comment>');
		}
		if ($v['ausgelassen'] !== []) {
			$output->writeln('<comment>' . $this->l->t('Settings that will not be taken over: %1$s', [implode(', ', $v['ausgelassen'])]) . '</comment>');
		}
		foreach ($v['probleme'] as $p) {
			$output->writeln('<error>' . GanzText::fehler($this->l, $p['code'], $p['stelle']) . '</error> [' . trim($p['code'] . ' ' . $p['stelle']) . ']');
		}
		if ($v['probleme'] !== []) {
			return self::FAILURE;
		}
		if ($input->getOption('vorschau') === true) {
			return self::SUCCESS;
		}
		$trotz = $v['beschaedigt'] && $this->trotzSchaden($input, $output);
		if ($v['beschaedigt'] && !$trotz) {
			return self::INVALID;
		}
		if (!$this->bestaetigt($input, $output, $this->l->t('Everything in this Nextcloud will be replaced. The current state is kept as a safety copy. Continue?'))) {
			return self::INVALID;
		}
		$this->notwegNennen($output);
		return $this->abschluss($this->rueckholung->starten($stand, $abmelden, $trotz), $output);
	}

	/** Vorher, denn hinterher gibt es die Befehle dieser App vielleicht nicht */
	private function notwegNennen(OutputInterface $output): void {
		$output->writeln($this->l->t('If the restore is interrupted and Nextcloud does not come back, this continues it:'));
		$output->writeln('  ' . $this->rueckholung->rettung('--fortsetzen'), OutputInterface::OUTPUT_RAW);
	}

	private function fortsetzen(InputInterface $input, OutputInterface $output): int {
		return $this->abschluss($this->rueckholung->fortsetzen($input->getOption('trotz-schaden') === true), $output);
	}

	/** @param array{luecken: int, upgrade: bool, ausgelassen: list<string>, hinweise: list<Hinweis>, sitzungen: int, abgemeldet: bool, besitz: bool} $r */
	private function abschluss(array $r, OutputInterface $output): int {
		$p = $this->rueckholung->protokoll();
		$p->laden();
		if ($p->text('zustand') === Umschalter::ZURUECKGENOMMEN) {
			$output->writeln('<info>' . $this->l->t('The previous Nextcloud is back.') . '</info>');
			return self::SUCCESS;
		}
		if ($r['luecken'] > 0) {
			$output->writeln('<comment>' . $this->l->t('%1$s files or folders could not be restored. They are listed in %2$s', [(string)$r['luecken'], $p->ordner() . '/luecken.txt']) . '</comment>');
		}
		foreach ($r['hinweise'] as $h) {
			$output->writeln('<comment>' . GanzText::hinweis($this->l, $h) . '</comment>');
		}
		$output->writeln('<info>' . $this->l->t('The backup is restored.') . '</info>');
		$output->writeln(GanzText::sitzungen($this->l, $r['abgemeldet']));
		if (!$this->nachlauf->upgrade($this->rueckholung->wurzel())) {
			$output->writeln('<comment>' . $this->l->t('Now run: occ upgrade') . '</comment>');
			$output->writeln($this->l->t('The previous state is kept as a safety copy. As long as the upgrade does not succeed, the commands of this app are not available. Then bring the previous state back with:'));
			$output->writeln($this->rueckholung->rettungNennen(), OutputInterface::OUTPUT_RAW);
		} else {
			$this->nachlauf->abgleichen($this->rueckholung->wurzel(), $p->texte('abgleichen'));
			$output->writeln($this->l->t('The previous state is kept as a safety copy. Undo with --zurueck, delete the copy with --aufraeumen.'));
		}
		$output->writeln($r['besitz'] ? GanzText::danach($this->l, true) : '<comment>' . GanzText::danach($this->l, false) . '</comment>');
		return self::SUCCESS;
	}

	private function zurueck(InputInterface $input, OutputInterface $output): int {
		if (!$this->bestaetigt($input, $output, $this->l->t('Bring back the Nextcloud from before the restore?'))) {
			return self::INVALID;
		}
		$bleibt = $this->rueckholung->zurueck();
		$output->writeln('<info>' . $this->l->t('The previous Nextcloud is back.') . '</info>');
		if ($bleibt !== null) {
			$output->writeln($this->l->t('The files of the undone restore are still in %1$s. Delete the folder when you no longer need it.', [$bleibt]));
		}
		return self::SUCCESS;
	}

	private function aufraeumen(InputInterface $input, OutputInterface $output): int {
		if (!$this->bestaetigt($input, $output, $this->l->t('Permanently delete the safety copy of the previous Nextcloud? The restore can then no longer be undone.'))) {
			return self::INVALID;
		}
		$this->rueckholung->aufraeumen();
		$output->writeln('<info>' . $this->l->t('The safety copy is deleted.') . '</info>');
		return self::SUCCESS;
	}

	/** --ja allein genügt nicht: Damit laufen auch Skripte, die niemand mitliest */
	private function trotzSchaden(InputInterface $input, OutputInterface $output): bool {
		if ($input->getOption('trotz-schaden') === true) {
			return true;
		}
		if ($input->getOption('ja') === true || !$input->isInteractive()) {
			$output->writeln($this->l->t('To restore it anyway, add --trotz-schaden.'));
			return false;
		}
		return (new QuestionHelper())->ask($input, $output, new ConfirmationQuestion($this->l->t('Restore this damaged backup anyway?') . ' [y/N] ', false)) === true;
	}

	private function bestaetigt(InputInterface $input, OutputInterface $output, string $frage): bool {
		if ($input->getOption('ja') === true) {
			return true;
		}
		if (!$input->isInteractive()) {
			$output->writeln('<error>' . $this->l->t('Add --ja to run this without a question.') . '</error>');
			return false;
		}
		return (new QuestionHelper())->ask($input, $output, new ConfirmationQuestion($frage . ' [y/N] ', false)) === true;
	}

	/** Kennung der zurückgenommenen Rückholung, null = die letzte ist nicht zurückgenommen */
	private function zurueckgenommen(): ?string {
		try {
			$p = $this->rueckholung->protokoll();
			$p->laden();
			return $p->text('zustand') === Umschalter::ZURUECKGENOMMEN ? $p->text('lauf') : null;
		} catch (GanzFehler) {
			return null;
		}
	}

	/**
	 * Nach einem Fehler sagen, wie es weitergeht
	 *
	 * @param string|null $vorher was schon vor diesem Aufruf zurückgenommen war: Damit hat der Fehler nichts zu tun
	 */
	private function lageNennen(OutputInterface $output, ?string $vorher): void {
		try {
			$p = $this->rueckholung->protokoll();
			$p->laden();
			$zustand = $p->text('zustand');
		} catch (GanzFehler) {
			return;
		}
		if ($zustand === Umschalter::VORBEREITEN) {
			$output->writeln($this->l->t('Your Nextcloud is unchanged and running. Continue with --fortsetzen or discard with --zurueck.'));
		} elseif ($zustand === Umschalter::ZURUECKGENOMMEN) {
			if ($p->text('lauf') !== $vorher) {
				$output->writeln($this->l->t('The previous Nextcloud is back.'));
			}
		} elseif (Umschalter::offen($zustand)) {
			$output->writeln($this->l->t('The restore stopped while swapping. To continue it, run the first command. To bring back the previous Nextcloud, run the second one.'));
			$output->writeln(['  ' . $this->rueckholung->rettung('--fortsetzen'), '  ' . $this->rueckholung->rettung('--zurueck')], OutputInterface::OUTPUT_RAW);
		}
	}
}
