import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { randomBytes, createHmac } from 'node:crypto'
import { once } from 'node:events'
import { mkdtemp, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { createInterface } from 'node:readline'
import { fileURLToPath } from 'node:url'
import test from 'node:test'

test('managed site contract over HTTP with a persistent database', { timeout: 20_000 }, async (t) => {
  const folder = await mkdtemp(join(tmpdir(), 'banks-gate-'))
  const key = randomBytes(32).toString('hex')
  const version = Date.now() * 1000
  let child
  let base
  async function start() {
    child = spawn(process.execPath, [fileURLToPath(new URL('./server.mjs', import.meta.url))], {
      env: { ...process.env, SITE_KEY: key, STATE_DB: join(folder, 'state.db') },
      stdio: ['ignore', 'pipe', 'inherit'],
    })
    const stdout = createInterface({ input: child.stdout })
    const [port] = await Promise.race([
      once(stdout, 'line'),
      once(child, 'exit').then(([code]) => { throw new Error(`HTTP fixture exited with code ${code}`) }),
    ])
    base = `http://127.0.0.1:${port}`
  }
  async function stop() {
    if (child?.exitCode === null && child?.signalCode === null) {
      const exited = once(child, 'exit')
      child.kill()
      await exited
    }
  }
  t.after(async () => { await stop(); await rm(folder, { recursive: true, force: true }) })

  const request = (path, options) => fetch(base + path, options)
  const sign = (body) => createHmac('sha256', key).update(body).digest('hex')
  function command(state, sequence, forged = false, padding = '') {
    const body = JSON.stringify({ state, version: sequence }) + padding
    return request('/_banks/state', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Banks-Signature': forged ? '0'.repeat(64) : sign(body) },
      body,
    })
  }

  await start()
  const live = await request('/')
  assert.equal(live.headers.get('X-Banks-Website'), 'live')
  assert.equal(live.headers.get('Cache-Control'), 'no-store')
  assert.equal(live.headers.get('CDN-Cache-Control'), null)
  assert.equal((await request('/_banks/state')).status, 405)
  assert.equal((await command('paused', version, true)).status, 403)
  assert.equal((await command('paused', version, false, ' '.repeat(181))).status, 403)
  assert.equal((await command('paused', version - 121_000_000)).status, 400)
  assert.equal((await command('paused', version + 121_000_000)).status, 400)
  assert.equal((await command('wrong', version)).status, 400)
  assert.equal((await command('paused', version + .5)).status, 400)
  const pause = await command('paused', version + 2)
  assert.equal(pause.status, 200)
  assert.deepEqual(await pause.json(), { state: 'paused' })

  for (const [path, method] of [
    ['/', 'GET'], ['/about', 'GET'], ['/api/data', 'GET'], ['/rss.xml', 'GET'],
    ['/assets/public.js', 'GET'], ['/subscribe', 'POST'], ['/about', 'HEAD'],
  ]) {
    const response = await request(path, { method })
    assert.equal(response.status, 503)
    assert.equal(response.headers.get('X-Banks-Website'), 'paused')
    assert.equal(response.headers.get('Retry-After'), '3600')
    assert.equal(response.headers.get('Cache-Control'), 'no-store')
    assert.equal(response.headers.get('X-Robots-Tag'), 'noindex')
    const body = await response.text()
    if (method === 'HEAD') assert.equal(body, '')
    else {
      assert.match(body, /Please check back later/)
      assert.doesNotMatch(body, /billing|payment|overdue|invoice/i)
    }
  }
  assert.equal((await command('live', version + 1)).status, 409)
  assert.equal((await command('live', version + 2)).status, 409)
  assert.equal((await command('paused', version + 2)).status, 200)

  await stop()
  await start()
  assert.equal((await request('/')).status, 503)
  assert.equal((await command('live', version + 3)).status, 200)
  assert.equal((await command('paused', version + 2)).status, 409)
  assert.equal((await request('/')).headers.get('X-Banks-Website'), 'live')

  const raced = await Promise.all([command('paused', version + 4), command('live', version + 5)])
  assert.ok([200, 409].includes(raced[0].status))
  assert.equal(raced[1].status, 200)
  assert.equal((await request('/')).status, 200)
  assert.equal((await command('live', version + 5)).status, 200)
})
