import { Head, router } from '@inertiajs/react'
import { compact, cx, minutes, PERIODS, plain, shortDate, useShared } from '../../lib'
import { userName } from '../../parts/forms'
import { Bars, Card, Check, Empty, go, Page, Select, Table, Tabs } from '../../ui'

const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const pct = (n: number | null) => (n == null ? '' : `${n}%`)
const month = (d: string) => new Intl.DateTimeFormat('en-IN', { month: 'short', year: '2-digit' }).format(new Date(`${d}T12:00:00`))
const clock = (h: number) => `${h % 12 || 12} ${h < 12 ? 'am' : 'pm'}`
const Stat = ({ label, value }: { label: string; value: string | number }) => <div className="card p-4"><p className="text-sm text-muted">{label}</p><p className="num mt-1 text-2xl font-bold">{value}</p></div>

function Trend({ by, days }: { by: string; days: { day: string; calls: number; connected: number; missed: number }[] }) {
  const max = Math.max(1, ...days.map(d => d.calls))
  const name = (d: string) => (by === 'month' ? month(d) : shortDate(d))
  return <>
    <p className="mb-3 flex flex-wrap gap-4 text-sm"><span className="flex items-center gap-1.5"><span aria-hidden className="size-3 rounded-sm bg-brand" />Spoke</span><span className="flex items-center gap-1.5"><span aria-hidden className="size-3 rounded-sm bg-brand/30" />Other calls</span></p>
    <div className="flex h-40 items-end gap-0.5 border-b border-line" aria-hidden>{days.map(d => (
      <div key={d.day} title={`${name(d.day)}: ${d.calls} calls, spoke ${d.connected}, missed ${d.missed}`} className="flex h-full min-w-0 flex-1 flex-col justify-end hover:bg-soft">
        <div className="mx-auto w-full max-w-8 rounded-t-sm bg-brand/30" style={{ height: `${((d.calls - d.connected) / max) * 100}%` }} /><div className="mx-auto mt-px w-full max-w-8 bg-brand" style={{ height: `${(d.connected / max) * 100}%` }} /></div>))}</div>
    <p className="mt-1 flex justify-between text-sm text-muted" aria-hidden><span>{name(days[0].day)}</span><span>Most: {max}</span>{days.length > 1 && <span>{name(days[days.length - 1].day)}</span>}</p>
    <details className="mt-2 text-sm"><summary className="link w-fit">Show as a table</summary><Table head={<><th className="th">{by === 'month' ? 'Month' : 'Day'}</th><th className="th text-right">Calls</th><th className="th text-right">Spoke</th><th className="th text-right">Missed</th></>}>{days.filter(d => d.calls).map(d => <tr key={d.day}><td className="td">{name(d.day)}</td><td className="td num text-right">{d.calls}</td><td className="td num text-right">{d.connected}</td><td className="td num text-right">{d.missed}</td></tr>)}</Table></details>
  </>
}

/** Darker means that more calls were answered. The number in each box is the calls made. */
function Hours({ hours }: { hours: { day: number; hour: number; calls: number; connected: number }[] }) {
  const at = new Map(hours.map(h => [`${h.day}-${h.hour}`, h]))
  const from = Math.min(9, ...hours.map(h => h.hour)), to = Math.max(20, ...hours.map(h => h.hour))
  const columns = Array.from({ length: to - from + 1 }, (_, i) => from + i)
  const best = [...hours].filter(h => h.calls >= 5).sort((a, b) => b.connected / b.calls - a.connected / a.calls)[0]
  return <>
    <div className="relative overflow-x-auto"><table className="w-full min-w-140 table-fixed border-separate border-spacing-0.5 text-center text-sm"><caption className="sr-only">Calls made by weekday and hour</caption>
      <thead><tr><th className="w-10"><span className="sr-only">Day</span></th>{columns.map(h => <th key={h} scope="col" className="font-normal text-muted">{clock(h)}</th>)}</tr></thead>
      <tbody>{DAYS.map((d, i) => <tr key={d}><th scope="row" className="text-left font-normal text-muted">{d}</th>{columns.map(h => { const x = at.get(`${i}-${h}`); const share = x ? x.connected / x.calls : 0; return <td key={h} title={x ? `${d} ${clock(h)}: ${x.calls} calls, spoke ${x.connected}` : undefined} className={cx('num h-8 rounded-sm', share > 0.5 && 'text-brand-ink')} style={{ background: x ? `color-mix(in srgb, var(--c-brand) ${Math.round(10 + share * 90)}%, var(--c-surface))` : 'var(--c-soft)' }}>{x?.calls ?? ''}{x && <span className="sr-only"> calls, spoke {x.connected}</span>}</td> })}</tr>)}</tbody></table></div>
    <p className="mt-2 text-sm text-muted">The number is calls made. A darker box means that more of them were answered.{best && ` Best so far: ${DAYS[best.day]} at ${clock(best.hour)}, ${Math.round((best.connected / best.calls) * 100)}% answered.`}</p>
  </>
}

export default function Report({ period, person, people, hours, trend, outcomes, creditDays, board, boardHidden }: { period: string; person: number | null; people: any[]; hours: any[]; trend: any; outcomes: Record<string, number>; creditDays: number; board: any[] | null; boardHidden: boolean }) {
  const { user, lookups } = useShared()
  const sum = (k: string) => people.reduce((n, p) => n + p[k], 0)
  const none = <Empty title="No calls in this period">Start on the Next call page, or use the Call button on a lead.</Empty>
  const right = (l: string) => <th className="th text-right">{l}</th>
  const set = (p: Record<string, any>) => go({ period, person: user.manage ? person : undefined, ...p })
  return (
    <Page title="Reports" actions={<><Tabs label="Report" value="calls" onChange={t => t !== 'calls' && router.get('/reports', { tab: t, period })} items={[['leads', 'Leads'], ['calls', 'Calls'], ['money', 'Money']]} />
      {user.manage && <Select aria-label="Person" className="mt-0! w-auto!" value={person ?? ''} onChange={e => set({ person: e.target.value })}><option value="">Everyone</option>{lookups.users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select>}
      <Select aria-label="Period" className="mt-0! w-auto!" value={period} onChange={e => set({ period: e.target.value })}>{PERIODS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></>}>
      <Head title="Call report" />
      <div className="space-y-4">
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4"><Stat label="Calls made" value={sum('made')} /><Stat label="Spoke to the customer" value={sum('connected')} /><Stat label="Missed calls" value={sum('missed')} /><Stat label="Talk time" value={minutes(sum('talk'))} /></div>
        <Card title="By person" flush>{people.length ? <Table head={<><th className="th">Person</th>{right('Made')}{right('Spoke')}{right('Missed')}{right('Talk time')}{right('Leads reached')}{right('Bookings')}{right('Value')}{right('Conversion')}</>}>
          {people.map(p => <tr key={p.user_id}><td className="td font-medium">{userName(lookups.users, p.user_id)}</td><td className="td num text-right">{p.made}</td><td className="td num text-right">{p.connected}</td><td className="td num text-right">{p.missed}</td><td className="td num text-right whitespace-nowrap">{minutes(p.talk)}</td><td className="td num text-right">{p.reached}</td><td className="td num text-right">{p.bookings}</td><td className="td num text-right">{compact(p.value)}</td><td className="td num text-right font-semibold">{pct(p.conversion)}</td></tr>)}</Table> : none}
          <p className="px-4 py-3 text-sm text-muted">A booking counts for the last person who spoke to the customer in the {creditDays} days before it. Bookings and value are for bookings made in this period. Conversion looks at the leads reached in this period and shows how many were booked, even later. Times come from the phone app, or from what people typed.</p></Card>
        {board && <Card title="Leaderboard" flush actions={user.admin && <Check label="Hide from sales staff" className="text-sm" checked={boardHidden} onChange={e => router.post('/reports/calls/leaderboard', { hidden: e.target.checked }, { preserveScroll: true })} />}>
          {board.length ? <Table head={<><th className="th w-14">Rank</th><th className="th">Person</th>{right('Bookings')}{user.manage && right('Value')}{right('Leads reached')}{right('Calls made')}{right('Talk time')}{right('Conversion')}</>}>{board.map(p => <tr key={p.user_id} className={p.user_id === user.id ? 'bg-accent-soft' : ''}><td className="td num text-lg font-bold">{p.rank}</td><td className="td font-medium">{userName(lookups.users, p.user_id)}{p.user_id === user.id && ' (you)'}</td><td className="td num text-right font-semibold">{p.bookings}</td>{user.manage && <td className="td num text-right">{compact(p.value)}</td>}<td className="td num text-right">{p.reached}</td><td className="td num text-right">{p.made}</td><td className="td num text-right whitespace-nowrap">{minutes(p.talk)}</td><td className="td num text-right">{pct(p.conversion)}</td></tr>)}</Table> : <Empty title="Nobody has called in this period" />}</Card>}
        <Card title={trend.by === 'month' ? 'Calls by month' : 'Calls by day'}>{trend.days.some((d: any) => d.calls) ? <Trend {...trend} /> : none}</Card>
        <div className="grid items-start gap-4 lg:grid-cols-[2fr_1fr]"><Card title="When customers answer">{hours.length ? <Hours hours={hours} /> : none}</Card>
          <Card title="What happened on calls">{Object.keys(outcomes).length ? <Bars rows={Object.entries(outcomes).map(([k, v]) => ({ label: k === 'connected' ? 'Spoke' : plain(k), value: v }))} /> : none}</Card></div>
      </div>
    </Page>
  )
}
