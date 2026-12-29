<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Ein Speicherziel. Namen sind relativ zum eingestellten Präfix, mit „/“ getrennt, nur [a-zA-Z0-9._-] je Teil.
 * Alle Methoden werfen ZielFehler. Wiederholungen bei vorübergehenden Fehlern macht der Aufrufer (Wiederholer), nicht der Treiber.
 *
 * @psalm-api
 */
interface Speicherziel {
	/**
	 * Datei ablegen. Danach ist sie ganz da oder gar nicht: Treiber ohne unteilbares Schreiben legen erst unter einem
	 * Zwischennamen (Endung „.teil“) ab und benennen um. Fehlende Ordner legt der Treiber an.
	 */
	public function schreiben(string $name, string $inhalt): void;

	/** Ganze Datei lesen; nur für Dateien bis 64 MiB. */
	public function lesen(string $name): string;

	/** Teil einer Datei lesen. Liefert genau $laenge Bytes oder wirft. */
	public function lesenTeil(string $name, int $ab, int $laenge): string;

	/** Größe in Bytes, null = gibt es nicht. */
	public function groesse(string $name): ?int;

	/**
	 * Alle Dateien unter einem Ordner, auch in Unterordnern, ohne „.teil“-Reste. Generator, damit große Ablagen nicht in den
	 * Speicher müssen. Ein fehlender Ordner ist leer, kein Fehler.
	 *
	 * @return \Generator<string, int> Name => Größe
	 */
	public function auflisten(string $ordner): \Generator;

	/** Datei löschen; schon weg ist kein Fehler. */
	public function loeschen(string $name): void;

	/**
	 * Freier und gesamter Platz, soweit das Ziel ihn nennt.
	 *
	 * @return array{belegt: ?int, gesamt: ?int}
	 */
	public function platz(): array;

	/** Verbindung schließen. */
	public function schliessen(): void;
}
