// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Steht vor einem S3-Server und stört auf Wunsch:   node stoerer.mjs <port> <s3-port> <stoerung.json>
// stoerung.json wird bei jeder Anfrage gelesen:
//   {"papierkorb": true}   Löschen und Überschreiben scheitern mit 507 wie bei vollem Papierkorb
//   {"voll": true}         jedes Schreiben scheitert mit 507
//   {"abbruch": 0.05}      so oft bricht die Verbindung mitten in der Antwort oder vor ihr ab
//   {"langsam": 50}        Millisekunden Pause je Anfrage
//   {"aus": true}          503 auf alles
// GET /__zaehler nennt Anfragen und Bytes seit dem letzten Abruf und setzt sie zurück.
import http from 'node:http'
import { readFileSync } from 'node:fs'

const [port, ziel, datei] = [Number(process.argv[2]), Number(process.argv[3]), process.argv[4]]
let z = {}
const zaehle = (m, b = 0) => { z[m] ??= { zahl: 0, bytes: 0 }; z[m].zahl++; z[m].bytes += b }
const agent = new http.Agent({ keepAlive: true, maxSockets: 32 })
const fehler = (res, status, code, text) => {
	const b = `<?xml version="1.0" encoding="UTF-8"?><Error><Code>${code}</Code><Message>${text}</Message></Error>`
	res.writeHead(status, { 'content-type': 'application/xml', 'content-length': Buffer.byteLength(b) }).end(b)
}
const weiter = (req, koerper, methode = req.method, kopf = req.headers) => new Promise((ok, nein) => {
	const r = http.request({ port: ziel, host: '127.0.0.1', method: methode, path: req.url, headers: kopf, agent }, (a) => {
		const teile = []
		a.on('data', (d) => teile.push(d)).on('end', () => ok({ status: a.statusCode, kopf: a.headers, inhalt: Buffer.concat(teile) })).on('error', nein)
	})
	r.on('error', nein)
	r.end(koerper)
})
const vorhanden = new Set()

http.createServer(async (req, res) => {
	const teile = []
	try { for await (const d of req) teile.push(d) } catch { return }
	const koerper = Buffer.concat(teile)
	if (req.url === '/__zaehler') {
		res.end(JSON.stringify(z)); z = {}
		return
	}
	let s = {}
	try { s = JSON.parse(readFileSync(datei, 'utf8')) } catch { /* wird gerade geschrieben */ }
	if (s.langsam) await new Promise((r) => setTimeout(r, s.langsam))
	const pfad = req.url.split('?')[0]
	if (s.aus) return fehler(res, 503, 'ServiceUnavailable', 'aus')
	if (s.voll && req.method === 'PUT') { zaehle('PUT507'); return fehler(res, 507, 'InsufficientStorage', 'Speicher voll') }
	if (s.papierkorb && (req.method === 'DELETE' || (req.method === 'PUT' && vorhanden.has(pfad)))) {
		zaehle(req.method + '507')
		return fehler(res, 507, 'InsufficientStorage', 'Papierkorb voll')
	}
	const abbruch = s.abbruch && Math.random() < s.abbruch
	if (abbruch && Math.random() < 0.5) { zaehle('abgebrochen'); return req.socket.destroy() }
	try {
		const a = await weiter(req, koerper)
		zaehle(req.method, req.method === 'PUT' ? koerper.length : a.inhalt.length)
		if (req.method === 'PUT' && a.status < 300) vorhanden.add(pfad)
		if (req.method === 'HEAD' && a.status < 300) vorhanden.add(pfad)
		if (req.method === 'DELETE' && a.status < 300) vorhanden.delete(pfad)
		if (abbruch) { zaehle('abgebrochen'); return req.socket.destroy() }
		const kopf = { ...a.kopf }
		delete kopf['transfer-encoding']
		if (req.method !== 'HEAD') kopf['content-length'] = a.inhalt.length
		res.writeHead(a.status, kopf).end(req.method === 'HEAD' ? undefined : a.inhalt)
	} catch (e) {
		fehler(res, 502, 'InternalError', 'weiterleiten')
	}
}).listen(port, '127.0.0.1')
