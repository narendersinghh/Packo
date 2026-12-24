import { Head, Link } from '@inertiajs/react'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { cx, plain, shortDate, telLink, today } from '../../lib'
import { Badge, Card, Empty, go, Input, Note, Page, Tabs } from '../../ui'

interface Row { id: number; name: string; detail: string; phone?: string | null; ends: string | null }
interface Booking { id: number; from: string; until: string; late: boolean; move: number; job: { number: string; status: string; customer: string; route: string } | null }
interface Props { view: 'week' | 'day'; by: 'vehicle' | 'worker'; date: string; from: string; to: string; rows: Row[]; bookings: Booking[]; open: any[]; undated: number }

const add = (d: string, n: number) => { const x = new Date(`${d}T12:00:00Z`); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10) }
const weekday = (d: string) => new Intl.DateTimeFormat('en-IN', { weekday: 'short', timeZone: 'UTC' }).format(new Date(`${d}T12:00:00Z`))
const COLOUR: Record<string, string> = { booked: 'bg-brand-soft text-brand-text', packing: 'bg-accent-soft text-ink', loaded: 'bg-accent-soft text-ink', in_transit: 'bg-accent-soft text-ink', delivered: 'bg-good-soft text-good', closed: 'bg-good-soft text-good' }

const Name = ({ r, by }: { r: Row; by: string }) => <><span className="font-semibold break-words">{r.name}</span><span className="block text-sm font-normal text-muted">{r.detail}</span>{r.ends && (r.ends < today() ? <Badge tone="bad">{by === 'vehicle' ? 'Papers' : 'Licence'} expired</Badge> : <Badge tone="warn">{by === 'vehicle' ? 'Papers end' : 'Licence ends'} {shortDate(r.ends)}</Badge>)}</>

function Chip({ b, long }: { b: Booking; long?: boolean }) {
  if (!b.job) return <span className="block rounded-md bg-soft px-2 py-1 text-sm">Busy</span>
  return <Link href={`/jobs/${b.move}`} title={`${b.job.number}, ${b.job.customer}, ${plain(b.job.status)}`} className={cx('block rounded-md px-2 py-1 text-sm hover:underline', COLOUR[b.job.status])}><span className={cx('block font-medium', !long && 'truncate')}>{b.job.customer}</span><span className={cx('block', !long && 'truncate')}>{long ? [b.job.number, b.job.route, plain(b.job.status), `${shortDate(b.from)} to ${shortDate(b.until)}`].filter(Boolean).join(', ') : b.job.route || b.job.number}</span>{b.late && <span className="block font-semibold">Not back yet</span>}</Link>
}

export default function Dispatch({ view, by, date, from, to, rows, bookings, open, undated }: Props) {
  const set = (p: Record<string, any>) => go({ view, by, date, ...p })
  const days = view === 'week' ? Array.from({ length: 7 }, (_, i) => add(from, i)) : [from]
  const on = (id: number, d: string) => bookings.filter(b => b.id === id && b.from <= d && b.until >= d)
  const free = rows.filter(r => !on(r.id, from).length)
  const busy = rows.filter(r => on(r.id, from).length)
  const step = view === 'week' ? 7 : 1
  const what = by === 'vehicle' ? 'vehicles' : 'people'
  return (
    <Page title="Dispatch" note={view === 'week' ? `${shortDate(from)} to ${shortDate(to)}` : `${weekday(from)}, ${shortDate(from)}`} actions={<>
      <Tabs label="Show" value={by} onChange={v => set({ by: v })} items={[['vehicle', 'Vehicles'], ['worker', 'People']]} /><Tabs label="Period" value={view} onChange={v => set({ view: v })} items={[['week', 'Week'], ['day', 'Day']]} />
      <span className="flex items-center gap-1"><button className="btn-icon" aria-label={view === 'week' ? 'Previous week' : 'Previous day'} onClick={() => set({ date: add(date, -step) })}><ChevronLeft size={20} /></button><button className="btn" onClick={() => set({ date: today() })}>Today</button><button className="btn-icon" aria-label={view === 'week' ? 'Next week' : 'Next day'} onClick={() => set({ date: add(date, step) })}><ChevronRight size={20} /></button>
        <Input type="date" aria-label="Go to date" className="mt-0! w-auto!" value={date} onChange={e => e.target.value && set({ date: e.target.value })} /></span></>}>
      <Head title="Dispatch" />
      <div className="space-y-4">
        {open.length > 0 && <Card title="Loading in these days, not complete yet" flush><ul className="divide-y divide-line">{open.map(j => <li key={j.id}><Link href={`/jobs/${j.id}`} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 hover:bg-soft"><span><span className="font-medium">{shortDate(j.date)}, {j.customer}</span><span className="block text-sm text-muted">{[j.number, j.route, j.typed && `${j.typed} is typed on the job, so it is not on this board`].filter(Boolean).join(', ')}</span></span><span className="flex flex-wrap gap-1">{j.missing.map((m: string) => <Badge key={m} tone="warn">No {m}</Badge>)}</span></Link></li>)}</ul></Card>}
        {undated > 0 && <Note>{undated} {undated === 1 ? 'job has' : 'jobs have'} no loading date yet, so {undated === 1 ? 'it is' : 'they are'} not here. <Link className="font-semibold underline" href="/jobs">Open jobs</Link></Note>}
        {!rows.length ? <Card><Empty title={`No ${what} yet`}>A manager can add them on the {by === 'vehicle' ? 'Vehicles' : 'Workers'} page.</Empty></Card>
          : view === 'day' ? <div className="grid items-start gap-4 md:grid-cols-2">
            <Card title={`Free (${free.length})`} flush>{free.length ? <ul className="divide-y divide-line">{free.map(r => <li key={r.id} className="flex items-center justify-between gap-3 px-4 py-2.5"><span><Name r={r} by={by} /></span>{r.phone && <a className="link text-sm" href={telLink(r.phone)}>{r.phone}</a>}</li>)}</ul> : <Empty title={`No free ${what}`} />}</Card>
            <Card title={`Busy (${busy.length})`} flush>{busy.length ? <ul className="divide-y divide-line">{busy.map(r => <li key={r.id} className="space-y-1.5 px-4 py-2.5"><span className="block"><Name r={r} by={by} />{on(r.id, from).length > 1 && <> <Badge tone="bad">Two jobs</Badge></>}</span>{on(r.id, from).map(b => <Chip key={b.move} b={b} long />)}</li>)}</ul> : <Empty title="Everything is free" />}</Card></div>
          : <><Card flush className="xl:hidden"><ul className="divide-y divide-line">{rows.map(r => { const list = bookings.filter(b => b.id === r.id && b.from <= to && b.until >= from)
              return <li key={r.id} className="grid gap-2 px-4 py-3 sm:grid-cols-[12rem_1fr]"><span><Name r={r} by={by} /></span><span className="space-y-1.5">{list.length ? list.map(b => <Chip key={b.move} b={b} long />) : <span className="text-muted">Free all week</span>}{days.some(d => on(r.id, d).length > 1) && <Badge tone="bad">Two jobs on one day</Badge>}</span></li> })}</ul></Card>
          <div className="card max-xl:hidden"><table className="w-full table-fixed border-separate border-spacing-0"><thead><tr><th className="w-40 border-r border-b border-line bg-surface px-3 py-2 text-left text-sm font-medium text-muted">{by === 'vehicle' ? 'Vehicle' : 'Person'}</th>
            {days.map(d => <th key={d} scope="col" className={cx('border-b border-line px-1 py-2 text-center text-sm font-medium', d === today() && 'bg-accent-soft')}><button className="rounded px-1 hover:underline" aria-label={`Show ${weekday(d)} ${shortDate(d)}`} onClick={() => set({ view: 'day', date: d })}>{weekday(d)} {+d.slice(8)}</button><span className="block font-normal text-muted">{rows.filter(r => !on(r.id, d).length).length} free</span></th>)}</tr></thead>
            <tbody>{rows.map(r => <tr key={r.id}><th scope="row" className="border-r border-b border-line bg-surface px-3 py-2 text-left align-top text-[0.9375rem]"><Name r={r} by={by} /></th>
              {days.map(d => { const list = on(r.id, d); return <td key={d} className={cx('border-b border-line p-1 align-top', list.length > 1 && 'bg-bad-soft', d === today() && list.length < 2 && 'bg-accent-soft/40')}>{list.length ? <div className="space-y-1">{list.map(b => <Chip key={b.move} b={b} />)}{list.length > 1 && <span className="block px-1 text-sm font-semibold text-bad">Two jobs</span>}</div> : <span className="block py-1 text-center text-sm text-muted">Free</span>}</td> })}</tr>)}</tbody></table></div></>}
      </div>
    </Page>
  )
}
