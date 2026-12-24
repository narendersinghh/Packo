import { Head, Link } from '@inertiajs/react'
import { Phone } from 'lucide-react'
import { useState } from 'react'
import { compact, cx, PERIODS, plain, shortDate, useShared, waLink, when } from '../lib'
import { CallForm, Due, userName } from '../parts/forms'
import { Badge, Bars, Card, Empty, go, Page, Select } from '../ui'

function Trend({ days }: { days: { day: string; value: number }[] }) {
  const [at, setAt] = useState<number | null>(null)
  const max = Math.max(1, ...days.map(d => d.value))
  const shown = at === null ? null : days[at]
  return (
    <div>
      <p className="mb-2 h-6 text-sm text-muted" aria-live="polite">{shown ? `${shortDate(shown.day)}: ${shown.value} leads` : `Highest day: ${max} leads`}</p>
      <div className="flex h-40 items-end gap-px border-b border-line" onMouseLeave={() => setAt(null)} role="img" aria-label={`New leads per day, ${days.reduce((a, d) => a + d.value, 0)} in total`}>
        {days.map((d, i) => <div key={d.day} className="flex h-full flex-1 items-end" onMouseEnter={() => setAt(i)} onClick={() => setAt(i)}><div className={cx('w-full rounded-t-sm', at === i ? 'bg-ink' : 'bg-brand')} style={{ height: `${(d.value / max) * 100}%`, minHeight: d.value ? 3 : 0 }} /></div>)}
      </div>
      <div className="mt-1 flex justify-between text-sm text-muted"><span>{shortDate(days[0]?.day)}</span><span>{shortDate(days.at(-1)?.day)}</span></div>
    </div>
  )
}

export default function Dashboard(p: any) {
  const { user, lookups } = useShared()
  const [call, setCall] = useState<any>(null)
  const s = p.stats
  const stat = (label: string, value: string, href: string, tone?: string) => (
    <Link href={href} className="card block p-4 hover:border-brand"><span className="block text-sm text-muted">{label}</span><span className={cx('num mt-1 block text-2xl font-bold', tone)}>{value}</span></Link>
  )
  return (
    <Page title={`Hello, ${user.name.split(' ')[0]}`} actions={<Select aria-label="Period" className="mt-0! w-auto!" value={p.period} onChange={e => go({ period: e.target.value })}>{PERIODS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>}>
      <Head title="Dashboard" />
      <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
        {stat('New leads', String(s.leads), '/leads')}
        {stat('Booked', String(s.booked), `/reports?period=${p.period}`)}
        {stat('Open value', compact(s.open_value), '/leads?view=board')}
        {stat('Money received', compact(s.collected), '/payments')}
        {stat('Still to collect', compact(s.due), '/money-reports')}
        {stat('Late follow-ups', String(s.overdue_follow), '/leads?follow=overdue&sort=follow_up', s.overdue_follow ? 'text-bad' : '')}
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <Card title="Follow up today" actions={<Link className="link text-sm" href="/leads?follow=due&sort=follow_up">See all</Link>} flush>
          {p.followUps.length ? <ul className="divide-y divide-line">{p.followUps.map((l: any) => (
            <li key={l.id} className="flex items-center gap-3 px-4 py-2.5">
              <Link href={`/leads/${l.id}`} className="min-w-0 flex-1"><span className="font-medium">{l.name}</span> <Due at={l.next_follow_up_at} /><span className="block text-sm text-muted">{when(l.next_follow_up_at)}{l.pickup_city && `, ${l.pickup_city} to ${l.drop_city ?? '?'}`}</span></Link>
              <a className="btn max-sm:hidden lg:max-xl:hidden" href={waLink(l.phone)} target="_blank" rel="noopener">WhatsApp</a>
              <button className="btn" onClick={() => setCall(l)}><Phone size={16} aria-hidden /> Call</button>
            </li>))}</ul> : <Empty title="No follow-ups are due today" />}
        </Card>
        <Card title="Moves this week" actions={<Link className="link text-sm" href="/jobs">All jobs</Link>} flush>
          {p.moves.length ? <ul className="divide-y divide-line">{p.moves.map((m: any) => (
            <li key={m.id}><Link href={`/jobs/${m.id}`} className="flex items-center justify-between gap-3 px-4 py-2.5 hover:bg-soft"><span className="min-w-0"><span className="font-medium">{m.lead?.name}</span><span className="block truncate text-sm text-muted">{[m.lead?.pickup_city, m.lead?.drop_city].filter(Boolean).join(' to ')}{!m.vehicle_number && ', no vehicle yet'}</span></span>
              <span className="text-right text-sm">{shortDate(m.loading_date)}<span className="block text-muted">{plain(m.status)}</span></span></Link></li>))}</ul> : <Empty title="No loading planned in the next 7 days" />}
        </Card>
        <Card title="New leads per day"><Trend days={p.days} /></Card>
        <Card title="Leads by stage"><Bars rows={lookups.stages.map(x => ({ label: x.name, value: Number(p.stages[x.id] ?? 0), color: x.color }))} /></Card>
        <Card title="Where leads came from">{p.sources.length ? <Bars rows={p.sources.map((r: any) => ({ label: lookups.sources.find(x => x.id === r.source_id)?.name ?? 'Not known', value: r.total, note: `(${r.booked} booked)` }))} /> : <Empty title="No leads in this period" />}</Card>
        {p.team.length > 0 && <Card title="Open tasks by person" flush><ul className="divide-y divide-line">{p.team.map((t: any) => <li key={t.user_id} className="flex justify-between px-4 py-2.5"><span>{userName(lookups.users, t.user_id)}</span><span className="flex gap-2">{t.late > 0 && <Badge tone="bad">{t.late} late</Badge>}<Badge>{t.pending} open</Badge></span></li>)}</ul></Card>}
        <Card title="Latest activity" className="lg:col-span-2" flush>
          {p.activity.length ? <ul className="divide-y divide-line">{p.activity.map((a: any) => <li key={a.id} className="px-4 py-2.5"><Link className="font-medium hover:underline" href={`/leads/${a.lead_id}`}>{a.lead?.name}</Link>: {a.body.split('\n')[0]}<span className="block text-sm text-muted">{a.user?.name ?? 'Packo'}, {when(a.created_at)}</span></li>)}</ul> : <Empty title="Nothing yet">Add your first lead with the New lead button.</Empty>}
        </Card>
      </div>
      {call && <CallForm lead={call} onClose={() => setCall(null)} />}
    </Page>
  )
}
