import { useEffect, useState, type ReactNode } from 'react'

/** A flat header band: one colour, a label and a title. No imagery, so it costs nothing to load. */
/** Lagos time, to the minute. A small readout, like a terminal status bar. */
function Clock() {
  const [now, setNow] = useState(() => new Date())
  useEffect(() => {
    const id = window.setInterval(() => setNow(new Date()), 15000)
    return () => window.clearInterval(id)
  }, [])
  return <time className="dashboard-clock" dateTime={now.toISOString()}>{now.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Lagos' })} WAT</time>
}

export function DashboardHero({ title, eyebrow, lede, clear, client, children }: {
  title: string
  eyebrow: string
  lede?: string
  clear?: boolean
  client?: boolean
  children?: ReactNode
}) {
  return (
    <header className={`dashboard-hero${client ? ' dashboard-hero-client' : ''}`}>
      <div className="dashboard-intro">
        <div className="dashboard-bar">
          <span className="eyebrow">{eyebrow}</span>
          <Clock />
        </div>
        <h1>{title}<span className="dashboard-caret" aria-hidden="true" /></h1>
        {lede && (
          <p className="dashboard-lede">
            <span className={`dashboard-dot${clear ? ' is-clear' : ''}`} aria-hidden="true" />
            {lede}
          </p>
        )}
        {children && <div className="gap dashboard-actions">{children}</div>}
      </div>
    </header>
  )
}

export function plural(n: number, one: string, many = `${one}s`) {
  return `${n} ${n === 1 ? one : many}`
}
