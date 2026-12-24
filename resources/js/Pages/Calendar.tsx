import { Head, Link, router, useForm } from '@inertiajs/react'
import { ChevronLeft, ChevronRight, Plus } from 'lucide-react'
import { useState } from 'react'
import { cx, date, inputTime, time, today, useShared } from '../lib'
import { Area, Card, Empty, Field, go, Input, Modal, Page, Tabs } from '../ui'

const TONE: Record<string, [string, string]> = { late: ['bg-bad-soft text-bad', 'Late task'], task: ['bg-info-soft text-info', 'Task'], survey: ['bg-warn-soft text-warn', 'Survey'], job: ['bg-good-soft text-good', 'Loading'], event: ['bg-accent-soft text-ink', 'Event'], follow_up: ['bg-soft text-ink', 'Follow-up'] }

function EventForm({ event, day, onClose }: { event?: any; day?: string; onClose: () => void }) {
  const f = useForm({ title: event?.title ?? '', starts_at: inputTime(event?.starts_at) || `${day}T11:00`, ends_at: inputTime(event?.ends_at) || `${day}T12:00`, notes: event?.notes ?? '', lead_id: event?.lead_id ?? null })
  const o = { preserveScroll: true, onSuccess: onClose }
  // An event that moves behind its own end takes the end along.
  const start = (at: string) => f.setData(d => ({ ...d, starts_at: at, ends_at: at && d.ends_at <= at ? new Date(Date.parse(`${at.slice(0, 16)}Z`) + 36e5).toISOString().slice(0, 16) : d.ends_at }))
  return (
    <Modal title={event ? 'Edit event' : 'New event'} onClose={onClose} footer={<>{event && <button className="btn-bad mr-auto" onClick={() => router.delete(`/events/${event.id}`, o)}>Delete</button>}<button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => (event ? f.put(`/events/${event.id}`, o) : f.post('/events', o))}>Save event</button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Title" className="sm:col-span-2" error={f.errors.title}><Input data-focus value={f.data.title} onChange={e => f.setData('title', e.target.value)} /></Field>
        <Field label="Starts" error={f.errors.starts_at}><Input type="datetime-local" value={f.data.starts_at} onChange={e => start(e.target.value)} /></Field>
        <Field label="Ends" error={f.errors.ends_at}><Input type="datetime-local" value={f.data.ends_at} onChange={e => f.setData('ends_at', e.target.value)} /></Field>
        <Field label="Notes" className="sm:col-span-2" error={f.errors.notes}><Area value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
      </div>
    </Modal>
  )
}

export default function Calendar({ month, from, days, who, items }: { month: string; from: string; days: number; who: string; items: any[] }) {
  const { user } = useShared()
  const [picked, setPicked] = useState(today().startsWith(month) ? today() : `${month}-01`)
  const [form, setForm] = useState<{ event?: any; day?: string } | null>(null)
  const add = (d: string, n: number) => { const x = new Date(`${d}T12:00:00Z`); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10) }
  const shift = (n: number) => { const x = new Date(`${month}-15T12:00:00Z`); x.setUTCMonth(x.getUTCMonth() + n); const m = x.toISOString().slice(0, 7); setPicked(m === today().slice(0, 7) ? today() : `${m}-01`); go({ month: m, who }) }
  const byDay: Record<string, any[]> = {}
  items.forEach(i => (byDay[inputTime(i.at).slice(0, 10)] ??= []).push(i))
  const list = byDay[picked] ?? []
  const entry = (i: any) => <><span className="font-medium">{i.title}</span><span className="block text-sm">{i.allDay ? 'All day' : time(i.at)}, {TONE[i.kind][1].toLowerCase()}{i.detail && `, ${i.detail}`}</span></>
  return (
    <Page title={new Intl.DateTimeFormat('en-IN', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${month}-15T00:00:00Z`))} actions={<>
      {user.manage && <Tabs label="Whose" value={who} onChange={w => go({ month, who: w })} items={[['team', 'Team'], ['me', 'Mine']]} />}
      <button className="btn-icon" aria-label="Previous month" onClick={() => shift(-1)}><ChevronLeft size={20} /></button><button className="btn" onClick={() => { setPicked(today()); go({ who }) }}>Today</button><button className="btn-icon" aria-label="Next month" onClick={() => shift(1)}><ChevronRight size={20} /></button>
      <Link className="btn" href="/calendar-feed">Show on my phone</Link>
      <button className="btn-primary" onClick={() => setForm({ day: picked })}><Plus size={17} aria-hidden /> New event</button></>}>
      <Head title="Calendar" />
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="card overflow-hidden">
          <div className="grid grid-cols-7 border-b border-line bg-soft text-center text-sm text-muted">{['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map(d => <div key={d} className="py-2">{d}</div>)}</div>
          <div className="grid grid-cols-7">
            {Array.from({ length: Math.round(days / 7) * 7 }, (_, n) => add(from, n)).map(d => {
              const day = byDay[d] ?? []
              return (
                <button key={d} aria-pressed={d === picked} aria-label={`${date(d)}, ${day.length} items`} onClick={() => setPicked(d)} className={cx('min-h-16 min-w-0 border-r border-b border-line p-1 text-left align-top sm:min-h-28 [&:nth-child(7n)]:border-r-0', !d.startsWith(month) && 'bg-soft/50 text-muted', d === picked && 'outline-2 -outline-offset-2 outline-brand')}>
                  <span className={cx('num inline-grid size-7 place-items-center rounded-full text-sm', d === today() && 'bg-brand font-bold text-brand-ink')}>{+d.slice(8)}</span>
                  <span className="hidden sm:block">{day.slice(0, 3).map((i, k) => <span key={k} className={cx('mt-0.5 block truncate rounded px-1 text-[0.8rem]', TONE[i.kind][0])}>{i.title.replace(/^(Follow up|Loading|Survey): /, '')}</span>)}{day.length > 3 && <span className="px-1 text-sm text-muted">{day.length - 3} more</span>}</span>
                  {day.length > 0 && <span className="num ml-1 text-sm text-brand-text sm:hidden">{day.length}</span>}
                </button>)
            })}
          </div>
        </div>
        <Card title={date(picked)} flush>
          {list.length ? <ul className="space-y-2 px-3 pb-3">{list.map((i, k) => <li key={k}>{i.event ? <button className={cx('w-full rounded-lg p-2.5 text-left', TONE[i.kind][0])} onClick={() => setForm({ event: i.event })}>{entry(i)}</button> : <Link href={i.url} className={cx('block rounded-lg p-2.5', TONE[i.kind][0])}>{entry(i)}</Link>}</li>)}</ul> : <Empty title="Nothing planned" />}
        </Card>
      </div>
      {form && <EventForm {...form} onClose={() => setForm(null)} />}
    </Page>
  )
}
