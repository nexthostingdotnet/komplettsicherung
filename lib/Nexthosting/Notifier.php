<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Texte der Benachrichtigungen aus Meldungen.
 *
 * @psalm-api
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $sprachen,
		private IURLGenerator $url,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID . '_nexthosting';
	}

	#[\Override]
	public function getName(): string {
		return $this->sprachen->get(Application::APP_ID)->t('Complete Backup: storage from Nexthosting');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getObjectType() !== Meldungen::OBJEKT) {
			throw new UnknownNotificationException();
		}
		$l = $this->sprachen->get(Application::APP_ID, $languageCode);
		$stufe = Feld::text($notification->getSubjectParameters(), 'stufe') ?? '';
		$bis = preg_match('/\Abeendet:(\d{1,11})\z/', $stufe, $t) === 1 ? (int)$t[1] : null;
		[$titel, $text] = match ($notification->getSubject()) {
			Meldungen::VERBUNDEN => [$l->t('Complete Backup: connected to Nexthosting'), $stufe === ''
				? $l->t('Nexthosting did not say which customer account the storage belongs to. If you do not know about this connection, end it in the settings of the app.')
				: $l->t('The storage belongs to the customer account %1$s. If you do not know this account, end the connection in the settings of the app.', [$stufe])],
			Meldungen::GETRENNT => [$l->t('Complete Backup: the connection to Nexthosting has ended'), $stufe === 'speicher'
				? $l->t('No backups are made to this storage any more. Connect again or choose another storage.')
				: $l->t('No backups are made to this storage any more. Connect again or choose another storage. Your backups are not deleted by this.')],
			Meldungen::VERTRAG => $bis !== null ? [$l->t('Complete Backup: the storage contract has ended'), $l->t('No backups are made any more. Your existing backups are kept until %1$s and are then deleted for good. You can resume the storage before then. The link is on the settings page of the app.', [(string)$l->l('date', Meldungen::tag($bis), ['width' => 'long'])])]
				: ($stufe === 'beendet' ? [$l->t('Complete Backup: the storage contract has ended'), $l->t('No backups are made any more. Choose another storage.')]
				: [$l->t('Complete Backup: the storage at Nexthosting is locked'), $l->t('No backups are made until it is unlocked. The usual reason is an unpaid invoice.')]),
			Meldungen::ENDE => [$l->t('Complete Backup: the storage contract ends on %1$s', [(string)$l->l('date', Meldungen::tag((int)$stufe), ['width' => 'long'])]), $l->t('No backups can be made to this storage after that. Choose another storage in time.')],
			Meldungen::PLATZ => [$l->t('Complete Backup: more than %1$s %% of the storage is used', [$stufe]), $l->t('When it is full, no new backups can be made. Get more storage or keep fewer backups.')],
			Meldungen::SCHLUESSEL => [$l->t('Complete Backup: the access key for the storage is no longer valid'), $l->t('No backups are made until you renew the key in the settings of the app.')],
			Meldungen::BEREICH => [$l->t('Complete Backup: the storage area of this Nextcloud no longer exists'), $l->t('It was deleted at Nexthosting. Connect again to create a new one.')],
			default => throw new UnknownNotificationException(),
		};
		return $notification->setParsedSubject($titel)
			->setParsedMessage($text)
			->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]))
			->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}
