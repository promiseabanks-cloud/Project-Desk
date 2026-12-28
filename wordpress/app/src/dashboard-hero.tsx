import type { ReactNode } from 'react'

/** A flat header band: one colour, a label and a title. No imagery, so it costs nothing to load. */
export function DashboardHero({ title, eyebrow, lede, client, children }: {
  title: string
  eyebrow: string
  lede?: string
  client?: boolean
  children?: ReactNode
}) {
  return (
    <header className={`dashboard-hero${client ? ' dashboard-hero-client' : ''}`}>
      <div className="dashboard-intro">
        <span className="eyebrow">{eyebrow}</span>
        <h1>{title}</h1>
        {lede && <p className="dashboard-lede">{lede}</p>}
        {children && <div className="gap dashboard-actions">{children}</div>}
      </div>
    </header>
  )
}

export function plural(n: number, one: string, many = `${one}s`) {
  return `${n} ${n === 1 ? one : many}`
}
