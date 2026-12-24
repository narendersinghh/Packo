import { Head, Link } from '@inertiajs/react'
import { ReportTabs } from '../../parts/ReportTabs'
import { cx, money, plain, shortDate, type Paged } from '../../lib'
import { JOB_TONE } from '../../parts/tones'
import { Badge, Card, Empty, go, Input, Note, Page, Pager, Table } from '../../ui'

const name = (m: string) => new Intl.DateTimeFormat('en-IN', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${m}-15T00:00:00Z`))
const PARTS = [['income', 'Income'], ['expenses', 'Trip'], ['vendor', 'Vendors'], ['labour', 'Own people'], ['material', 'Material'], ['claims', 'Claims']] as const

export default function Profit({ month, months, jobs, undated }: { month: string; months: any[]; jobs: Paged<any>; undated: number }) {
  const cells = (r: any) => <>{PARTS.map(([k]) => <td key={k} className="td num text-right">{r[k] ? money(r[k]) : ''}</td>)}<td className={cx('td num text-right font-semibold', r.profit < 0 && 'text-bad')}>{money(r.profit)}</td><td className="td num text-right">{r.margin != null && `${r.margin}%`}</td></>
  const head = <>{PARTS.map(([k, l]) => <th key={k} className="th text-right">{l}</th>)}<th className="th text-right">Profit</th><th className="th text-right">Margin</th></>
  const now = months.find(m => m.month === month)
  return (
    <Page title="Reports" note="Without GST, in the month of loading. Only managers see this page." actions={<Input type="month" aria-label="Month" className="mt-0! w-auto!" value={month} onChange={e => e.target.value && go({ month: e.target.value })} />}>
      <Head title="Profit" />
      <ReportTabs value="profit" />
      <div className="space-y-4">
        <Card title={`Jobs in ${name(month)}`} flush>{now?.waiting > 0 && <Note tone="warn" className="mx-4 mb-2">{money(now.waiting)} of expenses waits for approval and is not counted yet. <Link className="font-semibold underline" href="/expenses?status=pending">Decide</Link></Note>}
          {jobs.data.length ? <Table head={<><th className="th">Job</th>{head}</>}>{jobs.data.map(j => <tr key={j.id}><td className="td"><Link className="link whitespace-nowrap" href={`/jobs/${j.id}`}>{j.number}</Link><span className="block text-sm text-muted">{shortDate(j.loading_date)}, {j.customer}</span><span className="flex flex-wrap gap-1"><Badge tone={JOB_TONE[j.status]}>{plain(j.status)}</Badge>{j.basis === 'quoted' && <Badge>Quoted, not invoiced</Badge>}{j.basis === 'both' && <Badge>Move not invoiced yet</Badge>}{j.basis === 'none' && j.status !== 'cancelled' && <Badge tone="warn">No price yet</Badge>}</span></td>{cells(j)}</tr>)}</Table> : <Empty title="No jobs load in this month" />}<Pager of={jobs} filters={{ month }} /></Card>
        <Card title="By month" flush><Table head={<><th className="th">Month</th><th className="th text-right">Jobs</th>{head}</>}>{months.map(m => <tr key={m.month} className={m.month === month ? 'bg-accent-soft/40' : undefined}><td className="td whitespace-nowrap"><button className="link" onClick={() => go({ month: m.month })}>{name(m.month)}</button></td><td className="td num text-right">{m.jobs || ''}</td>{cells(m)}</tr>)}</Table></Card>
        {undated > 0 && <Note>{undated} {undated === 1 ? 'job has' : 'jobs have'} no loading date and {undated === 1 ? 'is' : 'are'} not counted here.</Note>}
        <p className="text-sm text-muted">Income is what was invoiced after credit notes, plus the quotation while the move itself is not invoiced. Trip is approved expenses. Vendors is what was agreed with them, or what was paid when that is more. Own people is paid days times the day rate. Material is what the job took from the store and did not bring back.</p>
      </div>
    </Page>
  )
}
