// A stand-in for the push services of the browsers, for tests/EndToEnd/reservations.mjs.
//
// The plugin sends only to the real names, over https, and to no internal address, and has no switch
// for anything else. So the stand-in takes their place from outside, which nobody does to a real shop
// by accident:
//
// - It is in the Docker network of the shop under their names (`aliases`).
// - That network has a subnet the plugin does not count as internal (`subnet: 11.7.48.0/24`).
// - The shop and its worker trust its certificate: bundle.crt is mounted over theirs.
//
//   services:
//     push:
//       image: node:24
//       command: node /push-service.mjs
//       volumes: [./tests/EndToEnd/push-service.mjs:/push-service.mjs:ro, ./tls:/tls]
//       ports: ["127.0.0.1:8749:8080"]
//       networks: { default: { aliases: [fcm.googleapis.com, updates.push.services.mozilla.com, web.push.apple.com] } }
//     web: &shop          # the worker as well, both after `push` is healthy
//       volumes: [./tls/bundle.crt:/etc/ssl/certs/ca-certificates.crt:ro]
//   networks:
//     default: { ipam: { config: [{ subnet: 11.7.48.0/24 }] } }
//
// What it answers is in the path of the endpoint: /.../<status>[-<Retry-After>][-once]/<anything>, e.g.
// /push/410/x, /push/429-3-once/x; /push/slow/x never answers, /push/long/x never stops. Else 201.
// A body of more than 2744 bytes is a 413 everywhere: more Mozilla does not promise to take for Firefox on Android.
// On port 8080, without https: GET / lists what has arrived, DELETE / forgets it. GET
// /waiting?endpoint=<endpoint>&after=<seconds> lists what a phone gets that was off all the time and is
// on again so many seconds from now: a message replaces the one before it with the same topic, and is
// gone after its time to live (RFC 8030, 5.2 and 5.4).
import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { createServer as createPlain } from 'node:http'
import { createServer } from 'node:https'
import { rootCertificates } from 'node:tls'

const TLS = process.env.TLS ?? '/tls'
const NAMES = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com']

if (!existsSync(`${TLS}/bundle.crt`)) {
  const openssl = (...args) => execFileSync('openssl', args, { cwd: TLS, stdio: 'pipe' })
  writeFileSync(`${TLS}/names`, `subjectAltName=${NAMES.map((name) => `DNS:${name}`).join()}`)
  openssl('req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'ca.key', '-out', 'ca.crt', '-days', '30', '-subj', '/CN=Stand-in for the push services')
  openssl('req', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'push.key', '-out', 'push.csr', '-subj', `/CN=${NAMES[0]}`)
  openssl('x509', '-req', '-in', 'push.csr', '-CA', 'ca.crt', '-CAkey', 'ca.key', '-CAcreateserial', '-days', '30', '-out', 'push.crt', '-extfile', 'names')
  writeFileSync(`${TLS}/bundle.crt`, [...rootCertificates, readFileSync(`${TLS}/ca.crt`, 'utf8')].join('\n'), { mode: 0o644 })
}

let arrived = []
const waiting = (phone, moment) => {
  const kept = new Map()
  for (const message of arrived.filter(({ endpoint, accepted }) => endpoint === phone && accepted)) {
    const topic = message.headers.topic ?? Symbol('none')
    kept.delete(topic)
    kept.set(topic, message)
  }
  return [...kept.values()].filter(({ at, headers }) => at + 1000 * Number(headers.ttl) > moment)
}
const seen = new Set()
createServer({ key: readFileSync(`${TLS}/push.key`), cert: readFileSync(`${TLS}/push.crt`) }, (request, response) => {
  const chunks = []
  request.on('data', (chunk) => chunks.push(chunk))
  request.on('end', () => {
    const endpoint = `https://${request.headers.host}${request.url}`
    const body = Buffer.concat(chunks)
    const [, wanted = '201', retryAfter, once] = /\/(\d{3}|slow|long)(?:-(\d+))?(-once)?\//.exec(request.url) ?? []
    const isLater = once && seen.has(endpoint)
    seen.add(endpoint)
    const status = body.length > 2744 ? 413 : isLater ? 201 : Number(wanted)
    arrived.push({ at: Date.now(), method: request.method, endpoint, headers: request.headers, body: body.toString('base64url'), status: wanted, accepted: status === 201 })
    if (wanted === 'slow') return
    if (wanted === 'long') {
      response.writeHead(201)
      const more = setInterval(() => response.write('x'.repeat(65536)), 10)
      response.on('close', () => clearInterval(more))
      return
    }
    response.writeHead(status, { ...(retryAfter && !isLater ? { 'retry-after': retryAfter } : {}), ...(status >= 300 && status < 400 ? { location: `https://${NAMES[0]}/redirected` } : {}) })
    response.end()
  })
}).listen(443)
createPlain((request, response) => {
  if (request.method === 'DELETE') arrived = []
  response.setHeader('content-type', 'application/json')
  const url = new URL(request.url, 'http://localhost')
  response.end(JSON.stringify(url.pathname === '/waiting' ? waiting(url.searchParams.get('endpoint'), Date.now() + 1000 * Number(url.searchParams.get('after'))) : arrived))
}).listen(8080)
