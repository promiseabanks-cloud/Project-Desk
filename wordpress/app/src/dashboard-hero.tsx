import type { ReactNode } from 'react'

export type HeroStat = { label: string; value: ReactNode; note?: string; tone?: 'bad'; onClick?: () => void }

/** One flat lagoon panel: date, greeting, a plain-language summary, the main actions and the key numbers. */
export function DashboardHero({ title, eyebrow, lede, actions, stats }: {
  title: string
  eyebrow: string
  lede?: string
  actions?: ReactNode
  stats?: HeroStat[]
}) {
  return (
    <header className="dash-hero">
      <div className="dash-hero-top">
        <span className="eyebrow">{eyebrow}</span>
        <h1>{title}</h1>
        {lede && <p className="dash-lede">{lede}</p>}
        {actions && <div className="dash-actions">{actions}</div>}
      </div>
      {stats && stats.length > 0 && (
        <dl className="dash-stats" style={{ gridTemplateColumns: `repeat(${stats.length}, minmax(0, 1fr))` }}>
          {stats.map((s) => (
            <button key={s.label} type="button" className={`dash-stat${s.tone ? ` is-${s.tone}` : ''}`} onClick={s.onClick}>
              <dt>{s.label}</dt>
              <dd>{s.value}</dd>
              {s.note && <span className="dash-stat-note">{s.note}</span>}
            </button>
          ))}
        </dl>
      )}
    </header>
  )
}

export function firstName(full?: string) {
  return (full ?? '').trim().split(/\s+/)[0] ?? ''
}

export function timeGreeting() {
  const h = new Date().getHours()
  return h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening'
}

export function plural(n: number, one: string, many = `${one}s`) {
  return `${n} ${n === 1 ? one : many}`
}
