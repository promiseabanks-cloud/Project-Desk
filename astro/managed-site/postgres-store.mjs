import { applyValue, readValue } from './state-sql.mjs'

// query(text, parameters) must return { rows } from the same primary database.
export function createPostgresStore(query, site) {
  if (!site) throw new Error('A unique managed website identifier is required.')
  const read = async () => (await query(readValue, [site])).rows[0]?.value
  return {
    read,
    async apply(value) {
      const { rows } = await query(applyValue('"C"'), [site, value])
      return rows[0]?.value ?? read()
    },
  }
}
