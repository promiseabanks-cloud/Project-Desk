import { useEffect, useState, type ReactNode } from 'react'
import loop from './assets/ambient-loop.gif'
import still from './assets/ambient-still.webp'

export function DashboardHero({ title, eyebrow, client, children }: {
  title: string
  eyebrow: string
  client?: boolean
  children?: ReactNode
}) {
  const [motionAllowed, setMotionAllowed] = useState(() => matchMedia('(prefers-reduced-motion: no-preference)').matches)
  const [paused, setPaused] = useState(false)

  useEffect(() => {
    const setting = matchMedia('(prefers-reduced-motion: no-preference)')
    const change = () => setMotionAllowed(setting.matches)
    setting.addEventListener('change', change)
    return () => setting.removeEventListener('change', change)
  }, [])

  return (
    <header className={`dashboard-hero${client ? ' dashboard-hero-client' : ''}`}>
      <img className="dashboard-art" src={motionAllowed && !paused ? loop : still} width="680" height="400" alt="" />
      <div className="dashboard-intro">
        <span className="eyebrow">{eyebrow}</span>
        <h1>{title}</h1>
        {children && <div className="gap dashboard-actions">{children}</div>}
      </div>
      {motionAllowed && (
        <button type="button" className="dashboard-motion" onClick={() => setPaused(!paused)}>
          {paused ? 'Play motion' : 'Pause motion'}
        </button>
      )}
    </header>
  )
}
