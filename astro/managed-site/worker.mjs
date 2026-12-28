import { DurableObject } from 'cloudflare:workers'
import { createManagedGate, isStateRoute } from './gate.mjs'
import { applyValue, createTable, readValue } from './state-sql.mjs'

export class WebsiteState extends DurableObject {
  constructor(context, env) {
    super(context, env)
    this.sql = context.storage.sql
    this.sql.exec(createTable)
  }

  read() {
    return this.sql.exec(readValue, 'site').toArray()[0]?.value ?? null
  }

  apply(value) {
    return this.sql.exec(applyValue('BINARY'), 'site', value).toArray()[0]?.value ?? this.read()
  }
}

export function cloudflareGate(env) {
  const store = env.WEBSITE_STATE.getByName('website')
  return createManagedGate({ key: env.BANKS_MANAGED_SITE_KEY, store })
}

export default {
  fetch(request, env) {
    const gate = cloudflareGate(env)
    if (isStateRoute(request)) return gate.command(request)
    const upstream = env.ORIGIN ?? env.ASSETS
    return gate.publicResponse(request, () => upstream.fetch(request))
  },
}
