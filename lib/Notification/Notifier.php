<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Notification;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Texte der Benachrichtigungen aus Melder.
 *
 * @psalm-api
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Complete Backup');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getObjectType() !== Melder::OBJEKT) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		switch ($notification->getSubject()) {
			case Melder::GESCHEITERT:
				$notification->setParsedSubject($l->t('Complete Backup: the backup failed'));
				$notification->setParsedMessage(Fehlertext::text($l, (string)($p['grund'] ?? '')));
				break;
			case Melder::UEBERFAELLIG:
				$notification->setParsedSubject($l->t('Complete Backup: no complete backup for more than 48 hours'));
				$notification->setParsedMessage($l->t('Check the overview of the backups and whether background jobs run through system cron.'));
				break;
			case Melder::PRUEFUNG:
				$notification->setParsedSubject($l->n('Complete Backup: the check found %n error', 'Complete Backup: the check found %n errors', (int)($p['fehler'] ?? 0)));
				$notification->setParsedMessage($l->t('Data in the storage is missing or damaged. The next backup reads all files again and replaces what it can. Older backups may stay incomplete.'));
				break;
			case Melder::SPEICHER:
				$notification->setParsedSubject($l->t('Complete Backup: the storage is %1$s %% full', [(string)($p['prozent'] ?? 0)]));
				$notification->setParsedMessage($l->t('When it is full, no new backups can be made. Get more storage or keep fewer backups.'));
				break;
			case Melder::GESPERRT:
				$notification->setParsedSubject($l->t('Complete Backup: the storage is locked'));
				$notification->setParsedMessage($l->t('The provider has locked the storage. No backups are made until it is unlocked.'));
				break;
			case Melder::ANDERER_SERVER:
				$name = (string)($p['name'] ?? '');
				$notification->setParsedSubject($l->t('Complete Backup: this server makes no backups'));
				$getrennt = ($p['getrennt'] ?? false) === true;
				$notification->setParsedMessage(Fehlertext::andererServer($l, $name) . ' ' . ($getrennt ? Fehlertext::neuVerbinden($l) : Fehlertext::nurLesen($l) . ' ' . Fehlertext::uebernehmen($l)));
				break;
			case Melder::SCHUTZ_GESENKT:
				$notification->setParsedSubject($l->t('Complete Backup: the settings now protect your backups less'));
				$notification->setParsedMessage(implode(' ', array_filter([
					$l->t('%1$s has changed the settings.', [(string)($p['wer'] ?? '')]),
					($p['zeitplan'] ?? false) === true ? '' : $l->t('The daily backup is switched off.'),
					($p['nur_anhaengen'] ?? false) === true ? ''
						: $l->t('Backups kept now: daily %1$s, weekly %2$s, monthly %3$s.', [(string)($p['tage'] ?? 0), (string)($p['wochen'] ?? 0), (string)($p['monate'] ?? 0)]),
					$l->t('If this was not intended, change the settings back and check who has administrator access.'),
				])));
				break;
			case Melder::KOPF_ALT:
				$notification->setParsedSubject($l->t('Complete Backup: an old key file was in the storage'));
				$notification->setParsedMessage($l->t('Someone or something has put back an older version of the file kopf.json. In it, a replaced recovery key or an old password is valid again. If you did not restore the storage yourself, check who has access to it.')
					. ' ' . Fehlertext::schluesselAbgeflossen($l));
				break;
			default:
				throw new UnknownNotificationException();
		}
		$notification->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]));
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}
}
