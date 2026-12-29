<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Nexthosting;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Controller\NexthostingController;
use OCA\Komplettsicherung\Nexthosting\Fehlertexte;
use OCA\Komplettsicherung\Nexthosting\Meldungen;
use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;
use OCA\Komplettsicherung\Nexthosting\Notifier;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;

/** Zugriffsregeln der Endpunkte und Texte zu jedem Code */
class ControllerTest extends NexthostingTestfall {
	public function testNurAdminsUndPasswortFuerAllesWichtige(): void {
		$wege = [];
		foreach ((new \ReflectionClass(NexthostingController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
			$route = $m->getAttributes(FrontpageRoute::class);
			if ($route === []) {
				continue;
			}
			foreach ([NoAdminRequired::class, PublicPage::class, AuthorizedAdminSetting::class] as $verboten) {
				self::assertSame([], $m->getAttributes($verboten), $m->getName());
			}
			$wege[$m->getName()] = [$route[0]->getArguments()['verb'] . ' ' . $route[0]->getArguments()['url'], $m->getAttributes(PasswordConfirmationRequired::class) !== [], $m->getAttributes(NoCSRFRequired::class) !== []];
		}
		self::assertSame(['zurueck'], array_keys(array_filter($wege, static fn (array $w): bool => $w[2])));
		self::assertSame(['starten', 'nochmal', 'uebernehmen', 'erneuern', 'trennen'], array_keys(array_filter($wege, static fn (array $w): bool => $w[1])));
		self::assertSame('GET /nexthosting/zurueck', $wege['zurueck'][0]);
	}

	public function testJederCodeHatEinenEigenenText(): void {
		$texte = new Fehlertexte($this->l());
		$intern = $texte->text(NexthostingFehler::INTERN);
		self::assertSame($intern, $texte->text('etwas_neues'));
		foreach ((new \ReflectionClass(NexthostingFehler::class))->getConstants() as $code) {
			if (is_string($code) && $code !== NexthostingFehler::INTERN) {
				self::assertNotSame($intern, $texte->text($code), $code);
			}
		}
	}

	public function testBenachrichtigungNenntDenDeutschenTag(): void {
		$sprachen = $this->createStub(IFactory::class);
		$sprachen->method('get')->willReturn($this->l());
		$notifier = new Notifier($sprachen, $this->createStub(IURLGenerator::class));
		$spaet = (string)strtotime('2099-01-31T23:30:00Z');
		foreach ([[Meldungen::VERTRAG, 'beendet:' . $spaet], [Meldungen::ENDE, $spaet]] as [$art, $stufe]) {
			$text = '';
			$n = $this->createStub(INotification::class);
			$n->method('getApp')->willReturn(Application::APP_ID);
			$n->method('getObjectType')->willReturn(Meldungen::OBJEKT);
			$n->method('getSubject')->willReturn($art);
			$n->method('getSubjectParameters')->willReturn(['stufe' => $stufe]);
			foreach (['setLink', 'setIcon'] as $m) {
				$n->method($m)->willReturnSelf();
			}
			foreach (['setParsedSubject', 'setParsedMessage'] as $m) {
				$n->method($m)->willReturnCallback(static function (string $t) use (&$text, $n): INotification {
					$text .= $t . "\n";
					return $n;
				});
			}
			$notifier->prepare($n, 'en');
			self::assertStringContainsString('2099-02-01', $text, $art);
		}
	}

	public function testBenachrichtigungenHabenTexteUndVersprechenKeineFristen(): void {
		$sprachen = $this->createStub(IFactory::class);
		$sprachen->method('get')->willReturn($this->l());
		$url = $this->createStub(IURLGenerator::class);
		$notifier = new Notifier($sprachen, $url);
		foreach ([[Meldungen::VERBUNDEN, self::KONTO], [Meldungen::VERBUNDEN, ''], [Meldungen::GETRENNT, 'getrennt'], [Meldungen::GETRENNT, 'speicher'], [Meldungen::VERTRAG, 'gesperrt'], [Meldungen::VERTRAG, 'beendet'], [Meldungen::VERTRAG, 'beendet:1801440000'], [Meldungen::ENDE, '1801440000'], [Meldungen::PLATZ, '95'], [Meldungen::SCHLUESSEL, 'ungueltig'], [Meldungen::BEREICH, 'geloescht']] as [$art, $stufe]) {
			$n = $this->createMock(INotification::class);
			$n->method('getApp')->willReturn(Application::APP_ID);
			$n->method('getObjectType')->willReturn(Meldungen::OBJEKT);
			$n->method('getSubject')->willReturn($art);
			$n->method('getSubjectParameters')->willReturn(['stufe' => $stufe]);
			$n->method('setLink')->willReturnSelf();
			$n->method('setIcon')->willReturnSelf();
			$n->expects(self::once())->method('setParsedSubject')->with(self::stringStartsWith('Complete Backup: '))->willReturnSelf();
			$n->expects(self::once())->method('setParsedMessage')->with(self::callback(static fn (string $text): bool => preg_match('/guarantee|GDPR|\d+ days|will be deleted/i', $text) === 0
				&& str_contains($text, 'are kept until') === ($stufe === 'beendet:1801440000')
				&& str_contains($text, 'not deleted') === ($stufe === 'getrennt')
				&& str_contains($text, $stufe === self::KONTO ? self::KONTO : '')))->willReturnSelf();
			$notifier->prepare($n, 'en');
		}
	}
}
