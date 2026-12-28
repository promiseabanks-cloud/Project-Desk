const statePath = '/_banks/state'
const maxBodyBytes = 180
const maxClockSkew = 120_000_000
const textEncoder = new TextEncoder()
const pausedPage = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Please check back later</title></head><body><main><h1>Please check back later</h1></main></body></html>'

const json = (body, status, headers) => Response.json(body, {
  status,
  headers: { 'Cache-Control': 'no-store', ...headers },
})

export function isStateRoute(request) {
  const path = new URL(request.url).pathname
  return path === statePath || path === statePath + '/'
}

function blocked(request, state) {
  const headers = {
    'Content-Type': 'text/html; charset=utf-8',
    'Cache-Control': 'no-store',
    'Retry-After': '3600',
    'X-Robots-Tag': 'noindex',
  }
  if (state) headers['X-Banks-Website'] = state
  return new Response(request.method === 'HEAD' ? null : pausedPage, { status: 503, headers })
}

async function boundedBody(request) {
  if (!request.body) return new Uint8Array()
  const reader = request.body.getReader()
  const bytes = new Uint8Array(maxBodyBytes)
  let size = 0
  try {
    for (;;) {
      const { done, value } = await reader.read()
      if (done) return bytes.subarray(0, size)
      if (size + value.length > bytes.length) {
        await reader.cancel()
        return null
      }
      bytes.set(value, size)
      size += value.length
    }
  } finally {
    reader.releaseLock()
  }
}

/** The store exposes read() and apply(value), returning the resulting stored value. */
export function createManagedGate({ key, store }) {
  if (!/^[0-9a-f]{64}$/.test(key ?? '')) throw new Error('The managed-site key must be configured.')
  // Project Desk signs with the 64 ASCII hex characters as the key.
  const signingKey = crypto.subtle.importKey(
    'raw', textEncoder.encode(key), { name: 'HMAC', hash: 'SHA-256' }, false, ['verify'],
  )

  async function command(request) {
    if (request.method !== 'POST') return json({ error: 'Method not allowed.' }, 405, { Allow: 'POST' })
    const signature = request.headers.get('X-Banks-Signature') ?? ''
    if (!/^[0-9a-f]{64}$/.test(signature)) return json({ error: 'Invalid signature.' }, 403)

    const body = await boundedBody(request)
    if (!body) return json({ error: 'Invalid signature.' }, 403)
    const signatureBytes = Uint8Array.from(signature.match(/../g), (pair) => Number.parseInt(pair, 16))
    if (!await crypto.subtle.verify('HMAC', await signingKey, signatureBytes, body)) {
      return json({ error: 'Invalid signature.' }, 403)
    }
    if (request.headers.get('content-type')?.split(';', 1)[0].trim().toLowerCase() !== 'application/json') {
      return json({ error: 'Expected application/json.' }, 400)
    }

    let input
    try {
      input = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(body))
    } catch {
      return json({ error: 'Invalid website state.' }, 400)
    }
    const { state, version } = input ?? {}
    if ((state !== 'live' && state !== 'paused') || !Number.isSafeInteger(version)
      || Math.abs(version - Date.now() * 1000) > maxClockSkew) {
      return json({ error: 'Invalid website state.' }, 400)
    }

    const value = `${String(version).padStart(16, '0')}:${state}`
    try {
      if (await store.apply(value) === value) return json({ state }, 200)
      return json({ error: 'A newer or conflicting state is recorded.' }, 409)
    } catch {
      return json({ error: 'Website state is unavailable.' }, 503)
    }
  }

  async function publicResponse(request, next) {
    let state
    try {
      const value = await store.read()
      if (value != null && !/^\d{16}:(live|paused)$/.test(value)) return blocked(request)
      state = value?.endsWith(':paused') ? 'paused' : 'live'
    } catch {
      return blocked(request)
    }
    if (state === 'paused') return blocked(request, state)

    const upstream = await next()
    const headers = new Headers(upstream.headers)
    headers.set('X-Banks-Website', state)
    headers.set('Cache-Control', 'no-store')
    for (const header of ['Age', 'CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control', 'Vercel-CDN-Cache-Control', 'Surrogate-Control']) {
      headers.delete(header)
    }
    return new Response(upstream.body, { status: upstream.status, statusText: upstream.statusText, headers })
  }

  return { command, publicResponse }
}
