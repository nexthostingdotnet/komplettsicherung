<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Schutz vor Anfragen in interne Netze (SSRF) beim Verbinden mit einem Speicher.
 *
 * Der Name wird einmal aufgelöst; ist auch nur eine Adresse privat oder lokal, wird abgelehnt, außer der Admin hat „Speicher
 * steht im eigenen Netz“ eingeschaltet. Verbunden wird danach genau mit der geprüften IP, so kann ein DNS-Eintrag zwischen
 * Prüfung und Verbindung nicht umspringen (DNS-Rebinding). Link-Local (Metadaten-Dienste der Cloud-Anbieter), Multicast und
 * unbestimmte Adressen bleiben auch mit Schalter gesperrt.
 *
 * @psalm-api
 */
class Serveradresse {
	/** @var list<array{string, int<0, 128>}> */
	private const IMMER_GESPERRT = [
		['0.0.0.0', 8],
		['169.254.0.0', 16],
		['224.0.0.0', 4],
		['240.0.0.0', 4],
		['::', 128],
		['fe80::', 10],
		['ff00::', 8],
		['fd00:ec2::254', 128],
	];

	/** @var list<array{string, int<0, 128>}> */
	private const EIGENES_NETZ = [
		['10.0.0.0', 8],
		['100.64.0.0', 10],      // Carrier-Grade-NAT
		['127.0.0.0', 8],
		['172.16.0.0', 12],
		['192.0.0.0', 24],       // IETF-Protokollzuweisungen
		['192.0.2.0', 24],       // Dokumentation
		['192.168.0.0', 16],
		['198.18.0.0', 15],      // Messnetze
		['198.51.100.0', 24],    // Dokumentation
		['203.0.113.0', 24],     // Dokumentation
		['192.88.99.0', 24],     // 6to4-Relay (veraltet)
		['::', 96],              // ::1 und die veralteten IPv4-kompatiblen Adressen
		['64:ff9b:1::', 48],     // NAT64 für lokale Netze
		['100::', 64],           // Verwerfen
		['2001::', 32],          // Teredo
		['2001:db8::', 32],      // Dokumentation
		['fc00::', 7],
		['fec0::', 10],          // Site-Local (veraltet)
	];

	/** @var \Closure(string): list<string> */
	private \Closure $aufloeser;

	/** @param (callable(string): list<string>)|null $aufloeser Name → IP-Adressen (für Tests austauschbar) */
	public function __construct(
		private IL10N $l,
		?callable $aufloeser = null,
	) {
		$this->aufloeser = $aufloeser !== null ? \Closure::fromCallable($aufloeser) : self::dnsAufloesen(...);
	}

	/**
	 * Name prüfen und auflösen.
	 *
	 * @return string die IP, mit der verbunden werden muss
	 * @throws ZielFehler
	 */
	public function pruefen(string $host, bool $eigenesNetz): string {
		return $this->alle($host, $eigenesNetz)[0];
	}

	/**
	 * Wie pruefen(), aber alle Adressen des Namens, jede geprüft.
	 *
	 * @return non-empty-list<string>
	 * @throws ZielFehler
	 */
	public function alle(string $host, bool $eigenesNetz): array {
		$host = strtolower(trim($host));
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$host = substr($host, 1, -1);
		}
		if (!self::hostGueltig($host)) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('The server address is not valid.'));
		}
		$ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->aufloeser)($host);
		$ips = array_values(array_filter($ips, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
		if ($ips === []) {
			throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The server name could not be resolved.'));
		}
		foreach ($ips as $ip) {
			if (self::inNetzen($ip, self::IMMER_GESPERRT)) {
				throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('This address cannot be used as storage.'));
			}
			if (!$eigenesNetz && self::inNetzen($ip, self::EIGENES_NETZ)) {
				throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('This address is in your own network. Turn on “Storage is in my own network” if that is intended.'));
			}
		}
		// IPv4 zuerst (am verlässlichsten erreichbar), sonst die erste IPv6
		usort($ips, static fn (string $a, string $b): int => (int)str_contains($a, ':') <=> (int)str_contains($b, ':'));
		return $ips;
	}

	/** IP-Adresse oder Rechnername ohne Leerzeichen, Pfad oder Zugangsdaten. */
	public static function hostGueltig(string $host): bool {
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return true;
		}
		return strlen($host) <= 253 && preg_match('/\A[\p{L}\p{N}_](?:[\p{L}\p{N}_.-]*[\p{L}\p{N}_])?\.?\z/u', $host) === 1;
	}

	/** Adresse für URLs: IPv6 in eckigen Klammern. */
	public static function fuerUrl(string $host): string {
		return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
	}

	/** @param list<array{string, int<0, 128>}> $netze */
	private static function inNetzen(string $ip, array $netze): bool {
		$bin = @inet_pton($ip);
		if ($bin === false) {
			return true;
		}
		if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
			$bin = substr($bin, 12);
		} elseif (strlen($bin) === 16 && str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
			// NAT64 (64:ff9b::/96): die eingebettete IPv4-Adresse zählt
			$bin = substr($bin, 12);
		} elseif (strlen($bin) === 16 && str_starts_with($bin, "\x20\x02")) {
			// 6to4 (2002::/16): die eingebettete IPv4-Adresse zählt
			$bin = substr($bin, 2, 4);
		}
		foreach ($netze as [$netz, $bits]) {
			$nb = inet_pton($netz);
			if ($nb !== false && strlen($nb) === strlen($bin) && self::imNetz($bin, $nb, $bits)) {
				return true;
			}
		}
		return false;
	}

	/** @param int<0, 128> $bits */
	private static function imNetz(string $ip, string $netz, int $bits): bool {
		$ganz = intdiv($bits, 8);
		if (substr($ip, 0, $ganz) !== substr($netz, 0, $ganz)) {
			return false;
		}
		$rest = $bits % 8;
		if ($rest === 0) {
			return true;
		}
		$maske = (0xff << (8 - $rest)) & 0xff;
		return (ord($ip[$ganz]) & $maske) === (ord($netz[$ganz]) & $maske);
	}

	/** @return list<string> A- und AAAA-Einträge; /etc/hosts wird über gethostbynamel mitgelesen, IPv6 dort über getaddrinfo. */
	private static function dnsAufloesen(string $host): array {
		if (str_ends_with($host, '.localhost')) {
			// RFC 6761: immer der eigene Rechner. curl hält es auch so
			return ['127.0.0.1', '::1'];
		}
		$ips = [];
		$ascii = idn_to_ascii($host);
		$host = $ascii === false ? $host : $ascii;
		// Ein nicht auflösbarer Name ist hier normal und soll nicht als Warnung in Nextclouds Protokoll landen
		set_error_handler(static fn (): bool => true);
		$v4 = gethostbynamel($host);
		$v6 = dns_get_record($host, DNS_AAAA);
		$system = !is_array($v4) && ($v6 === false || $v6 === []) ? self::vomSystem($host) : [];
		restore_error_handler();
		if (is_array($v4)) {
			$ips = $v4;
		}
		if (is_array($v6)) {
			foreach ($v6 as $r) {
				if (isset($r['ipv6']) && is_string($r['ipv6'])) {
					$ips[] = $r['ipv6'];
				}
			}
		}
		return array_values(array_unique([...$ips, ...$system]));
	}

	/** @return list<string> Namen, die nur das System selbst kennt, etwa IPv6-Einträge in /etc/hosts */
	private static function vomSystem(string $host): array {
		$gefunden = function_exists('socket_addrinfo_lookup') ? socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]) : false;
		$ips = [];
		foreach ($gefunden === false ? [] : $gefunden as $eintrag) {
			/** @var array{ai_addr?: array{sin6_addr?: string, sin_addr?: string}} $angabe */
			$angabe = socket_addrinfo_explain($eintrag);
			$ips[] = $angabe['ai_addr']['sin6_addr'] ?? $angabe['ai_addr']['sin_addr'] ?? '';
		}
		return $ips;
	}
}
