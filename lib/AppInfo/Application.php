<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\AppInfo;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageZugang;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Ablage\PackLeser;
use OCA\Komplettsicherung\Ablage\PackSchreiber;
use OCA\Komplettsicherung\Datenbank\DatenbankSicherung;
use OCA\Komplettsicherung\Event\AblageVergessen;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Lauf\DatenbankQuelle;
use OCA\Komplettsicherung\Nexthosting\Horcher;
use OCA\Komplettsicherung\Nexthosting\Notifier as NexthostingNotifier;
use OCA\Komplettsicherung\Notification\Notifier;
use OCA\Komplettsicherung\Rueckholung\Ganz\AblageStaende;
use OCA\Komplettsicherung\Rueckholung\Ganz\StandQuelle;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielQuelle;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/** @psalm-api */
class Application extends App implements IBootstrap {
	public const APP_ID = 'komplettsicherung';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
		$context->registerNotifierService(NexthostingNotifier::class);
		$context->registerServiceAlias(BlockQuelle::class, PackLeser::class);
		$context->registerServiceAlias(BlockSenke::class, PackSchreiber::class);
		$context->registerServiceAlias(AblageZugang::class, AblageDienst::class);
		$context->registerServiceAlias(ZielQuelle::class, ZielFabrik::class);
		$context->registerServiceAlias(DatenbankQuelle::class, DatenbankSicherung::class);
		$context->registerServiceAlias(StandQuelle::class, AblageStaende::class);
		$context->registerEventListener(Speicherfehler::class, Horcher::class);
		$context->registerEventListener(AblageVergessen::class, Horcher::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
