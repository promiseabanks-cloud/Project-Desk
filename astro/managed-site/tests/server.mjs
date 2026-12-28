import { createServer } from 'node:http'
import { Readable } from 'node:stream'
import { createNodeStore } from '../node-store.mjs'
import { createManagedGate, isStateRoute } from '../gate.mjs'
import { createAstroHandlers } from '../astro.mjs'

const store = createNodeStore(process.env.STATE_DB)
const { onRequest, ALL } = createAstroHandlers(createManagedGate({ key: process.env.SITE_KEY, store }))

createServer(async (incoming, outgoing) => {
  try {
    const body = ['GET', 'HEAD'].includes(incoming.method) ? undefined : Readable.toWeb(incoming)
    const request = new Request(`http://localhost${incoming.url}`, { method: incoming.method, headers: incoming.headers, body, duplex: 'half' })
    const context = { request }
    const response = await onRequest(context, () => {
      if (isStateRoute(request)) return ALL(context)
      return new Response(request.method === 'HEAD' ? null : 'Live website', {
        headers: { 'Cache-Control': 'public, max-age=3600', 'CDN-Cache-Control': 'max-age=3600' },
      })
    })
    outgoing.writeHead(response.status, Object.fromEntries(response.headers))
    if (response.body) Readable.fromWeb(response.body).pipe(outgoing)
    else outgoing.end()
  } catch {
    outgoing.writeHead(500).end()
  }
}).listen(0, '127.0.0.1', function () {
  console.log(this.address().port)
})
