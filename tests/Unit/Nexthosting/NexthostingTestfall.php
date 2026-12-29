<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Nexthosting;

use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Nexthosting\Ablagefach;
use OCA\Komplettsicherung\Nexthosting\Antworten;
use OCA\Komplettsicherung\Nexthosting\Basis;
use OCA\Komplettsicherung\Nexthosting\Client;
use OCA\Komplettsicherung\Nexthosting\Fehlertexte;
use OCA\Komplettsicherung\Nexthosting\Kopplungen;
use OCA\Komplettsicherung\Nexthosting\Meldungen;
use OCA\Komplettsicherung\Nexthosting\Merker;
use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;
use OCA\Komplettsicherung\Nexthosting\Sperre;
use OCA\Komplettsicherung\Nexthosting\Standabfrage;
use OCA\Komplettsicherung\Nexthosting\Uebernahme;
use OCA\Komplettsicherung\Nexthosting\Uebersicht;
use OCA\Komplettsicherung\Nexthosting\Verbinden;
use OCA\Komplettsicherung\Nexthosting\Verwaltung;
use OCA\Komplettsicherung\Oberflaeche\Alleingang;
use OCA\Komplettsicherung\Tests\Unit\Ziel\ZielTestfall;
use OCA\Komplettsicherung\Ziel\Fehlertexte as Zieltexte;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\Zielarten;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\Zielpruefung;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Defaults;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/** Baut alle Klassen der Verbindung über Attrappen von Nextcloud; Einstellungen, Ziel und Uhr liegen in Eigenschaften. */
abstract class NexthostingTestfall extends ZielTestfall {
	protected const KOPPLUNG = '0123456789abcdef0123456789abcdef';
	protected const TOKEN = 'nhs_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
	protected const GEHEIM = 'sehr-geheimer-schluessel';
	protected const CODE = 'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC';
	protected const KONTO = 'er…@beispiel.de';
	protected const BROWSER = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

	protected int $jetzt = 1798000000;
	/** @var array<string, string> */
	protected array $einstellungen = [];
	/** @var array<string, mixed>|null */
	protected ?array $ziel = null;
	/** @var list<array<string, mixed>> */
	protected array $gespeichert = [];
	protected bool $probeGut = true;
	/** @var \Closure(): void|null geschieht, während die Probe läuft */
	protected ?\Closure $beiProbe = null;
	/** Eine Sicherung oder Rückholung läuft gerade */
	protected bool $laufOffen = false;
	/** @var list<bool> bei jedem Schreiben oder Löschen des Ziels: War es gegen Läufe gesperrt? */
	protected array $gesichertGeschrieben = [];
	private bool $allein = false;
	protected bool $gesperrt = false;
	protected bool $entschluesselbar = true;
	protected string $basisadresse = '';
	protected string $rueckadresse = 'https://cloud.example.org/index.php/apps/komplettsicherung/nexthosting/zurueck';
	/** @var list<string> „+art“ gemeldet, „-art“ zurückgenommen */
	protected array $gemeldet = [];
	/** @var list<array{0: int, 1?: string, 2?: array<string, string>}|\Throwable> */
	protected array $antworten = [];
	private ?string $unerwartet = null;

	protected Verbinden $verbinden;
	protected Verwaltung $verwaltung;
	protected Standabfrage $standabfrage;
	protected Uebersicht $uebersicht;
	protected Merker $merker;
	protected Uebernahme $uebernahme;
	protected Kopplungen $kopplungen;
	protected Meldungen $meldungen;

	protected function setUp(): void {
		$zeit = $this->createStub(ITimeFactory::class);
		$zeit->method('getTime')->willReturnCallback(fn (): int => $this->jetzt);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $_app, string $name): string => $this->einstellungen[$name] ?? '');
		$config->method('setValueString')->willReturnCallback(function (string $_app, string $name, string $wert, bool $lazy, bool $sensitive): bool {
			self::assertTrue($lazy && $sensitive);
			$this->einstellungen[$name] = $wert;
			return true;
		});
		$config->method('deleteKey')->willReturnCallback(function (string $_app, string $name): void {
			unset($this->einstellungen[$name]);
		});
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $text): string => strrev(base64_encode($text)));
		$crypto->method('decrypt')->willReturnCallback(fn (string $text): string => $this->entschluesselbar ? (string)base64_decode(strrev($text)) : throw new \RuntimeException('HMAC does not match.'));
		$locks = $this->createStub(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (): void {
			if ($this->gesperrt) {
				throw new LockedException('komplettsicherung/nexthosting');
			}
			$this->gesperrt = true;
		});
		$locks->method('releaseLock')->willReturnCallback(function (): void {
			$this->gesperrt = false;
		});
		$system = $this->createStub(IConfig::class);
		$system->method('getSystemValueString')->willReturnCallback(fn (string $name, string $vorgabe = ''): string => $name === Basis::EINSTELLUNG ? $this->basisadresse : $vorgabe);
		$url = $this->createStub(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturnCallback(fn (): string => $this->rueckadresse);
		$defaults = $this->createStub(Defaults::class);
		$defaults->method('getName')->willReturn("Cloud der\n Praxis");
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.0.0');
		$sprachen = $this->createStub(IFactory::class);
		$sprachen->method('findLanguage')->willReturn('de_DE');

		$basis = new Basis($system);
		$client = new Client($this->dienst(), $basis);
		$pruefer = new Antworten($basis);
		$fach = new Ablagefach($config, $crypto);
		$sperre = new Sperre($locks, $config);
		$texte = new Fehlertexte($this->l());
		$this->merker = new Merker($fach);
		$this->kopplungen = new Kopplungen($fach, $zeit);
		$this->meldungen = new Meldungen($this->benachrichtigungen(), $this->gruppen(), $this->merker, $zeit);
		$uebernahme = $this->uebernahme = new Uebernahme($this->merker, $this->ziele(), $this->probe(), new Zieltexte($this->l()), $client, $basis, $this->meldungen, $this->alleingang(), $config, $zeit);
		$this->verbinden = new Verbinden($client, $pruefer, $this->kopplungen, $this->merker, $uebernahme, $sperre, $url, $defaults, $apps, $sprachen, $zeit);
		$this->verwaltung = new Verwaltung($client, $pruefer, $this->merker, $this->kopplungen, $uebernahme, $this->meldungen, $sperre, $zeit);
		$this->standabfrage = new Standabfrage($client, $pruefer, $this->merker, $this->meldungen, $sperre, $zeit, $this->createStub(LoggerInterface::class));
		$this->uebersicht = new Uebersicht($this->merker, $this->kopplungen, $uebernahme, $basis, $texte, $zeit, $this->l());
	}

	protected function tearDown(): void {
		self::assertNotContains(false, $this->gesichertGeschrieben, 'Ziel geändert, ohne Läufe auszuschließen');
		self::assertNull($this->unerwartet);
	}

	/** Wie http() aus ZielTestfall, aber Antworten lassen sich nachlegen */
	private function dienst(): IClientService {
		$client = $this->createStub(IClient::class);
		$client->method('request')->willReturnCallback(function (string $methode, string $url, array $optionen): IResponse {
			$this->anfragen[] = ['methode' => $methode, 'url' => $url, 'optionen' => $optionen];
			$a = array_shift($this->antworten);
			if ($a instanceof \Throwable) {
				throw $a;
			}
			if ($a === null) {
				$this->unerwartet = $methode . ' ' . $url;
			}
			$antwort = $this->createStub(IResponse::class);
			$antwort->method('getStatusCode')->willReturn($a[0] ?? 500);
			$antwort->method('getBody')->willReturn($a[1] ?? '');
			$antwort->method('getHeader')->willReturnCallback(static fn (string $name): string => $a[2][$name] ?? '');
			return $antwort;
		});
		$dienst = $this->createStub(IClientService::class);
		$dienst->method('newClient')->willReturn($client);
		return $dienst;
	}

	private function alleingang(): Alleingang {
		$a = $this->createStub(Alleingang::class);
		$a->method('tun')->willReturnCallback(function (\Closure $tun): mixed {
			if ($this->laufOffen) {
				throw new LaufFehler(LaufFehler::BELEGT);
			}
			$vorher = $this->allein;
			$this->allein = true;
			try {
				return $tun();
			} finally {
				$this->allein = $vorher;
			}
		});
		return $a;
	}

	private function ziele(): ZielFabrik {
		$ziele = $this->createStub(ZielFabrik::class);
		$ziele->method('gespeichert')->willReturnCallback(fn (): ?array => $this->ziel);
		$ziele->method('entwurf')->willReturnCallback(fn (): Speicherziel => $this->createStub(Speicherziel::class));
		$ziele->method('speichern')->willReturnCallback(function (string $art, array $eingaben): void {
			self::assertSame(Zielarten::S3, $art);
			$this->gespeichert[] = $eingaben;
			$this->gesichertGeschrieben[] = $this->allein;
			unset($eingaben['geheimer_schluessel']);
			$this->ziel = ['art' => $art, 'werte' => $eingaben, 'gesetzt' => ['geheimer_schluessel' => true], 'fingerabdruck' => '', 'hinweise' => []];
		});
		$ziele->method('vergessen')->willReturnCallback(function (): void {
			$this->gesichertGeschrieben[] = $this->allein;
			$this->ziel = null;
		});
		return $ziele;
	}

	private function probe(): Zielpruefung {
		$probe = $this->createStub(Zielpruefung::class);
		$probe->method('pruefen')->willReturnCallback(function (): array {
			if ($this->beiProbe !== null) {
				($this->beiProbe)();
			}
			return [
				'gut' => $this->probeGut,
				'schritte' => [['schritt' => 'schreiben', 'titel' => 'Write a file', 'ergebnis' => $this->probeGut ? 'gut' : 'fehler', 'code' => $this->probeGut ? '' : 'verbindung', 'text' => '', 'server' => '']],
			];
		});
		return $probe;
	}

	protected function benachrichtigungen(): IManager {
		$manager = $this->createStub(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$n = $this->createStub(INotification::class);
			$art = '';
			foreach (['setApp', 'setUser', 'setDateTime', 'setSubject'] as $m) {
				$n->method($m)->willReturnSelf();
			}
			$n->method('setObject')->willReturnCallback(static function (string $_typ, string $id) use ($n, &$art): INotification {
				$art = $id;
				return $n;
			});
			$n->method('getObjectId')->willReturnCallback(static function () use (&$art): string {
				return $art;
			});
			return $n;
		});
		$manager->method('notify')->willReturnCallback(function (INotification $n): void {
			$this->gemeldet[] = '+' . $n->getObjectId();
		});
		$manager->method('markProcessed')->willReturnCallback(function (INotification $n): void {
			$this->gemeldet[] = '-' . $n->getObjectId();
		});
		return $manager;
	}

	protected function gruppen(): IGroupManager {
		$nutzer = [];
		foreach (['admin' => true, 'ausgeschieden' => false] as $name => $an) {
			$u = $this->createStub(IUser::class);
			$u->method('getUID')->willReturn($name);
			$u->method('isEnabled')->willReturn($an);
			$nutzer[] = $u;
		}
		$gruppe = $this->createStub(IGroup::class);
		$gruppe->method('getUsers')->willReturn($nutzer);
		$gruppen = $this->createStub(IGroupManager::class);
		$gruppen->method('get')->willReturn($gruppe);
		return $gruppen;
	}

	/** @param array<string, mixed> $mehr */
	protected static function json(array $mehr): string {
		return (string)json_encode($mehr);
	}

	/** @return array{0: int, 1: string} */
	protected static function anfrageGut(string $kopplung = self::KOPPLUNG): array {
		return [201, self::json(['ok' => true, 'kopplung' => $kopplung, 'adresse' => 'https://nexthosting.net/nextcloud-verbinden/' . $kopplung, 'gueltig_bis' => '2026-12-30T10:00:00Z'])];
	}

	/**
	 * @param array<string, mixed> $mehr
	 * @return array{0: int, 1: string}
	 */
	protected static function abholenGut(array $mehr = []): array {
		return [200, self::json($mehr + ['ok' => true, 'token' => self::TOKEN, 'endpunkt' => 'https://s3.nexthosting.net', 'region' => 'eu-central', 'pfad_stil' => true,
			'bereich' => '10005-nextcloud-cloud-example-17', 'access_key' => 'SCHLUESSEL1', 'secret_key' => self::GEHEIM, 'neuer_bereich' => true, 'konto' => self::KONTO,
			'speicher' => ['paket_bytes' => 1000, 'belegt_bytes' => 0, 'papierkorb_bytes' => 0, 'frei_bytes' => 1000]])];
	}

	/**
	 * @param array<string, mixed> $verbindung
	 * @param array<string, mixed> $vertrag
	 * @param array<string, mixed>|null $speicher
	 * @return array{0: int, 1: string}
	 */
	protected static function standGut(array $verbindung = [], array $vertrag = [], ?array $speicher = ['paket_bytes' => 1000, 'belegt_bytes' => 100, 'papierkorb_bytes' => 5, 'frei_bytes' => 900]): array {
		return [200, self::json(['ok' => true,
			'verbindung' => $verbindung + ['status' => 'verbunden', 'grund' => null, 'bereich' => 'x', 'bereich_vorhanden' => true, 'schluessel_gueltig' => true, 'belegt_bytes' => 42, 'konto' => self::KONTO],
			'speicher' => $speicher,
			'vertrag' => $vertrag + ['status' => 'aktiv', 'endet_am' => null, 'zahlung_offen_seit' => null],
			'adressen' => ['vergroessern' => 'https://nexthosting.net/account/product/7/rescale', 'verbindungen' => 'https://nexthosting.net/account/nextcloud-verbindungen', 'bezahlen' => null]])];
	}

	/** @return array{0: int, 1: string, 2: array<string, string>} */
	protected static function fehler(int $status, string $code, string $warten = ''): array {
		return [$status, self::json(['ok' => false, 'fehler' => $code, 'text' => 'Text']), $warten === '' ? [] : ['Retry-After' => $warten]];
	}

	/** Klick auf „Verbinden“ → state, der im Browser zurückkommt */
	protected function starten(string $nutzer = 'admin', string $browser = self::BROWSER, string $kopplung = self::KOPPLUNG): string {
		$this->antworten[] = self::anfrageGut($kopplung);
		$this->verbinden->starten($nutzer, $browser);
		return (string)$this->gesendet()['state'];
	}

	/** Fertig verbunden */
	protected function verbunden(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		self::assertTrue($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
		$this->klick();
		self::assertSame('verbunden', $this->merker->ergebnis()['code'] ?? null);
		self::assertSame(['+verbunden'], $this->gemeldet);
		$this->gemeldet = [];
		$this->anfragen = [];
		$this->gespeichert = [];
	}

	/** Klick auf „Ja, das ist mein Konto“ */
	protected function klick(string $nutzer = 'admin', string $browser = self::BROWSER): void {
		$this->verbinden->bestaetigen($this->kennung(), $nutzer, $browser);
	}

	/** Zustimmung mit Passwort */
	protected function uebernehmen(bool $ersetzen = false): void {
		$this->verbinden->uebernehmen($this->kennung(), $ersetzen);
	}

	private function kennung(): string {
		return $this->merker->wartend()['verbindung']['id'] ?? '';
	}

	/** @return array<string, mixed> Körper der letzten Anfrage */
	protected function gesendet(): array {
		$letzte = end($this->anfragen);
		self::assertIsArray($letzte);
		return (array)json_decode((string)$letzte['optionen']['body'], true);
	}

	/** @return list<string> Endpunkte in der Reihenfolge der Aufrufe */
	protected function wege(): array {
		return array_map(static fn (array $a): string => basename($a['url']), $this->anfragen);
	}

	protected function nhFehler(string $code, callable $tun): NexthostingFehler {
		try {
			$tun();
		} catch (NexthostingFehler $e) {
			self::assertSame($code, $e->getMessage(), $e->technik());
			return $e;
		}
		self::fail('kein NexthostingFehler, erwartet: ' . $code);
	}
}
