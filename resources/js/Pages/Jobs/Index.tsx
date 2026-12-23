import { Head, Link } from '@inertiajs/react'
import { date, plain, type Paged } from '../../lib'
import { BranchFilter } from '../../parts/Branch'
import { JOB_TONE } from '../../parts/tones'
import { Badge, Card, Empty, go, Page, Pager, SearchBox, Select, Table } from '../../ui'

export default function Jobs({ jobs, filters }: { jobs: Paged<any>; filters: Record<string, any> }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Jobs" note="A job starts when a quotation is accepted.">
      <Head title="Jobs" />
      <div className="mb-3 flex flex-wrap gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Customer, job or vehicle" /><BranchFilter value={filters.branch} onChange={branch => set({ branch })} /><Select aria-label="Status" className="mt-0! w-auto!" value={filters.status ?? ''} onChange={e => set({ status: e.target.value })}><option value="">Any status</option>{Object.keys(JOB_TONE).map(s => <option key={s} value={s}>{plain(s)}</option>)}</Select></div>
      <Card flush>{jobs.data.length ? <Table head={<><th className="th">Job</th><th className="th">Customer</th><th className="th">Route</th><th className="th">Loading</th><th className="th">Vehicle</th><th className="th">Status</th></>}>
        {jobs.data.map(j => <tr key={j.id} className="hover:bg-soft/60"><td className="td"><Link className="link whitespace-nowrap" href={`/jobs/${j.id}`}>{j.number}</Link></td><td className="td">{j.lead?.name}<span className="num block text-sm text-muted">{j.lead?.phone}</span></td><td className="td">{[j.lead?.pickup_city, j.lead?.drop_city].filter(Boolean).join(' to ')}</td><td className="td whitespace-nowrap">{date(j.loading_date) || <span className="text-muted">Not set</span>}</td><td className="td whitespace-nowrap">{j.vehicle_number || <span className="text-muted">Not set</span>}</td><td className="td"><Badge tone={JOB_TONE[j.status]}>{plain(j.status)}</Badge></td></tr>)}
      </Table> : <Empty title="No jobs here" />}<Pager of={jobs} filters={filters} /></Card>
    </Page>
  )
}
