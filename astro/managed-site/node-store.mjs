import { DatabaseSync } from 'node:sqlite'
import { applyValue, createTable, readValue } from './state-sql.mjs'

export function createNodeStore(path) {
  if (!path || path === ':memory:') throw new Error('A persistent website state database path is required.')
  const database = new DatabaseSync(path)
  database.exec('PRAGMA busy_timeout = 5000')
  database.exec(createTable)
  const readState = database.prepare(readValue)
  const writeState = database.prepare(applyValue('BINARY'))
  const read = () => readState.get({ $1: 'site' })?.value
  return {
    read,
    apply(value) {
      return writeState.get({ $1: 'site', $2: value })?.value ?? read()
    },
    close: () => database.close(),
  }
}
