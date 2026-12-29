<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\AblageZugang;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Ablage\PackLeser;
use OCA\Komplettsicherung\Ablage\PackSchreiber;
use OCA\Komplettsicherung\Ablage\Wiederholer;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Lauf\DatenbankQuelle;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Migration\Version1000Date20261223000000;
use OCA\Komplettsicherung\Ziel\ZielQuelle;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\ISchemaWrapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Migration\IOutput;
use OCP\Notification\IManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Ganzer Kern ohne Nextcloud: echte Klassen, SQLite im RAM, ein Ziel im RAM und ein Datenverzeichnis in einem Temp-Ordner.
 * neuerProzess() baut alle Objekte neu, wie nach einem Abbruch; Datenbank, Ziel und Dateien bleiben.
 */
abstract class Kerntest extends TestCase {
	protected RamZiel $ziel;
	protected \PDO $pdo;
	protected int $jetzt = 1766500000;
	protected string $wurzel;
	protected string $daten;
	/** @var array<string, mixed> */
	protected array $einstellungen = [];
	/** @var array<string, mixed> */
	protected array $system = [];
	/** Was andere Prozesse inzwischen geändert haben, sieht dieser erst nach clearCache() */
	protected \Closure $beimAuffrischen;
	/** @var array<class-string, object> */
	private array $dienste = [];
	/** @var array<string, \Closure(mixed): mixed> Schlüssel => was stattdessen gespeichert wird, etwa um Grenzen für kleine Testmengen zu senken */
	protected array $beimMerken = [];
	/** Der Anbieter sagt: Eine andere Nextcloud führt die Sicherung weiter */
	protected bool $ersetzt = false;
	private bool $transaktion = false;
	/** @var \WeakMap<\PDO, array<string, \PDOStatement>>|null dieselben Anweisungen kommen tausendfach */
	private ?\WeakMap $vorbereitet = null;
	protected int $dbAufrufe = 0;
	protected int $dbTodBei = 0;
	/** @var list<Event> */
	protected array $ereignisse = [];
	public string $dbInhalt = 'INSERT 1';

	protected function setUp(): void {
		$this->wurzel = Arbeitsspeicher::ordner() . '/ks-' . bin2hex(random_bytes(6));
		$this->daten = $this->wurzel . '/daten';
		foreach (['daten', 'config', 'apps-extra/spielapp', 'server/themes/nh'] as $o) {
			mkdir($this->wurzel . '/' . $o, 0777, true);
		}
		touch($this->daten . '/.ncdata');
		file_put_contents($this->wurzel . '/config/config.php', '<?php $CONFIG = ["secret" => "geheim-im-test"];');
		file_put_contents($this->wurzel . '/apps-extra/spielapp/a.php', '<?php // App');
		file_put_contents($this->wurzel . '/server/themes/nh/thema.css', 'body{}');
		\OC::$SERVERROOT = $this->wurzel . '/server';
		\OC::$configDir = $this->wurzel . '/config/';
		\OC::$APPSROOTS = [['path' => $this->wurzel . '/apps-extra', 'url' => '/a', 'writable' => true]];
		$this->system = ['datadirectory' => $this->daten, 'instanceid' => 'octest', 'dbtype' => 'mysql', 'version' => '35.0.3.1'];
		$this->ziel = new RamZiel();
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->beimAuffrischen = static fn () => null;
		$this->neuerProzess();
	}

	protected function tearDown(): void {
		Wanduhr::richtig();
		$this->dienste = [];
		self::weg($this->wurzel);
	}

	/**
	 * Alles, wie es jetzt ist: Ziel, Datenbank, Einstellungen, Dateien, Uhr. Für Tests, die oft vom selben Punkt ausgehen.
	 *
	 * @return array<string, mixed> für zurueckZu()
	 */
	protected function festhalten(): array {
		$kopie = Arbeitsspeicher::ordner() . '/ks-fest-' . bin2hex(random_bytes(6));
		self::kopieren($this->wurzel, $kopie . '/wurzel');
		$this->pdo->exec("VACUUM INTO '$kopie/db'");
		$werte = [];
		foreach (['wurzel', 'daten', 'jetzt', 'einstellungen', 'system', 'dbInhalt'] as $k) {
			$werte[$k] = $this->$k;
		}
		return ['kopie' => $kopie, 'ziel' => $this->ziel->dateien, 'werte' => $werte];
	}

	/** @param array<string, mixed> $fest aus festhalten(), beliebig oft */
	protected function zurueckZu(array $fest): void {
		if (isset($this->wurzel)) {
			$this->tearDown();
		}
		foreach ($fest['werte'] as $k => $v) {
			$this->$k = $v;
		}
		self::weg($this->wurzel);
		self::kopieren($fest['kopie'] . '/wurzel', $this->wurzel);
		\OC::$SERVERROOT = $this->wurzel . '/server';
		\OC::$configDir = $this->wurzel . '/config/';
		\OC::$APPSROOTS = [['path' => $this->wurzel . '/apps-extra', 'url' => '/a', 'writable' => true]];
		$this->beimAuffrischen ??= static fn () => null;
		$this->ziel = new RamZiel();
		$this->ziel->dateien = $fest['ziel'];
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->pdo->exec("ATTACH '" . $fest['kopie'] . "/db' AS fest");
		foreach ($this->pdo->query("SELECT name FROM fest.sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN) as $t) {
			$this->pdo->exec("INSERT INTO main.$t SELECT * FROM fest.$t");
		}
		$this->pdo->exec('DETACH fest');
		$this->transaktion = false;
		$this->neuerProzess();
	}

	/** @param array<string, mixed> $fest */
	protected static function vergessen(array $fest): void {
		self::weg($fest['kopie']);
	}

	/** Mit denselben Änderungszeiten: Daran erkennt eine Sicherung unveränderte Dateien */
	private static function kopieren(string $von, string $nach): void {
		if (is_link($von)) {
			symlink((string)readlink($von), $nach);
			return;
		}
		if (is_dir($von)) {
			mkdir($nach, 0777, true);
			foreach (array_diff(scandir($von) ?: [], ['.', '..']) as $n) {
				self::kopieren($von . '/' . $n, $nach . '/' . $n);
			}
		} else {
			copy($von, $nach);
		}
		touch($nach, (int)filemtime($von));
		chmod($nach, (int)fileperms($von) & 0777);
	}

	protected static function weg(string $o): void {
		if (is_dir($o) && !is_link($o)) {
			@chmod($o, 0700);
			foreach (scandir($o) ?: [] as $n) {
				if ($n !== '.' && $n !== '..') {
					self::weg($o . '/' . $n);
				}
			}
			rmdir($o);
		} else {
			@unlink($o);
		}
	}

	protected function datei(string $pfad, string $inhalt, ?int $zeit = null): void {
		$p = $this->daten . '/' . $pfad;
		if (!is_dir(dirname($p))) {
			mkdir(dirname($p), 0777, true);
		}
		file_put_contents($p, $inhalt);
		touch($p, $zeit ?? time() - 1000);
	}

	/** Alle Objekte neu, sonst bleibt alles */
	protected function neuerProzess(): void {
		foreach ($this->dienste as $d) {
			if ($d instanceof PackSchreiber && !$this->ziel->leben->tot) {
				$d->verwerfen();
			}
		}
		$this->dienste = [];
		$this->ziel->leben = new Leben();
		$this->ziel->todBei = 0;
		$this->ziel->aufrufe = 0;
		$this->dbTodBei = 0;
		$this->dbAufrufe = 0;
		if ($this->transaktion) {
			$this->pdo->rollBack();
			$this->transaktion = false;
		}
		$this->dienste[ZielQuelle::class] = $this->ziel;
		$this->dienste[Wiederholer::class] = new Wiederholer(static function (float $s): void {
		});
		gc_collect_cycles();
	}

	/**
	 * @template T of object
	 * @param class-string<T> $klasse
	 * @return T
	 */
	protected function dienst(string $klasse): object {
		$klasse = [AblageZugang::class => AblageDienst::class, BlockSenke::class => PackSchreiber::class, BlockQuelle::class => PackLeser::class][$klasse] ?? $klasse;
		if (isset($this->dienste[$klasse])) {
			/** @var T */
			return $this->dienste[$klasse];
		}
		if (interface_exists($klasse)) {
			$o = $this->attrappe($klasse);
		} else {
			$teile = [];
			foreach ((new \ReflectionClass($klasse))->getConstructor()?->getParameters() ?? [] as $p) {
				$t = $p->getType();
				if ($t instanceof \ReflectionNamedType && !$t->isBuiltin()) {
					$teile[] = $this->dienst($t->getName());
				} elseif ($p->isDefaultValueAvailable()) {
					$teile[] = $p->getDefaultValue();
				}
			}
			$o = new $klasse(...$teile);
		}
		$this->dienste[$klasse] = $o;
		/** @var T */
		return $o;
	}

	protected function setzen(string $klasse, object $o): void {
		$this->dienste[$klasse] = $o;
	}

	protected function attrappe(string $klasse): object {
		return match ($klasse) {
			ITimeFactory::class => $this->uhr(),
			IDBConnection::class => $this->db(),
			IAppConfig::class => $this->appConfig(),
			IConfig::class => $this->config(),
			ICrypto::class => $this->crypto(),
			DatenbankQuelle::class => new Datenbankattrappe($this),
			IFactory::class => $this->createStub(IFactory::class),
			IEventDispatcher::class => $this->verteiler(),
			IAppManager::class, IGroupManager::class, IManager::class, IUserManager::class, LoggerInterface::class, IRootFolder::class => $this->createStub($klasse),
			default => $this->createStub($klasse),
		};
	}

	/** Merkt sich jedes Ereignis und scheitert dann: Ein kaputter Empfänger darf nichts aufhalten. */
	private function verteiler(): object {
		$v = $this->createStub(IEventDispatcher::class);
		$v->method('dispatchTyped')->willReturnCallback(function (Event $e): void {
			$this->ereignisse[] = $e;
			if ($e instanceof Speicherfehler && $this->ersetzt) {
				$e->begruenden(AblageFehler::ANDERER_SERVER);
			}
			throw new \RuntimeException('Empfänger');
		});
		return $v;
	}

	private function uhr(): object {
		$u = $this->createStub(ITimeFactory::class);
		$u->method('getTime')->willReturnCallback(fn (): int => $this->jetzt);
		return $u;
	}

	private function crypto(): object {
		$c = $this->createStub(ICrypto::class);
		$c->method('encrypt')->willReturnCallback(static fn (string $s): string => strrev($s));
		$c->method('decrypt')->willReturnCallback(static fn (string $s): string => strrev($s));
		return $c;
	}

	private function config(): object {
		$c = $this->createStub(IConfig::class);
		$c->method('getSystemValueString')->willReturnCallback(fn (string $k, string $d = ''): string => (string)($this->system[$k] ?? $d));
		$c->method('getSystemValue')->willReturnCallback(fn (string $k, mixed $d = ''): mixed => $this->system[$k] ?? $d);
		return $c;
	}

	private function appConfig(): object {
		$c = $this->createStub(IAppConfig::class);
		foreach (['String', 'Int', 'Bool', 'Array'] as $art) {
			$c->method('getValue' . $art)->willReturnCallback(fn (string $app, string $k, mixed $d = null): mixed => $this->einstellungen[$app . '/' . $k] ?? $d ?? ['String' => '', 'Int' => 0, 'Bool' => false, 'Array' => []][$art]);
			$c->method('setValue' . $art)->willReturnCallback(function (string $app, string $k, mixed $w): bool {
				$this->ziel->leben->pruefen();
				$this->einstellungen[$app . '/' . $k] = isset($this->beimMerken[$k]) ? ($this->beimMerken[$k])($w) : $w;
				return true;
			});
		}
		$c->method('deleteKey')->willReturnCallback(function (string $app, string $k): void {
			unset($this->einstellungen[$app . '/' . $k]);
		});
		$c->method('clearCache')->willReturnCallback(fn () => ($this->beimAuffrischen)());
		$c->method('getAppInstalledVersions')->willReturn(['files' => '2.0.0']);
		return $c;
	}

	private function db(): object {
		$d = $this->createStub(IDBConnection::class);
		$d->method('executeQuery')->willReturnCallback(fn (string $sql, array $p = []): IResult => $this->ergebnis($this->sql($sql, $p)));
		$d->method('executeStatement')->willReturnCallback(fn (string $sql, array $p = []): int => $this->sql($sql, $p)->rowCount());
		$d->method('insertIgnoreConflict')->willReturnCallback(fn (string $t, array $w): int => $this->sql('INSERT OR IGNORE INTO ' . $t . ' (' . implode(',', array_keys($w)) . ') VALUES (' . implode(',', array_fill(0, count($w), '?')) . ')', array_values($w))->rowCount());
		$d->method('tableExists')->willReturn(false);
		$d->method('getDatabaseProvider')->willReturn('sqlite');
		$d->method('inTransaction')->willReturnCallback(fn (): bool => $this->transaktion);
		$d->method('beginTransaction')->willReturnCallback(function (): void {
			$this->ziel->leben->pruefen();
			$this->pdo->beginTransaction();
			$this->transaktion = true;
		});
		$d->method('commit')->willReturnCallback(function (): void {
			$this->ziel->leben->pruefen();
			$this->pdo->commit();
			$this->transaktion = false;
		});
		$d->method('rollBack')->willReturnCallback(function (): void {
			$this->ziel->leben->pruefen();
			$this->pdo->rollBack();
			$this->transaktion = false;
		});
		return $d;
	}

	private function sql(string $sql, array $p): \PDOStatement {
		$this->ziel->leben->pruefen();
		if (++$this->dbAufrufe === $this->dbTodBei) {
			$this->ziel->leben->sterben();
		}
		$this->vorbereitet ??= new \WeakMap();
		$schon = $this->vorbereitet[$this->pdo] ?? [];
		if (!isset($schon[$sql])) {
			$schon[$sql] = $this->pdo->prepare(str_replace('*PREFIX*', '', $sql));
			$this->vorbereitet[$this->pdo] = $schon;
		}
		$s = $schon[$sql];
		$s->execute(array_values($p));
		return $s;
	}

	private function ergebnis(\PDOStatement $s): IResult {
		// Ganz lesen wie ein gepuffertes Ergebnis; Zahlen als Text wie bei MySQL
		$zeilen = array_map(static fn (array $z): array => array_map(static fn (mixed $v): mixed => is_int($v) ? (string)$v : $v, $z), $s->fetchAll());
		$i = 0;
		$r = $this->createStub(IResult::class);
		$r->method('fetch')->willReturnCallback(static function () use ($zeilen, &$i): mixed {
			return $zeilen[$i++] ?? false;
		});
		$r->method('closeCursor')->willReturn(true);
		return $r;
	}

	/** Tabellen aus der echten Migration anlegen */
	protected function tabellen(): void {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(false);
		$tabellen = [];
		$schema->method('createTable')->willReturnCallback(static function (string $n) use (&$tabellen): Tabelle {
			return $tabellen[] = new Tabelle($n);
		});
		(new Version1000Date20261223000000())->changeSchema($this->createStub(IOutput::class), static fn (): ISchemaWrapper => $schema, []);
		foreach ($tabellen as $t) {
			foreach ($t->sql() as $sql) {
				$this->pdo->exec($sql);
			}
		}
	}

	// ---- Bequemes

	/** Englische Texte mit eingesetzten Werten, wie ohne Übersetzung */
	protected function sprachen(): IFactory {
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, $werte = []): string => $werte === [] ? $text : vsprintf($text, (array)$werte));
		$l->method('n')->willReturnCallback(static fn (string $eins, string $viele, int $n, array $werte = []): string => vsprintf(str_replace('%n', (string)$n, $n === 1 ? $eins : $viele), $werte));
		$f = $this->createStub(IFactory::class);
		$f->method('get')->willReturn($l);
		return $f;
	}

	protected function einrichten(): string {
		$text = $this->dienst(AblageDienst::class)->anlegen();
		unset($this->einstellungen['komplettsicherung/notfall_frage']);
		self::assertTrue($this->dienst(AblageDienst::class)->bestaetigt());
		return $text;
	}

	/** @return array<array-key, mixed> Ergebnis eines ganzen Laufs */
	protected function sichere(bool $voll = false): array {
		$id = $this->dienst(Laufdienst::class)->sichern('occ', $voll);
		return $this->zuEnde($id);
	}

	/** @return array<array-key, mixed> */
	protected function zuEnde(int $id): array {
		for ($i = 0; $i < 30; $i++) {
			$lauf = $this->dienst(Laufablage::class)->lesen($id);
			if ($lauf === null || $lauf['beendet'] !== null) {
				break;
			}
			$this->jetzt = max($this->jetzt + 1, $lauf['naechster']);
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		}
		$lauf = $this->dienst(Laufablage::class)->lesen($id);
		self::assertNotNull($lauf);
		self::assertSame('fertig', $lauf['zustand'], 'Fehler: ' . (string)$lauf['fehler']);
		return $lauf['ergebnis'];
	}

	/**
	 * Alle Dateien eines Stands: Pfad => Inhalt.
	 *
	 * @return array<string, string>
	 */
	protected function inhalt(string $stand): array {
		$s = $this->dienst(\OCA\Komplettsicherung\Ablage\Staende::class)->lesen($stand);
		$aus = [];
		foreach ($s['wurzeln'] as $k => $w) {
			$this->sammeln($w['baum'], (string)$k, $aus);
		}
		return $aus;
	}

	/** @param array<string, string> $aus */
	private function sammeln(string $baum, string $pfad, array &$aus): void {
		foreach ($this->dienst(BaumLeser::class)->eintraege($baum) as $e) {
			if ($e['baum'] !== null) {
				$this->sammeln($e['baum'], $pfad . '/' . $e['name'], $aus);
			} elseif ($e['art'] === 'datei') {
				$t = '';
				foreach ($e['bloecke'] as $b) {
					$t .= $this->dienst(PackLeser::class)->holen('d', $b);
				}
				$aus[$pfad . '/' . $e['name']] = $t;
			}
		}
	}
}
