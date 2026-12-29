<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Notification;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Notification\Notifier;
use OCA\Komplettsicherung\Tests\Unit\Ziel\ZielTestfall;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;

final class NotifierTest extends ZielTestfall {
	/** Die Meldung sagt, wer es war und was jetzt gilt, nicht mehr. */
	public function testWenigerSchutz(): void {
		$sprachen = $this->createStub(IFactory::class);
		$sprachen->method('get')->willReturn($this->l());
		$n = $this->createStub(INotification::class);
		$n->method('getApp')->willReturn(Application::APP_ID);
		$n->method('getObjectType')->willReturn(Melder::OBJEKT);
		$n->method('getSubject')->willReturn(Melder::SCHUTZ_GESENKT);
		$p = ['wer' => 'Anna', 'zeitplan' => true, 'nur_anhaengen' => false, 'tage' => 1, 'wochen' => 0, 'monate' => 3];
		$n->method('getSubjectParameters')->willReturnCallback(static function () use (&$p): array {
			return $p;
		});
		$text = '';
		$n->method('setParsedMessage')->willReturnCallback(static function (string $t) use (&$text, $n): INotification {
			$text = $t;
			return $n;
		});
		$notifier = new Notifier($sprachen, $this->createStub(IURLGenerator::class));
		$notifier->prepare($n, 'de');
		self::assertStringContainsString('Anna', $text);
		self::assertStringContainsString('daily 1, weekly 0, monthly 3', $text);
		self::assertStringNotContainsString('switched off', $text);
		$p = ['zeitplan' => false, 'nur_anhaengen' => true] + $p;
		$notifier->prepare($n, 'de');
		self::assertStringContainsString('switched off', $text);
		self::assertStringNotContainsString('weekly', $text);
	}
}
