<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/** WebDAV, auch eine andere Nextcloud (https://cloud.example.com/remote.php/dav/files/NAME). */
final class WebdavZiel extends Baumziel {
	private const DAV = 'DAV:';

	private string $basis;
	private string $basisPfad;

	public function __construct(
		private HttpVerbindung $http,
		private IL10N $l,
		string $adresse,
		private string $nutzer,
		#[\SensitiveParameter]
		private string $passwort,
		string $ordner,
	) {
		parent::__construct(trim($ordner, '/'));
		$teile = parse_url($adresse);
		if (!is_array($teile) || !isset($teile['scheme'], $teile['host'])) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $l->t('The server address is not valid.'));
		}
		$this->basis = $teile['scheme'] . '://' . $teile['host'] . (isset($teile['port']) ? ':' . (string)$teile['port'] : '');
		$this->basisPfad = rtrim($teile['path'] ?? '', '/');
	}

	#[\Override]
	public function lesen(string $name): string {
		$antwort = $this->anfrage('GET', $this->geprueft($name), erwartet: CurlFehler::MAX_LESEN);
		if ($antwort->status !== 200) {
			throw $this->fehler($antwort);
		}
		return $antwort->inhalt;
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$pfad = $this->geprueft($name);
		return Teilstueck::lesen($ab, $laenge, fn (string $bereich): HttpAntwort => $this->bereich($pfad, $bereich, $laenge), $this->l);
	}

	#[\Override]
	public function groesse(string $name): ?int {
		$pfad = $this->geprueft($name);
		$antwort = $this->anfrage('HEAD', $pfad);
		if ($antwort->status === 404) {
			return null;
		}
		if (!$antwort->erfolg()) {
			throw $this->fehler($antwort);
		}
		return Teilstueck::groesse($antwort, fn (string $bereich): HttpAntwort => $this->bereich($pfad, $bereich, 1), $this->l);
	}

	#[\Override]
	public function platz(): array {
		$antwort = $this->eigenschaften($this->pfad(''), 0, '<d:quota-used-bytes/><d:quota-available-bytes/>');
		if ($antwort->status !== 207) {
			return ['belegt' => null, 'gesamt' => null];
		}
		foreach ($this->antworten($antwort->inhalt) as $knoten) {
			$belegt = self::wert($knoten, 'quota-used-bytes');
			$frei = self::wert($knoten, 'quota-available-bytes');
			$belegt = ctype_digit($belegt) ? (int)$belegt : null;
			// negative Werte heißen bei Nextcloud „unbegrenzt“ oder „unbekannt“
			return ['belegt' => $belegt, 'gesamt' => $belegt !== null && ctype_digit($frei) ? $belegt + (int)$frei : null];
		}
		return ['belegt' => null, 'gesamt' => null];
	}

	#[\Override]
	public function schliessen(): void {
	}

	#[\Override]
	protected function eintraege(string $ordner): iterable {
		$antwort = $this->eigenschaften($ordner, 1, '<d:resourcetype/><d:getcontentlength/><d:getlastmodified/>');
		if ($antwort->status === 404) {
			return;
		}
		if ($antwort->status !== 207) {
			throw $this->fehler($antwort);
		}
		$selbst = rtrim($this->basisPfad . '/' . $ordner, '/');
		foreach ($this->antworten($antwort->inhalt) as $knoten) {
			$pfad = parse_url(self::wert($knoten, 'href'), PHP_URL_PATH);
			$pfad = is_string($pfad) ? rtrim(rawurldecode($pfad), '/') : '';
			// der Ordner selbst steht mit in der Antwort
			if (!str_starts_with($pfad, $selbst . '/')) {
				continue;
			}
			$zeit = strtotime(self::wert($knoten, 'getlastmodified'));
			yield [
				'name' => substr($pfad, strlen($selbst) + 1),
				'ordner' => $knoten->getElementsByTagNameNS(self::DAV, 'collection')->length > 0,
				'groesse' => (int)self::wert($knoten, 'getcontentlength'),
				'zeit' => $zeit === false ? null : $zeit,
			];
		}
	}

	#[\Override]
	protected function ablegen(string $pfad, #[\SensitiveParameter] string $inhalt): void {
		$antwort = $this->anfrage('PUT', $pfad, ['Content-Type' => 'application/octet-stream'], $inhalt);
		if (!$antwort->erfolg()) {
			// 409: der Ordner fehlt
			throw $antwort->status === 409 ? new ZielFehler(ZielFehler::FEHLT, 'HTTP 409') : $this->fehler($antwort);
		}
	}

	#[\Override]
	protected function umbenennen(string $von, string $nach): void {
		$ziel = $this->basisPfad . '/' . $nach;
		$antwort = $this->anfrage('MOVE', $von, ['Destination' => $this->basis . S3Signatur::pfad($ziel), 'Overwrite' => 'T']);
		if ($antwort->status === 502 || $antwort->status === 400) {
			// Server hinter einem Proxy halten die volle Adresse für einen fremden Rechner; nur der Pfad geht dort
			$antwort = $this->anfrage('MOVE', $von, ['Destination' => S3Signatur::pfad($ziel), 'Overwrite' => 'T']);
		}
		if (!$antwort->erfolg()) {
			throw $this->fehler($antwort);
		}
	}

	#[\Override]
	protected function entfernen(string $pfad): void {
		// Eine Nextcloud als Ziel legt Gelöschtes sonst in den Papierkorb, und der Platz bliebe belegt
		$antwort = $this->anfrage('DELETE', $pfad, ['X-NC-Skip-Trashbin' => 'true']);
		if (!$antwort->erfolg() && $antwort->status !== 404) {
			throw $this->fehler($antwort);
		}
	}

	#[\Override]
	protected function ordnerDa(string $ordner): bool {
		$antwort = $this->eigenschaften($ordner, 0, '<d:resourcetype/>');
		if ($antwort->status === 404 || $antwort->status === 409) {
			return false;
		}
		if ($antwort->status !== 207) {
			throw $this->fehler($antwort);
		}
		return true;
	}

	#[\Override]
	protected function ordnerAnlegen(string $ordner): void {
		$antwort = $this->anfrage('MKCOL', $ordner . '/');
		if (!$antwort->erfolg()) {
			// 409: schon die eingestellte Adresse gibt es nicht
			throw $antwort->status === 409
				? new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('There is no folder at this address. Check the WebDAV address.'))
				: $this->fehler($antwort);
		}
	}

	private function bereich(string $pfad, string $bereich, int $laenge): HttpAntwort {
		$antwort = $this->anfrage('GET', $pfad, ['Range' => $bereich], erwartet: $laenge);
		if (!in_array($antwort->status, [200, 206, 416], true)) {
			throw $this->fehler($antwort);
		}
		return $antwort;
	}

	/** @param array<string, string> $kopf */
	private function anfrage(string $methode, string $pfad, array $kopf = [], #[\SensitiveParameter] string $inhalt = '', int $erwartet = 1048576): HttpAntwort {
		$kopf['Authorization'] = 'Basic ' . base64_encode($this->nutzer . ':' . $this->passwort);
		return $this->http->senden($methode, $this->basis . S3Signatur::pfad($this->basisPfad . '/' . $pfad), $kopf, $inhalt, $erwartet);
	}

	private function eigenschaften(string $ordner, int $tiefe, string $felder): HttpAntwort {
		return $this->anfrage(
			'PROPFIND',
			$ordner === '' ? '' : $ordner . '/',
			['Depth' => (string)$tiefe, 'Content-Type' => 'application/xml; charset=utf-8'],
			'<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop>' . $felder . '</d:prop></d:propfind>',
			CurlFehler::MAX_LESEN,
		);
	}

	/**
	 * Antwort stückweise lesen: Ein Ordner mit vielen tausend Dateien darf nicht als Ganzes im Speicher aufgebaut werden.
	 *
	 * @return \Generator<int, \DOMElement>
	 */
	private function antworten(string $xml): \Generator {
		$leser = Xml::sicher($xml) ? \XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) : false;
		if (!$leser instanceof \XMLReader) {
			throw $this->unlesbar();
		}
		$geschlossen = false;
		while (@$leser->read()) {
			if ($leser->namespaceURI !== self::DAV) {
				continue;
			}
			if ($leser->nodeType === \XMLReader::ELEMENT && $leser->localName === 'response') {
				$knoten = $leser->expand();
				if ($knoten instanceof \DOMElement) {
					yield $knoten;
				}
			} elseif ($leser->nodeType === \XMLReader::END_ELEMENT && $leser->localName === 'multistatus') {
				$geschlossen = true;
			}
		}
		$leser->close();
		// Eine abgebrochene Liste sähe aus wie fehlende Dateien
		if (!$geschlossen) {
			throw $this->unlesbar();
		}
	}

	private static function wert(\DOMElement $knoten, string $name): string {
		return trim($knoten->getElementsByTagNameNS(self::DAV, $name)->item(0)?->textContent ?? '');
	}

	private function unlesbar(): ZielFehler {
		return new ZielFehler(ZielFehler::SERVER, $this->l->t('The server sent an answer that cannot be read.'));
	}

	private function fehler(HttpAntwort $antwort): ZielFehler {
		if ($antwort->status >= 300 && $antwort->status < 400) {
			return $this->http->umleitung($antwort);
		}
		// sabre/dav (Nextcloud) nennt den Grund als s:message, andere Server schicken HTML oder nichts
		$meldung = preg_match('~<s:message>(.*?)</s:message>~s', $antwort->inhalt, $t) === 1 ? html_entity_decode($t[1]) : '';
		$text = Servertext::saeubern(trim('HTTP ' . (string)$antwort->status . ' ' . $meldung), [$this->passwort]);
		if ($antwort->status === 413) {
			$text = $this->l->t('The server does not accept files of this size.') . ' ' . $text;
		} elseif ($antwort->status === 405 || $antwort->status === 501) {
			$text = $this->l->t('This address is not a WebDAV address.') . ' ' . $text;
		}
		return new ZielFehler(HttpFehler::code($antwort->status, $meldung), $text);
	}
}
