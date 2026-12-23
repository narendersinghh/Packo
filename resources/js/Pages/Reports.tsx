import { Head, router } from '@inertiajs/react'
import { compact, cx, minutes, money, PERIODS, plain, useShared } from '../lib'
import { userName } from '../parts/forms'
import { Bars, Card, Empty, go, Page, Select, Table, Tabs } from '../ui'

const pct = (a: number, b: number) => (b ? `${Math.round((a / b) * 100)}%` : '')
const Stat = ({ label, value }: { label: string; value: string | number }) => <div className="card p-4"><p className="text-sm text-muted">{label}</p><p className="num mt-1 text-2xl font-bold">{value}</p></div>

export default function Reports({ tab, period, data: d }: { tab: string; period: string; data: any }) {
  const { lookups } = useShared()
  const source = (id: number) => lookups.sources.find(s => s.id === id)?.name ?? 'Not known'
  const table = (title: string, first: string, rows: any[], name: (id: number) => string) => (
    <Card title={title} flush>{rows.length ? <Table head={<><th className="th">{first}</th><th className="th text-right">Leads</th><th className="th text-right">Booked</th><th className="th text-right">Rate</th><th className="th text-right">Value</th></>}>{rows.map(r => <tr key={r.id ?? 0}><td className="td">{name(r.id)}</td><td className="td num text-right">{r.total}</td><td className="td num text-right">{r.booked}</td><td className="td num text-right font-semibold">{pct(r.booked, r.total)}</td><td className="td num text-right">{compact(r.value)}</td></tr>)}</Table> : <Empty title="No leads in this period" />}</Card>
  )
  return (
    <Page title="Reports" actions={<><Tabs label="Report" value={tab} onChange={t => (t === 'calls' ? router.get('/reports/calls', { period }) : go({ tab: t, period }))} items={[['leads', 'Leads'], ['calls', 'Calls'], ['money', 'Money']]} />{tab !== 'money' && <Select aria-label="Period" className="mt-0! w-auto!" value={period} onChange={e => go({ tab, period: e.target.value })}>{PERIODS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>}</>}>
      <Head title="Reports" />
      {tab === 'leads' && <div className="space-y-4">
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4"><Stat label="New leads" value={d.total} /><Stat label="Of these, booked" value={`${d.booked}${d.total ? ` (${pct(d.booked, d.total)})` : ''}`} /><Stat label="Lost in this period" value={d.lost} /><Stat label="Average days to book" value={d.days_to_book || '0'} /></div>
        <div className="grid items-start gap-4 lg:grid-cols-2">{table('By source', 'Source', d.sources, source)}{table('By owner', 'Person', d.owners, id => userName(lookups.users, id))}
          <Card title="How far leads got"><Bars rows={lookups.stages.filter(s => s.kind !== 'lost').map(s => ({ label: s.name, value: Number(d.funnel[s.id] ?? 0), color: s.color, note: pct(Number(d.funnel[s.id] ?? 0), d.total) }))} /><p className="mt-3 text-sm text-muted">Leads from this period that were ever in each stage.</p></Card>
          <Card title="Why leads were lost">{d.reasons.length ? <Bars rows={d.reasons.map((r: any) => ({ label: lookups.lostReasons.find(x => x.id === r.id)?.name ?? 'Other', value: Number(r.total) }))} /> : <Empty title="No lost leads in this period" />}</Card></div>
      </div>}
      {tab === 'calls' && <div className="space-y-4">
        <Card title="Calls and bookings by person" flush>{d.people.length ? <Table head={<><th className="th">Person</th><th className="th text-right">Calls</th><th className="th text-right">Spoke</th><th className="th text-right">Talk time</th><th className="th text-right">Leads reached</th><th className="th text-right">Interested</th><th className="th text-right">Booked</th><th className="th text-right">Conversion</th><th className="th text-right">Value</th></>}>
          {d.people.map((r: any) => <tr key={r.user_id}><td className="td font-medium">{userName(lookups.users, r.user_id)}</td><td className="td num text-right">{r.calls}</td><td className="td num text-right">{r.connected}</td><td className="td num text-right whitespace-nowrap">{minutes(r.talk)}</td><td className="td num text-right">{r.reached}</td><td className="td num text-right">{r.interested}</td><td className="td num text-right">{r.bookings}</td><td className={cx('td num text-right font-bold')}>{pct(r.bookings, r.reached) || '0%'}</td><td className="td num text-right">{compact(r.value)}</td></tr>)}</Table> : <Empty title="No calls in this period">Use the Call button on a lead, then save what happened.</Empty>}
          <p className="px-4 py-3 text-sm text-muted">Conversion is leads booked out of leads reached. A booking counts for the last person who spoke to the customer in the 30 days before it.</p></Card>
        <Card title="What happened on calls">{Object.keys(d.outcomes).length ? <Bars rows={Object.entries(d.outcomes).map(([k, v]) => ({ label: k === 'connected' ? 'Spoke' : plain(k), value: Number(v) })).sort((a, b) => b.value - a.value)} /> : <Empty title="No calls in this period" />}</Card>
      </div>}
      {tab === 'money' && <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title="Last 6 months" flush><Table head={<><th className="th">Month</th><th className="th text-right">Billed</th><th className="th text-right">Received</th></>}>{d.months.map((m: any) => <tr key={m.month}><td className="td">{new Intl.DateTimeFormat('en-IN', { month: 'long', year: 'numeric' }).format(new Date(`${m.month}-15`))}</td><td className="td num text-right">{money(m.billed)}</td><td className="td num text-right">{money(m.received)}</td></tr>)}</Table><p className="px-4 py-3 text-sm text-muted">Billed is after credit notes. Received is after refunds and includes advances.</p></Card>
        <Card title="Still to collect">{Object.keys(d.ageing).length ? <Bars format={money} rows={([['not_due', 'Not due yet'], ['1_7', 'Up to 7 days late'], ['8_30', '8 to 30 days late'], ['30_plus', 'More than 30 days late']] as const).map(([k, l]) => ({ label: l, value: d.ageing[k]?.amount ?? 0, note: d.ageing[k] ? `(${d.ageing[k].total})` : '' }))} /> : <Empty title="Nothing is owed" />}</Card>
      </div>}
    </Page>
  )
}
