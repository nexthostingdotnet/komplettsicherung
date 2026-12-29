<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\Schaden;
use OCA\Komplettsicherung\Ablage\Serverkennung;
use OCA\Komplettsicherung\Ablage\Standpruefung;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\DatenbankRueckholung;
use OCA\Komplettsicherung\Datenbank\Dump;
use OCA\Komplettsicherung\Datenbank\Einspielort;
use OCA\Komplettsicherung\Datenbank\Feld;
use OCA\Komplettsicherung\Datenbank\Fremdschluessel;
use OCA\Komplettsicherung\Datenbank\SchemaLeser;
use OCA\Komplettsicherung\Datenbank\Tabelle;
use OCA\Komplettsicherung\Datenbank\Verbindung;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Stoppuhr;
use OCA\Komplettsicherung\Quelle\Eigennamen;
use OCP\App\IAppManager;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Ersetzt diese Nextcloud durch einen Stand aus der Sicherung (Plan 5.3), in einem Prozess.
 *
 * Alles Neue entsteht zuerst neben dem Alten: Dateien in eigenen Ordnern, Tabellen unter eigenen Namen. Erst wenn alles da
 * und geprüft ist, tauscht der Umschalter die Namen. Bis dahin ändert sich an der alten Nextcloud nichts außer dem
 * Wartungsmodus, danach liegt sie vollständig daneben.
 *
 * @psalm-api
 * @psalm-type Hinweis = array{art: string, tabelle: string, spalte?: string, anzahl?: int} spalte und anzahl nur bei ANGEPASST
 */
class GanzRueckholung {
	/** Hinweis: Werte einer Spalte, die diese Datenbank nicht genau fassen kann */
	public const ANGEPASST = 'wert_angepasst';

	private const ANTEIL_RESERVE = 20;
	private const RESERVE = 200 * 1024 * 1024;
	/** So lange darf eine laufende Sicherung noch fertig werden. Eine Zeitscheibe im Hintergrund dauert höchstens 10 Minuten */
	private const WARTEN = 900;
	/** So lange gilt in einem Prozess, dass am Speicher alles da war: Zwischen Frage und Antwort muss es nicht noch einmal nachgesehen werden */
	private const FRISCH = 900;
	/** Dateien, die Nextcloud selbst ins Datenverzeichnis legt */
	private const FEST = ['.ncdata', '.ocdata', '.htaccess', 'index.html', 'index.php'];

	/** @var \Closure(string): void */
	private \Closure $melden;
	private ?Stoppuhr $letzterTakt = null;
	private ?Waechter $waechter = null;
	/** @var array<string, Stoppuhr> Stände, von denen am Speicher eben alles da war */
	private array $da = [];

	public function __construct(
		private ContainerInterface $container,
		private IConfig $config,
		private IAppManager $apps,
		private ICrypto $crypto,
		private VerbindungFabrik $fabrik,
		private IDBConnection $db,
		private Konfig $merker,
		private ICacheFactory $zwischen,
		private LoggerInterface $logger,
	) {
		$this->melden = static function (string $_): void {
		};
	}

	/** @param callable(string): void $melden wird mit dem Namen jedes Schritts gerufen */
	public function beobachten(callable $melden): void {
		$this->melden = $melden(...);
	}

	protected function server(): Server {
		return Server::dieser($this->config->getSystemValueString('datadirectory'), $this->apps->getAppVersion(Application::APP_ID));
	}

	/** Ordner, in dem Nextcloud selbst liegt */
	public function wurzel(): string {
		return $this->server()->wurzel;
	}

	/**
	 * „occ upgrade“ ist gescheitert: Dann lädt Nextcloud keine Apps, und deren Befehle fehlen. Zurück geht es nur mit rettung.php.
	 *
	 * @return string ganzer Befehl, steht auch im Protokoll
	 */
	public function rettungNennen(): string {
		$befehl = $this->rettung('--zurueck');
		$p = $this->protokoll();
		$p->laden();
		$p->merken(['fehler' => 'upgrade', 'rettung' => $befehl]);
		$this->logger->error('Rückholung: occ upgrade ist gescheitert. Die vorige Nextcloud kommt zurück mit: {befehl}', ['app' => Application::APP_ID, 'befehl' => $befehl]);
		return $befehl;
	}

	/** Befehl, der auch dann geht, wenn Nextcloud nicht mehr startet oder im Wartungsmodus feststeckt */
	public function rettung(string $option): string {
		return 'php ' . escapeshellarg(dirname(__DIR__, 3) . '/rettung.php') . ' ' . $option . ' --nextcloud=' . escapeshellarg($this->wurzel());
	}

	public function protokoll(): Protokoll {
		return new Protokoll($this->server()->daten);
	}

	/**
	 * Was würde geschehen, was steht im Weg? Ändert nichts.
	 *
	 * „alter“ und „neuester“ gehören groß vor die Bestätigung: Wer den Speicher in der Hand hat, kann neuere Stände löschen oder verstecken,
	 * und ein neuer Server kann das nicht erkennen. Nur ein Mensch merkt, dass die letzte Sicherung von gestern sein müsste.
	 *
	 * @return array{stand: string, zeit: int, alter: int, neuester: array{id: string, zeit: int, alter: int}|null, neuere_unlesbar: int, sitzungen: int, version: string, server: string, tabellen: int, zeilen: int, groesse: int, platz_noetig: int, platz_frei: int, andere_datenbank: bool, upgrade: bool, genau: bool, vollstaendig: bool, beschaedigt: bool, ungeklaert: bool, ausgelassen: list<string>, probleme: list<array{code: string, stelle: string}>} beschaedigt = am Ziel fehlt etwas davon; starten() verlangt dann $trotzSchaden. ungeklaert = am Ziel fehlt etwas, und noch weiß niemand, ob hiervon. starten() sieht in jedem Fall vorher am Speicher nach
	 * @throws GanzFehler|DatenbankFehler
	 */
	public function vorschau(string $id): array {
		// Nextcloud merkt sich Einstellungen einige Sekunden lang; ob der Stand beschädigt ist, muss von jetzt sein: Darauf stützt sich die Zustimmung
		$this->merker->auffrischen();
		$server = $this->server();
		$stand = $this->stand($id);
		$konfigDatei = new KonfigDatei($server->konfigordner);
		$probleme = [];
		$pruefen = static function (callable $f) use (&$probleme): void {
			try {
				$f();
			} catch (GanzFehler|DatenbankFehler $e) {
				$probleme[] = ['code' => $e->getMessage(), 'stelle' => $e->stelle()];
			}
		};
		$pruefen(fn () => $this->fabrik->pruefen());
		$von = $stand['version'];
		$pruefen(static function () use ($von, $server, $stand): void {
			if (preg_match('/^\d+(\.\d+){2,3}$/D', $von) !== 1) {
				throw new GanzFehler(GanzFehler::STAND, 'nextcloud_version');
			}
			if (version_compare($server->version, $von) < 0) {
				throw new GanzFehler(GanzFehler::SERVER_AELTER, $von);
			}
			if ((int)$server->version - (int)$von > 1) {
				throw new GanzFehler(GanzFehler::SERVER_ZU_NEU, $von);
			}
			if (version_compare($server->appVersion, $stand['app_version']) < 0) {
				throw new GanzFehler(GanzFehler::APP_AELTER, $stand['app_version']);
			}
		});
		$pruefen(static function () use ($konfigDatei): void {
			if (!$konfigDatei->schreibbar() || ($konfigDatei->lesen()['config_is_read_only'] ?? false) === true) {
				throw new GanzFehler(GanzFehler::KONFIG_SCHREIBEN);
			}
		});
		$ausgelassen = [];
		$pruefen(function () use ($stand, $konfigDatei, &$ausgelassen): void {
			$ausgelassen = $this->konfig($stand, $konfigDatei)['ausgelassen'];
		});
		$pruefen(fn () => $this->eingehaengtes($server));
		$dump = null;
		$pruefen(function () use ($stand, &$dump): void {
			$dump = Dump::lesen($this->bloecke(), $stand['datenbank']);
		});
		$noetig = $stand['groesse'] + ($this->fabrik->art() === Verbindung::SQLITE ? 2 * ($dump?->bytes() ?? 0) : 0);
		$noetig += intdiv($noetig, self::ANTEIL_RESERVE) + self::RESERVE;
		$frei = @disk_free_space($server->daten);
		$frei = $frei === false ? -1 : (int)$frei;
		$pruefen(static function () use ($frei, $noetig): void {
			if ($frei >= 0 && $frei < $noetig) {
				throw new GanzFehler(GanzFehler::PLATZ);
			}
		});
		$schaden = $this->merker->standBeschaedigt($id);
		$lage = self::neuester($this->staende()->liste(), time());
		return [
			'stand' => $id,
			'zeit' => $stand['zeit'],
			'alter' => max(0, time() - $stand['zeit']),
			'neuester' => $lage['neuester'],
			'neuere_unlesbar' => $lage['neuere_unlesbar'],
			'sitzungen' => $dump?->inhalte['authtoken']['zeilen'] ?? 0,
			'version' => $von,
			'server' => $server->version,
			'tabellen' => count($dump?->tabellen ?? []),
			'zeilen' => $dump?->zeilen() ?? 0,
			'groesse' => $stand['groesse'],
			'platz_noetig' => $noetig,
			'platz_frei' => $frei,
			'andere_datenbank' => $dump !== null && $dump->art !== $this->fabrik->art(),
			'upgrade' => $von !== $server->version,
			'genau' => $stand['genau'],
			'vollstaendig' => $stand['vollstaendig'],
			'beschaedigt' => $schaden === true,
			'ungeklaert' => $schaden === null,
			'ausgelassen' => $ausgelassen,
			'probleme' => $probleme,
		];
	}

	/**
	 * Der neueste lesbare Stand und wie viele unlesbare noch neuer sind. Stände aus der Zukunft zählen nicht.
	 *
	 * @param list<array<string, mixed>> $liste aus StandQuelle::liste()
	 * @return array{neuester: array{id: string, zeit: int, alter: int}|null, neuere_unlesbar: int}
	 */
	public static function neuester(array $liste, int $jetzt): array {
		$neuester = null;
		$unlesbar = [];
		foreach ($liste as $s) {
			$zeit = Feld::zahlOderNull($s, 'zeit') ?? 0;
			if (($s['zukunft'] ?? false) === true) {
				continue;
			}
			if (($s['lesbar'] ?? true) !== true) {
				$unlesbar[] = $zeit;
			} elseif ($neuester === null || $zeit > $neuester['zeit']) {
				$neuester = ['id' => Feld::textOderNull($s, 'id') ?? '', 'zeit' => $zeit, 'alter' => max(0, $jetzt - $zeit)];
			}
		}
		$ab = $neuester['zeit'] ?? 0;
		return ['neuester' => $neuester, 'neuere_unlesbar' => count(array_filter($unlesbar, static fn (int $z): bool => $z > $ab))];
	}

	/**
	 * @param bool $alleAbmelden alle Sitzungen und App-Passwörter aus der Sicherung verwerfen. Ohne das gelten auch solche wieder, die seit
	 *                           der Sicherung widerrufen wurden.
	 * @param bool $trotzSchaden der Admin hat gesehen, dass der Stand beschädigt ist, und will ihn trotzdem
	 * @return array{luecken: int, upgrade: bool, ausgelassen: list<string>, hinweise: list<Hinweis>, sitzungen: int, abgemeldet: bool, besitz: bool}
	 * @throws GanzFehler|DatenbankFehler|\Exception
	 */
	public function starten(string $id, bool $alleAbmelden = false, bool $trotzSchaden = false): array {
		$p = $this->protokoll();
		$p->sperren();
		$halt = null;
		try {
			self::frei($p);
			$halt = $this->laufSperren($p);
			$this->pruefenMelden($p);
			$v = $this->vorschau($id);
			if ($v['probleme'] !== []) {
				throw new GanzFehler($v['probleme'][0]['code'], $v['probleme'][0]['stelle']);
			}
			$this->schadenPruefen($id, $trotzSchaden);
			$server = $this->server();
			$konfig = new KonfigDatei($server->konfigordner);
			foreach (['luecken.txt', 'config-neu.php', 'config-vorher.php'] as $rest) {
				$p->entfernen($rest);
			}
			$alt = $konfig->lesen();
			if (isset($alt['maintenance'])) {
				$alt['maintenance'] = false;
			}
			$p->ablegen('config-vorher.php', KonfigDatei::text($alt));
			$lauf = bin2hex(random_bytes(4));
			$name = Eigennamen::kennung($lauf);
			$ordner = [$server->daten . '/komplettsicherung-neu-' . $name];
			if ($server->apps !== null) {
				$ordner[] = $server->apps . '/.komplettsicherung-neu-' . $name;
			}
			if (is_writable($server->wurzel . '/themes')) {
				$ordner[] = $server->wurzel . '/themes/.komplettsicherung-neu-' . $name;
			}
			$p->anfangen(['format' => Protokoll::FORMAT, 'zustand' => Umschalter::VORBEREITEN, 'lauf' => $lauf, 'name' => $name, 'stand' => $id, 'begonnen' => time(),
				'ordner_neu' => $ordner, 'alle_abmelden' => $alleAbmelden, 'trotz_schaden' => $trotzSchaden]);
			return $this->arbeiten($p, $server);
		} catch (\Throwable $e) {
			if (!Umschalter::offen($p->text('zustand'))) {
				// Noch vor dem ersten Schritt gescheitert: Die Verwaltungsseite erfährt es sonst nie
				$p->merken(['fehler' => GanzFehler::kennung($e), 'stand' => $id]);
			}
			throw $e;
		} finally {
			$halt?->freigeben();
			$p->freigeben();
		}
	}

	/** @throws GanzFehler OFFEN oder UMGESCHALTET */
	private static function frei(Protokoll $p): void {
		if (Umschalter::offen($p->text('zustand'))) {
			throw new GanzFehler(GanzFehler::OFFEN);
		}
		if ($p->text('zustand') === Umschalter::FERTIG) {
			// Sicherheitskopien der vorigen Rückholung erst nach --aufraeumen überschreiben
			throw new GanzFehler(GanzFehler::UMGESCHALTET);
		}
	}

	private function pruefenMelden(Protokoll $p): void {
		$p->merken(['schritt' => 'pruefen', 'fortschritt' => []]);
		($this->melden)('pruefen');
	}

	/**
	 * Die Laufsperre muss schon gehalten sein.
	 *
	 * @throws GanzFehler SCHADEN
	 */
	private function schadenPruefen(string $id, bool $trotzSchaden): void {
		if (!$trotzSchaden && $this->beschaedigt($id)) {
			throw new GanzFehler(GanzFehler::SCHADEN);
		}
	}

	/** Bekannter Schaden zählt sofort. Sonst wird am Speicher nachgesehen, auch wenn dieser Server von keinem weiß. */
	private function beschaedigt(string $id): bool {
		// Was dieser Prozess früher gelesen hat, gilt nicht: Die Prüfung kann in einem anderen gelaufen sein
		$this->merker->auffrischen();
		$bekannt = $this->merker->standBeschaedigt($id);
		if ($bekannt === true) {
			return true;
		}
		if ($bekannt === false && isset($this->da[$id]) && $this->da[$id]->vergangen() < self::FRISCH) {
			return false;
		}
		return $this->nachsehen($id, $bekannt === null);
	}

	/**
	 * Vor der Frage an den Admin am Speicher nachsehen, ob von diesem Stand alles da ist. Liest nur die Auflistung und seine Verzeichnisse,
	 * nicht die Dateien.
	 *
	 * @return bool true = beschädigt
	 * @throws GanzFehler|DatenbankFehler|\Exception
	 */
	public function klaeren(string $id): bool {
		$p = $this->protokoll();
		$p->sperren();
		$halt = null;
		try {
			self::frei($p);
			$halt = $this->laufSperren($p);
			($this->melden)('pruefen');
			return $this->beschaedigt($id);
		} finally {
			$halt?->freigeben();
			$p->freigeben();
		}
	}

	/** Die Laufsperre muss schon gehalten sein */
	private function nachsehen(string $id, bool $schadenBekannt): bool {
		if ($schadenBekannt) {
			($this->melden)('schaden');
		}
		try {
			/** @var mixed $pruefung */
			$pruefung = $this->container->get(Standpruefung::class);
		} catch (ContainerExceptionInterface) {
			throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		}
		if (!$pruefung instanceof Standpruefung) {
			throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		}
		unset($this->da[$id]);
		$beginn = new Stoppuhr();
		if ($pruefung->fehltEtwas($id, $this->staende()->lesen($id))) {
			return true;
		}
		$this->da[$id] = $beginn;
		return false;
	}

	/** Erst beim Holen aufgefallen, etwa ein gekipptes Bit: Die nächste Frage nach diesem Stand soll es schon wissen */
	private function schadenMerken(string $id, AblageFehler $e): void {
		if (!in_array($e->getMessage(), [AblageFehler::BLOCK_FEHLT, AblageFehler::BESCHAEDIGT], true)) {
			return;
		}
		try {
			/** @var mixed $schaden */
			$schaden = $this->container->get(Schaden::class);
		} catch (ContainerExceptionInterface) {
			return;
		}
		if ($schaden instanceof Schaden) {
			$schaden->beimLesen($e);
			if (!$this->merker->schadenOffen()) {
				$schaden->melden();
			}
			if ($this->merker->standBeschaedigt($id) !== true) {
				$this->merker->standBeschaedigtMerken($id, true);
			}
		}
	}

	protected function geduld(): int {
		return self::WARTEN;
	}

	/** Worauf gewartet wird und woran es scheitert, steht auch im Protokoll: Die Verwaltungsseite erfährt es nur von dort. */
	private function laufSperren(Protokoll $p): Laufsperre {
		$s = new Laufsperre();
		try {
			$s->nehmen($this->server()->daten, $this->config->getSystemValueString('instanceid'), $this->geduld(), function () use ($p): void {
				$p->merken(['schritt' => 'warten', 'fortschritt' => []]);
				($this->melden)('warten');
			});
		} catch (GanzFehler $e) {
			$p->merken(['fehler' => $e->getMessage()]);
			throw $e;
		}
		return $s;
	}

	/**
	 * Abgebrochene Rückholung zu Ende bringen
	 *
	 * @param bool $trotzSchaden wie bei starten(), falls der Schaden erst seitdem bekannt ist
	 * @return array{luecken: int, upgrade: bool, ausgelassen: list<string>, hinweise: list<Hinweis>, sitzungen: int, abgemeldet: bool, besitz: bool}
	 */
	public function fortsetzen(bool $trotzSchaden = false): array {
		$p = $this->protokoll();
		$p->sperren();
		$halt = null;
		try {
			$halt = $this->laufSperren($p);
			$zustand = $p->text('zustand');
			if ($zustand === Umschalter::ZURUECK) {
				$this->umschalter($p, $this->server())->zurueck();
				return ['luecken' => 0, 'upgrade' => false, 'ausgelassen' => [], 'hinweise' => [], 'sitzungen' => 0, 'abgemeldet' => false, 'besitz' => false];
			}
			if (!Umschalter::offen($zustand)) {
				throw new GanzFehler(GanzFehler::KEINE_OFFEN);
			}
			if ($trotzSchaden) {
				$p->merken(['trotz_schaden' => true]);
			}
			return $this->arbeiten($p, $this->server());
		} finally {
			$halt?->freigeben();
			$p->freigeben();
		}
	}

	/** @return string|null Ordner mit den zurückgenommenen Dateien, wenn schon damit gearbeitet wurde */
	public function zurueck(): ?string {
		$p = $this->protokoll();
		$p->sperren();
		$halt = null;
		try {
			$halt = $this->laufSperren($p);
			return $this->umschalter($p, $this->server())->zurueck();
		} finally {
			$halt?->freigeben();
			$p->freigeben();
		}
	}

	public function aufraeumen(): void {
		$p = $this->protokoll();
		$p->sperren();
		try {
			$this->umschalter($p, $this->server())->aufraeumen();
		} finally {
			$p->freigeben();
		}
	}

	private function umschalter(Protokoll $p, Server $server): Umschalter {
		return new Umschalter($this->fabrik, new KonfigDatei($server->konfigordner), $p, function (string $s) use ($p): void {
			$p->merken(['schritt' => $s]);
			($this->melden)($s);
		}, function (): void {
			$this->db->close();
		});
	}

	/** @return array{luecken: int, upgrade: bool, ausgelassen: list<string>, hinweise: list<Hinweis>, sitzungen: int, abgemeldet: bool, besitz: bool} */
	private function arbeiten(Protokoll $p, Server $server): array {
		$umschalter = $this->umschalter($p, $server);
		$zustand = $p->text('zustand');
		if ($zustand === Umschalter::VORBEREITEN) {
			try {
				$this->pruefenMelden($p);
				$this->schadenPruefen($p->text('stand'), ($p->alles()['trotz_schaden'] ?? false) === true);
				$this->vorbereiten($p, $server);
			} catch (\Throwable $e) {
				// Noch ist nichts getauscht: Die alte Nextcloud läuft weiter, das Vorbereitete bleibt für --fortsetzen
				$p->merken(['fehler' => GanzFehler::kennung($e)]);
				(new KonfigDatei($server->konfigordner))->wartung(false);
				if ($e instanceof AblageFehler) {
					$this->schadenMerken($p->text('stand'), $e);
				}
				throw $e;
			} finally {
				$this->waechter?->entlassen();
				$this->waechter = null;
			}
			$zustand = $p->text('zustand');
		}
		if ($zustand === Umschalter::BEREIT || $zustand === Umschalter::UMSCHALTEN) {
			try {
				$umschalter->hin();
			} catch (\Throwable $e) {
				$this->logger->error('Rückholung: Umschalten fehlgeschlagen, wird zurückgenommen', ['app' => Application::APP_ID, 'code' => GanzFehler::kennung($e), 'art' => $e::class]);
				$umschalter->zurueck();
				throw $e;
			}
			self::zwischenspeicherLeeren($this->zwischen);
		}
		$umschalter->beenden();
		/** @var list<Hinweis> $hinweise */
		$hinweise = $p->feld('hinweise');
		return ['luecken' => Feld::zahlOderNull($p->alles(), 'luecken') ?? 0, 'upgrade' => ($p->alles()['upgrade'] ?? false) === true,
			'ausgelassen' => $p->texte('ausgelassen'), 'hinweise' => $hinweise,
			'sitzungen' => Feld::zahlOderNull($p->alles(), 'sitzungen') ?? 0, 'abgemeldet' => ($p->alles()['alle_abmelden'] ?? false) === true,
			'besitz' => ($p->alles()['besitz'] ?? false) === true];
	}

	private static function zwischenspeicherLeeren(ICacheFactory $z): void {
		try {
			$z->createDistributed()->clear();
			$z->createLocal()->clear();
			$z->createLocking()->clear();
		} catch (\Throwable) {
			// Der Speicher ist nicht erreichbar; durch die neue Kennung passt ohnehin kein alter Eintrag mehr
		}
		if (function_exists('apcu_clear_cache')) {
			apcu_clear_cache();
		}
		if (function_exists('opcache_reset')) {
			@opcache_reset();
		}
	}

	private function vorbereiten(Protokoll $p, Server $server): void {
		$konfig = new KonfigDatei($server->konfigordner);
		$schritt = function (string $s) use ($p): void {
			$p->merken(['schritt' => $s]);
			($this->melden)($s);
		};
		$schritt('wartung');
		$this->waechter = new Waechter($p);
		$this->waechter->aufstellen($server->wurzel);
		$konfig->wartung(true);
		$stand = $this->stand($p->text('stand'));

		$name = $p->text('name');
		$luecken = 0;
		$p->entfernen('luecken.txt');
		$trotzSchaden = ($p->alles()['trotz_schaden'] ?? false) === true;
		$luecke = function (string $pfad, string $grund, ?\Exception $e = null) use ($p, $trotzSchaden, &$luecken): void {
			$luecken++;
			$p->anhaengen('luecken.txt', $grund . "\t" . addcslashes($pfad, "\0..\37\177"));
			if ($grund !== DateiHolung::BESCHAEDIGT) {
				return;
			}
			$this->schadenMerken($p->text('stand'), $e instanceof AblageFehler ? $e : new AblageFehler(AblageFehler::BESCHAEDIGT));
			if (!$trotzSchaden) {
				// Gleich anhalten und nicht erst vor dem Tauschen: Bis dahin wäre die Nextcloud umsonst im Wartungsmodus. Was schon da ist, bleibt für --fortsetzen
				throw new GanzFehler(GanzFehler::SCHADEN);
			}
		};
		// Nichts still weglassen: Was dieser Server nicht übernimmt, steht in derselben Liste
		$nennen = static function (string $pfad) use ($luecke): void {
			if (basename($pfad) !== '.htaccess') {
				$luecke($pfad, 'ausgelassen');
			}
		};
		$holen = new DateiHolung($this->bloecke(), $this->staende(), $luecke, function (int $dateien, int $bytes) use ($p, $stand): void {
			if ($this->letzterTakt === null || $this->letzterTakt->vergangen() >= 2) {
				$this->letzterTakt = new Stoppuhr();
				$p->merken(['fortschritt' => ['dateien' => $dateien, 'bytes' => $bytes, 'gesamt' => $stand['groesse']]]);
				($this->melden)('takt');
			}
		});
		$tausche = [];

		$schritt('dateien');
		$neu = $server->daten . '/komplettsicherung-neu-' . $name;
		$sqlite = $this->fabrik->art() === Verbindung::SQLITE ? basename($this->fabrik->datei()) : '';
		$holen->holen($stand['daten'], $neu, 'data', function (string $n, bool $ordner) use ($sqlite, $nennen): bool {
			if (!$this->bleibt($n, $ordner, $sqlite)) {
				return true;
			}
			if (!in_array($n, self::FEST, true)) {
				$nennen('data/' . $n);
			}
			return false;
		});
		$m = $this->konfig($stand, $konfig);
		$besitz = $this->besitzWeitergeben($neu, Feld::text($m['konfig'], 'instanceid'));
		$tausche[] = self::tausch($server->daten, $neu, $server->daten . '/komplettsicherung-vorher-' . $name,
			array_values(array_filter(self::namen($server->daten), fn (string $n): bool => !$this->bleibt($n, self::istOrdner($server->daten . '/' . $n), $sqlite))));

		$schritt('apps');
		if ($server->apps !== null && $stand['apps'] !== []) {
			$neu = $server->apps . '/.komplettsicherung-neu-' . $name;
			$fest = [...$server->mitgeliefert(), Application::APP_ID];
			$schon = [];
			self::geschuetzt($neu);
			foreach ($stand['apps'] as $baum) {
				$holen->holen($baum, $neu, 'apps', static function (string $n, bool $ordner) use ($fest, &$schon, $nennen): bool {
					if (in_array($n, $fest, true)) {
						// bringt dieser Server in seiner eigenen Fassung mit
						return false;
					}
					$gut = $ordner && preg_match('/^[a-z0-9_\-]{1,64}$/Di', $n) === 1 && !isset($schon[$n]);
					$schon[$n] = true;
					if (!$gut) {
						$nennen('apps/' . $n);
					}
					return $gut;
				});
			}
			$tausche[] = self::tausch($server->apps, $neu, $server->apps . '/.komplettsicherung-vorher-' . $name, null);
		}

		$schritt('themes');
		$themes = $server->wurzel . '/themes';
		if ($stand['themes'] !== null && is_writable($themes)) {
			$neu = $themes . '/.komplettsicherung-neu-' . $name;
			self::geschuetzt($neu);
			$holen->holen($stand['themes'], $neu, 'themes', static function (string $n, bool $_) use ($nennen): bool {
				if (str_starts_with($n, '.')) {
					$nennen('themes/' . $n);
					return false;
				}
				return true;
			});
			$tausche[] = self::tausch($themes, $neu, $themes . '/.komplettsicherung-vorher-' . $name, null);
		}
		$p->merken(['luecken' => $luecken]);

		$schritt('datenbank');
		$hinweise = $this->datenbank($p, $stand, $server);

		$schritt('konfiguration');
		$p->ablegen('config-neu.php', KonfigDatei::text($m['konfig']));
		foreach ($tausche as $t) {
			self::geschuetztLoeschen($t['neu']);
		}
		$p->merken(['tausche' => $tausche, 'abgleichen' => $stand['abgleichen'], 'ausgelassen' => $m['ausgelassen'], 'hinweise' => $hinweise, 'fehler' => null, 'besitz' => $besitz,
			'upgrade' => $stand['version'] !== $server->version || $stand['app_version'] !== $server->appVersion,
			'zustand' => Umschalter::BEREIT]);
		($this->melden)('bereit');
	}

	/**
	 * Führt dieser Server die Ablage, dann soll das so bleiben: Was er bisher war, hört mit dem Umschalten auf zu bestehen, und beide laufen
	 * nie zugleich. Verlangt wird, dass kopf.json am Ziel jetzt die Kennung aus diesem Datenverzeichnis nennt. Sonst ist die
	 * zurückgeholte Nextcloud ein neuer Server, und der Admin muss die Ablage übernehmen.
	 *
	 * Was die zurückgeholte Datenbank über die Ablage weiß, ist in jedem Fall überholt; das trägt Nacharbeit ein.
	 */
	private function besitzWeitergeben(string $neu, string $instanz): bool {
		try {
			/** @var mixed $dienst */
			$dienst = $this->container->get(AblageDienst::class);
			/** @var mixed $kennung */
			$kennung = $this->container->get(Serverkennung::class);
		} catch (ContainerExceptionInterface) {
			throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		}
		if (!$dienst instanceof AblageDienst || !$kennung instanceof Serverkennung) {
			throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		}
		$besitz = $dienst->besitzBelegt();
		try {
			$kennung->uebergeben($neu, $instanz, $besitz);
		} catch (LaufFehler) {
			throw new GanzFehler(GanzFehler::DATEI);
		}
		return $besitz;
	}

	/**
	 * @param array{datenbank: array<array-key, mixed>, konfig: list<array{name: string, bloecke: list<string>}>, pfad: string, ...} $stand
	 * @return list<Hinweis>
	 */
	private function datenbank(Protokoll $p, array $stand, Server $server): array {
		$dump = Dump::lesen($this->bloecke(), $stand['datenbank']);
		$db = $this->fabrik->neu();
		$db->sitzung(false);
		$jetzt = [];
		foreach (SchemaLeser::fuer($db)->lesen() as $t) {
			$jetzt[$t->name] = $t;
		}
		$db->schliessen();
		if ($p->feld('db_neu') === []) {
			$p->merken(['db_neu' => array_map(strval(...), array_keys($dump->tabellen)), 'db_fertig' => [], 'db_angepasst' => []]);
		}
		// Jedes Mal neu: Zwischen Abbruch und Fortsetzen lief die alte Nextcloud vielleicht weiter und bekam Tabellen dazu
		$fremd = static fn (Tabelle $t): array => array_map(static fn (Fremdschluessel $f): array => $f->alsArray(), $t->fremdschluessel);
		$p->merken(['db_alt' => array_map(strval(...), array_keys($jetzt)), 'fremd_alt' => array_filter(array_map($fremd, $jetzt))]);
		$ort = Einspielort::fuer($this->fabrik, $p->text('lauf'), $p->texte('db_neu'), $p->texte('db_alt'));
		$fertig = $p->texte('db_fertig');
		$angepasst = $p->feld('db_angepasst');
		$gesamt = count($dump->tabellen);
		$rueck = new DatenbankRueckholung();
		$fremd = $rueck->einspielen($this->bloecke(), $dump, $ort, $jetzt, $fertig, function (string $t, array $werte) use ($p, &$fertig, &$angepasst, $gesamt): void {
			$fertig[] = $t;
			foreach ($werte as $spalte => $anzahl) {
				$angepasst[] = ['art' => self::ANGEPASST, 'tabelle' => $t, 'spalte' => $spalte, 'anzahl' => $anzahl];
			}
			// In einem Zug mit der fertigen Tabelle: Nach einem Abbruch kommt sie nicht noch einmal dran
			$p->merken(['db_fertig' => $fertig, 'db_angepasst' => $angepasst, 'fortschritt' => ['tabellen' => count($fertig), 'gesamt' => $gesamt]]);
			($this->melden)('tabelle');
		});
		$p->merken(['fremd_neu' => array_map(static fn (array $l): array => array_map(static fn (Fremdschluessel $f): array => $f->alsArray(), $l), $fremd),
			'schritt' => 'anpassen']);
		($this->melden)('anpassen');
		$konfig = $this->sicherungskonfig($stand);
		$alte = array_values(array_unique(array_filter([$stand['pfad'], $konfig['datadirectory'] ?? ''], static fn (mixed $o): bool => is_string($o) && $o !== '')));
		(new Nacharbeit($this->fabrik, $this->crypto))->anpassen($ort, $dump->tabellen, $alte, $server->daten, Feld::text($konfig, 'secret'),
			($p->alles()['alle_abmelden'] ?? false) === true);
		$p->merken(['sitzungen' => $dump->inhalte['authtoken']['zeilen'] ?? 0]);
		/** @var list<Hinweis> */
		return [...$angepasst, ...$rueck->hinweise()];
	}

	/** Einträge des Datenverzeichnisses, die zu diesem Server gehören: weder holen noch wegräumen */
	private function bleibt(string $name, bool $ordner, string $sqlite): bool {
		return !$ordner && in_array($name, self::FEST, true) || Eigennamen::fundbuero($name, $ordner)
			|| Eigennamen::kopie($name, $ordner) || Eigennamen::updater($name, $ordner, $this->config->getSystemValueString('instanceid'))
			|| Eigennamen::log($name, $ordner) || Eigennamen::sqlite($name, $ordner, $sqlite);
	}

	private static function istOrdner(string $pfad): bool {
		$s = @lstat($pfad);
		return $s !== false && ($s['mode'] & 0170000) === 0040000;
	}

	/** @return list<string> */
	private static function namen(string $ordner): array {
		$n = @scandir($ordner);
		if ($n === false) {
			throw new GanzFehler(GanzFehler::DATEI);
		}
		return array_values(array_diff($n, ['.', '..', '.htaccess']));
	}

	/**
	 * @param list<string>|null $alt Namen, die weichen; null = nur die, für die es einen neuen gibt
	 * @return array{ziel: string, neu: string, vorher: string, namen_alt: list<string>, namen_neu: list<string>}
	 */
	private static function tausch(string $ziel, string $neu, string $vorher, ?array $alt): array {
		$namen = self::namen($neu);
		$alt ??= array_values(array_filter($namen, static fn (string $n): bool => Ordnertausch::gibt($ziel . '/' . $n)));
		return ['ziel' => $ziel, 'neu' => $neu, 'vorher' => $vorher, 'namen_alt' => array_map(base64_encode(...), $alt),
			'namen_neu' => array_map(base64_encode(...), $namen)];
	}

	/** Ordner im Webverzeichnis, solange er halb gefüllt ist: von außen nicht abrufbar */
	private static function geschuetzt(string $ordner): void {
		if (!is_dir($ordner) && !@mkdir($ordner, 0700)) {
			throw new GanzFehler(GanzFehler::DATEI);
		}
		@file_put_contents($ordner . '/.htaccess', "Require all denied\n");
	}

	private static function geschuetztLoeschen(string $ordner): void {
		Ordnertausch::entfernen($ordner . '/.htaccess');
	}

	private static function geraet(string $ordner): int {
		$s = @stat($ordner);
		return $s === false ? -1 : $s['dev'];
	}

	/** Ein eingehängter Ordner lässt sich nicht umbenennen. Besser vorher sagen als beim Umschalten scheitern. */
	private function eingehaengtes(Server $server): void {
		$dev = self::geraet($server->daten);
		foreach (self::namen($server->daten) as $n) {
			$s = @lstat($server->daten . '/' . $n);
			if ($s !== false && $s['dev'] !== $dev && !$this->bleibt($n, ($s['mode'] & 0170000) === 0040000, '')) {
				throw new GanzFehler(GanzFehler::EINGEHAENGT);
			}
		}
		if ($server->apps !== null) {
			$dev = self::geraet($server->apps);
			foreach (self::namen($server->apps) as $n) {
				$s = @lstat($server->apps . '/' . $n);
				if ($s !== false && $s['dev'] !== $dev && $n !== Application::APP_ID) {
					throw new GanzFehler(GanzFehler::EINGEHAENGT);
				}
			}
		}
	}

	/**
	 * @return array{zeit: int, version: string, app_version: string, genau: bool, vollstaendig: bool, daten: string, pfad: string, apps: list<string>, themes: ?string, groesse: int, abgleichen: list<string>, datenbank: array<array-key, mixed>, konfig: list<array{name: string, bloecke: list<string>}>}
	 */
	private function stand(string $id): array {
		try {
			$s = $this->staende()->lesen($id);
		} catch (AblageFehler $e) {
			throw $e->getMessage() === AblageFehler::BLOCK_FEHLT ? new GanzFehler(GanzFehler::KEIN_STAND) : $e;
		}
		try {
			if (!is_array($s['datenbank'] ?? null)) {
				throw new GanzFehler(GanzFehler::OHNE_DATENBANK);
			}
			$apps = [];
			$daten = null;
			$pfad = '';
			$themes = null;
			$groesse = 0;
			$wurzeln = Feld::feld($s, 'wurzeln');
			foreach (array_keys($wurzeln) as $k) {
				$w = Feld::feld($wurzeln, (string)$k);
				$baum = Feld::bloecke(['b' => [$w['baum'] ?? null]], 'b')[0];
				$groesse += max(0, Feld::zahlOderNull($w, 'groesse') ?? 0);
				if ($k === 'daten') {
					$daten = $baum;
					$pfad = Feld::textOderNull($w, 'pfad') ?? '';
				} elseif ($k === 'themes') {
					$themes = $baum;
				} elseif (str_starts_with((string)$k, 'apps/')) {
					$apps[] = $baum;
				}
			}
			$konfig = [];
			foreach (Feld::felder($s, 'konfiguration', 100) as $k) {
				$konfig[] = ['name' => Feld::text($k, 'name'), 'bloecke' => Feld::bloecke($k, 'bloecke')];
			}
			return [
				'zeit' => Feld::zahl($s, 'zeit'),
				'version' => Feld::text($s, 'nextcloud_version'),
				'app_version' => Feld::text($s, 'app_version'),
				'genau' => ($s['db_genau'] ?? false) === true,
				'vollstaendig' => ($s['vollstaendig'] ?? false) === true,
				'daten' => $daten ?? throw new GanzFehler(GanzFehler::STAND, 'daten'),
				'pfad' => $pfad,
				'apps' => $apps,
				'themes' => $themes,
				'groesse' => $groesse,
				// Fehlt in Ständen, die vor dieser Angabe entstanden: dann alle
				'abgleichen' => array_key_exists('abgleichen', $s) ? array_values(array_filter(Feld::feld($s, 'abgleichen'), static fn (mixed $n): bool => is_string($n))) : ['*'],
				'datenbank' => Feld::feld($s, 'datenbank'),
				'konfig' => $konfig,
			];
		} catch (DatenbankFehler $e) {
			throw new GanzFehler(GanzFehler::STAND, $e->stelle());
		}
	}

	/**
	 * Alle Konfigurationsdateien der Sicherung, übereinandergelegt wie Nextcloud es tut: config.php, dann *.config.php
	 *
	 * @param array{konfig: list<array{name: string, bloecke: list<string>}>, ...} $stand
	 * @param list<string> $ausgelassen
	 * @return array<string, mixed>
	 */
	private function sicherungskonfig(array $stand, array &$ausgelassen = []): array {
		$dateien = [];
		foreach ($stand['konfig'] as $k) {
			$dateien[$k['name']] = $k['bloecke'];
		}
		ksort($dateien, SORT_STRING);
		$haupt = $dateien['config.php'] ?? throw new GanzFehler(GanzFehler::KONFIG_INHALT, 'config.php');
		$reihe = ['config.php' => $haupt] + array_filter($dateien, static fn (string $n): bool => str_ends_with($n, '.config.php'), ARRAY_FILTER_USE_KEY);
		$aus = [];
		foreach ($reihe as $name => $ids) {
			$text = '';
			foreach ($ids as $id) {
				$text .= $this->bloecke()->holen('k', $id);
			}
			$leser = new KonfigLeser();
			try {
				$aus = array_merge($aus, $leser->lesen($text));
			} catch (GanzFehler $e) {
				if ($name === 'config.php') {
					throw $e;
				}
				$ausgelassen[] = $name;
				continue;
			}
			$ausgelassen = [...$ausgelassen, ...$leser->ausgelassen()];
		}
		return $aus;
	}

	/**
	 * @param array{konfig: list<array{name: string, bloecke: list<string>}>, version: string, ...} $stand
	 * @return array{konfig: array<string, mixed>, ausgelassen: list<string>}
	 */
	private function konfig(array $stand, KonfigDatei $datei): array {
		$ausgelassen = [];
		$sicherung = $this->sicherungskonfig($stand, $ausgelassen);
		$m = (new KonfigMischer())->mischen($sicherung, $datei->lesen(), $datei->vorgaben(), $stand['version']);
		return ['konfig' => $m['konfig'], 'ausgelassen' => array_values(array_unique([...$ausgelassen, ...$m['ausgelassen']]))];
	}

	private function staende(): StandQuelle {
		try {
			/** @var mixed $q */
			$q = $this->container->get(StandQuelle::class);
			return $q instanceof StandQuelle ? $q : throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		} catch (ContainerExceptionInterface) {
			throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		}
	}

	private function bloecke(): BlockQuelle {
		try {
			/** @var mixed $q */
			$q = $this->container->get(BlockQuelle::class);
			return $q instanceof BlockQuelle ? $q : throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		} catch (ContainerExceptionInterface) {
			throw new GanzFehler(GanzFehler::NICHT_VERBUNDEN);
		}
	}
}
