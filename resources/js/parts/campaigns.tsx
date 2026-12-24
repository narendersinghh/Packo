import { Link } from '@inertiajs/react'
import { cx, money } from '../lib'
import type { Tone } from '../ui'

export interface Campaign {
  id: number; name: string; status: string; note: string | null; per_minute: number; scheduled_at: string | null; started_at: string | null; finished_at: string | null; created_at: string
  template: string; category: string; by: string | null; states: Record<string, number>; cost: { estimate: number | null; actual: number | null }
}
export const STATUS: Record<string, [string, Tone]> = { draft: ['Draft', 'plain'], scheduled: ['Planned', 'info'], running: ['Sending', 'warn'], paused: ['Paused', 'bad'], done: ['Finished', 'good'], stopped: ['Ended', 'plain'] }
export const STATES: Record<string, [string, Tone]> = { waiting: ['Waiting', 'plain'], left_out: ['Left out', 'plain'], queued: ['Being sent', 'info'], sent: ['Sent', 'info'], delivered: ['Delivered', 'good'], read: ['Read', 'good'], failed: ['Failed', 'bad'] }
export const total = (s: Record<string, number>) => Object.entries(s).reduce((n, [k, v]) => (k === 'left_out' ? n : n + v), 0)
export const NO_PRICE = 'No price entered'
export const cost = (paise: number | null) => (paise == null ? NO_PRICE : money(paise))

export const Sections = ({ at }: { at: 'campaigns' | 'templates' }) => (
  <nav aria-label="Campaign pages" className="mb-4 flex w-fit gap-1 rounded-lg bg-soft p-1">{([['campaigns', 'Campaigns', '/campaigns'], ['templates', 'Templates', '/campaigns/templates']] as const).map(([k, l, href]) =>
    <Link key={k} href={href} aria-current={at === k ? 'page' : undefined} className={cx('flex min-h-10 items-center rounded-md px-3 text-sm font-semibold sm:min-h-8', at === k ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}>{l}</Link>)}</nav>
)
