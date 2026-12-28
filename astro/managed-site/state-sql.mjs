// The fixed-width timestamp prefix sorts chronologically using the binary/C collation.
export const createTable = `
  CREATE TABLE IF NOT EXISTS banks_website_state (
    site TEXT PRIMARY KEY,
    value TEXT NOT NULL
  )
`

export const readValue = 'SELECT value FROM banks_website_state WHERE site = $1'

export function applyValue(collation) {
  return `
    INSERT INTO banks_website_state (site, value) VALUES ($1, $2)
    ON CONFLICT (site) DO UPDATE SET value = EXCLUDED.value
    WHERE SUBSTR(EXCLUDED.value, 1, 16) COLLATE ${collation} > SUBSTR(banks_website_state.value, 1, 16)
    RETURNING value
  `
}
