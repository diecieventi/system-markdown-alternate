// Sits where a CDN would: compresses with the encoding each page prefers,
// simulates provider headers, and logs every request it forwards as one JSON
// line — the lab's record of what the check actually sent.
const http = require('node:http'), z = require('node:zlib')
const zip = {gzip: z.gzipSync, deflate: z.deflateSync, br: z.brotliCompressSync, zstd: z.zstdCompressSync}
let changed = false, seen = 0, saved
const prefer = {loginpage: 'gzip', quoted: 'br', headers: 'gzip', reused: 'gzip', runcloud: 'zstd', uncached: 'gzip', late: 'br', healthy: 'gzip', deflated: 'deflate', brotli: 'br', zstandard: 'zstd', split: 'br', masked: 'zstd', guardonly: 'gzip'}
http.createServer((req, res) => {
  const slug = req.url.match(/^\/([a-z]+)(?:\/|\.md)$/)?.[1]
  const accepts = req.headers['accept-encoding'] || 'identity'
  const offered = accepts.split(',').map(t => t.trim())
  const isPage = slug && Object.hasOwn(prefer, slug) || ['off', 'mixed', 'broken'].includes(slug)
  const log = (status, chosen, type) => console.log(JSON.stringify({url: req.url, method: req.method, accept: req.headers.accept || '', encoding: req.headers['accept-encoding'] || '', cookie: Boolean(req.headers.cookie), status, chosen, type}))
  const upstream = http.request({hostname: '127.0.0.1', port: 18097, path: req.url, method: req.method, headers: {...req.headers, 'accept-encoding': 'identity', 'x-lab-branch': offered.includes('br') ? 'br' : 'plain'}}, r => {
    const chunks = []
    r.on('data', c => chunks.push(c))
    r.on('end', () => {
      let raw = Buffer.concat(chunks)
      // A cache that stored the Markdown and hands it to the second browser visit.
      if (slug === 'late' && req.url === '/late/') {
        if (req.headers.accept === 'text/markdown') saved = raw
        if ((req.headers.accept || '').includes('application/xml') && ++seen === 2 && saved) {
          raw = saved
          r.headers['content-type'] = 'text/markdown; charset=utf-8'
        }
      }
      // A login screen in place of the page once Markdown was requested.
      if (slug === 'loginpage' && req.url === '/loginpage/') {
        if (req.headers.accept === 'text/markdown') changed = true
        else if (changed) raw = Buffer.from('<!DOCTYPE html><html><head><title>Log in</title></head><body class="login"><form name="loginform" id="loginform" method="post"></form></body></html>')
      }
      if (slug === 'headers') delete r.headers.vary
      if (slug === 'quoted' && req.url === '/quoted/' && req.headers.accept === 'text/markdown') r.headers['cache-control'] = 'public, ext="abc, no-store, def"'
      if (slug === 'reused' && req.url === '/reused/' && req.headers.accept === 'text/markdown') r.headers['x-vc-cache'] = 'HIT'
      if (slug === 'runcloud') {
        r.headers['cf-cache-status'] = 'DYNAMIC'
        r.headers['x-runcloud-cache'] = r.headers['x-vc-cache']
        delete r.headers['x-vc-cache']
      }
      let encoded = raw, h = {...r.headers}, chosen = null
      delete h['transfer-encoding']
      if (isPage && r.statusCode === 200) {
        const preferred = slug === 'mixed' ? ((h['content-type'] || '').startsWith('text/html') ? 'br' : 'gzip') : slug === 'broken' ? 'zstd' : prefer[slug]
        chosen = slug === 'off' ? null : [preferred, 'gzip', 'br', 'zstd', 'deflate'].find(e => offered.includes(e)) || null
        if (chosen) {
          h['content-encoding'] = chosen
          // "broken" declares an encoding the body is not in.
          encoded = slug === 'broken' ? Buffer.from('invalid data') : zip[chosen](raw)
        }
        h['vary'] = [h.vary, 'Accept-Encoding'].filter(Boolean).join(', ')
      }
      log(r.statusCode, chosen || 'identity', h['content-type'] || '')
      h['content-length'] = encoded.length
      res.writeHead(r.statusCode, h); res.end(encoded)
    })
  })
  upstream.on('error', () => { log(502, 'identity', ''); res.writeHead(502); res.end() })
  req.pipe(upstream)
}).listen(18095, '0.0.0.0')
