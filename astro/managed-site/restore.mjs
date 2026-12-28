import { createHmac } from 'node:crypto'

const key = process.env.BANKS_MANAGED_SITE_KEY
const site = new URL(process.argv[2] ?? '')
if (!/^[0-9a-f]{64}$/.test(key ?? '') || site.protocol !== 'https:' || site.username || site.password) {
  throw new Error('Provide the HTTPS site URL and configure its BANKS_MANAGED_SITE_KEY.')
}

const body = JSON.stringify({ state: 'live', version: Date.now() * 1000 })
const response = await fetch(new URL('/_banks/state', site), {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'X-Banks-Signature': createHmac('sha256', key).update(body).digest('hex'),
  },
  body,
  redirect: 'error',
  signal: AbortSignal.timeout(15_000),
})
if (!response.ok) throw new Error(`Restore request returned HTTP ${response.status}.`)
const probe = await fetch(new URL('/', site), { cache: 'no-store', signal: AbortSignal.timeout(15_000) })
if (!probe.ok || probe.headers.get('X-Banks-Website') !== 'live') {
  throw new Error('The command was accepted, but the public response did not confirm the restore.')
}
console.log('Public website is live.')
