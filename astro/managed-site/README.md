# Banks managed website gate

This gate implements the client-site contract in [Project Desk overview](../../PROJECT-DESK-OVERVIEW.md#4-client-sites-other-than-wordpress-astro-and-others-work-for-codex). It accepts signed state changes at `POST /_banks/state` and checks the stored state before responding to public requests. A pause returns a neutral, uncached HTTP 503 page. An unavailable state store returns 503 without confirming a pause.

Create a separate configuration for each managed hostname. Set `BANKS_MANAGED_SITE_KEY` as a runtime secret using that site's 64-character derived key. Keep the master key on Project Desk.

## Astro with a server adapter

Copy this directory into the client project as `src/banks-managed`. Use server output. Preserve any existing Astro middleware by composing it after the gate with Astro's `sequence`.

Start with `src/banks-gate.js`:

```js
import { createAstroHandlers } from './banks-managed/astro.mjs'
import { createManagedGate } from './banks-managed/gate.mjs'
import { createNodeStore } from './banks-managed/node-store.mjs'

const store = createNodeStore(process.env.BANKS_MANAGED_STATE_DB)
export const handlers = createAstroHandlers(createManagedGate({
  store,
  key: process.env.BANKS_MANAGED_SITE_KEY,
}))
```

In `src/middleware.js`:

```js
import { handlers } from './banks-gate.js'
export const onRequest = handlers.onRequest
```

In `src/pages/_banks/state.js`:

```js
import { handlers } from '../../banks-gate.js'
export const prerender = false
export const ALL = handlers.ALL
```

Select durable storage for the adapter:

- **Node** uses the example above with Node 22.13+ and an absolute `BANKS_MANAGED_STATE_DB` on a persistent, access-controlled disk outside the public directory. Point workers on the same host at the same local database. For deployments with several hosts, use a shared PostgreSQL primary.
- **Vercel and other serverless Node hosts** use `createPostgresStore(query, site)` from `postgres-store.mjs` with a PostgreSQL primary and a unique per-host site identifier. The query callback takes SQL and a parameter array and returns `{ rows }`, as Node PostgreSQL clients such as `pg` do. Run this migration once using database administration credentials, then give the runtime account read and write access to this table.
  ```sql
  CREATE TABLE IF NOT EXISTS banks_website_state (
    site TEXT PRIMARY KEY,
    value TEXT NOT NULL
  );
  ```
- **Astro on Cloudflare** uses `cloudflareGate(env)` from `worker.mjs` through `createAstroHandlers`. With the current adapter, import `env` from `cloudflare:workers`. Export `WebsiteState` from the Worker entry and add the binding and migration shown below.

Astro middleware covers requests that pass through Astro. If the adapter, origin, or CDN serves any public files, static pages, or redirects before Astro sees them, put the edge gate below in front of the entire public hostname. Use a private Worker service binding for an Astro server origin, and use the edge gate as the state owner for that hostname. This includes direct requests for CSS, scripts, images, RSS, APIs, and forms.

## Static Astro and other sites via Cloudflare

Build the site normally, then deploy the following Worker configuration from a directory where the Astro build is in `dist` and the gate code is in `managed-site`.

```jsonc
{
  "name": "your-managed-site",
  "main": "./managed-site/worker.mjs",
  "compatibility_date": "2025-06-01",
  "assets": {
    "directory": "./dist",
    "binding": "ASSETS",
    "run_worker_first": true
  },
  "durable_objects": {
    "bindings": [{ "name": "WEBSITE_STATE", "class_name": "WebsiteState" }]
  },
  "migrations": [{ "tag": "v1", "new_sqlite_classes": ["WebsiteState"] }]
}
```

For an SSR origin Worker, replace the `assets` block with the service binding `"services": [{ "binding": "ORIGIN", "service": "your-astro-origin" }]` and disable its public route. Set the secret with `wrangler secret put BANKS_MANAGED_SITE_KEY`. Bind the gate to the client's public hostname, with a separate Worker and Durable Object namespace for each managed site. Keep the Durable Object namespace through deployments to preserve state.

## Caching and cutover

Configure every HTTP cache in front of the gate to bypass caching on the entire managed hostname, including all paths and `/_banks/state`. Purge existing cached responses at cutover. Requests served from a cache or an old site service worker can bypass the state check, so remove any existing site service-worker response cache for public routes. Keep the origin private if you use a gateway.

Before connecting Project Desk, verify that both a page and every category of otherwise separately served route return the live header. On staging, pause and restore from Project Desk and confirm the public responses change without a cache purge.

## Emergency restore and verification

Use **Resume** in Project Desk when available. If the controller is unavailable, load the site's secret into the deployment shell and run `node managed-site/restore.mjs https://client.example`. It uses the normal signed, versioned command and checks the home page afterward. A 409 means the site already holds a newer or conflicting command. Check clock sync and the current controller state before retrying. Leave the stored state and durable storage intact.

Run the HTTP contract test from the repo root:

```sh
node --test astro/managed-site/tests/gate.test.mjs
```
