import { Head, Link } from '@inertiajs/react'
import { compact, date, money, type Paged } from '../../lib'
import { CLAIM, SOURCE } from '../../parts/claims'
import { Badge, Card, Empty, go, Page, Pager, SearchBox, Select, Table, Tabs } from '../../ui'

export default function Claims({ claims, filters, summary }: { claims: Paged<any>; filters: Record<string, any>; summary: { open: number; asked: number; to_pay: number } }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Damage claims" note="Reported by the crew, the customer or the office. Start a new one from the job.">
      <Head title="Damage claims" />
      <div className="mb-4 grid grid-cols-2 gap-3 max-sm:[&>:last-child]:col-span-2 sm:grid-cols-3">{[['Not decided yet', String(summary.open)], ['Asked in these', compact(summary.asked)], ['Approved, still to pay', compact(summary.to_pay)]].map(([l, v]) => <div key={l} className="card p-4"><p className="text-sm text-muted">{l}</p><p className="num mt-1 text-2xl font-bold">{v}</p></div>)}</div>
      <div className="mb-3 flex flex-wrap gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Customer, job or claim" />
        <Tabs label="Status" value={filters.status ?? ''} onChange={status => set({ status })} items={[['', 'All'], ['open', 'Open'], ...Object.entries(CLAIM).map(([k, [l]]) => [k, l] as [string, string])]} />
        <Select aria-label="Reported by" className="mt-0! w-auto!" value={filters.source ?? ''} onChange={e => set({ source: e.target.value })}><option value="">Reported by anyone</option>{Object.entries(SOURCE).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></div>
      <Card flush>{claims.data.length ? <Table head={<><th className="th">Claim</th><th className="th">Customer</th><th className="th">Job</th><th className="th">Items</th><th className="th">Status</th><th className="th text-right">Asked</th><th className="th text-right">Agreed</th></>}>
        {claims.data.map(c => <tr key={c.id} className="hover:bg-soft/60"><td className="td"><Link className="link whitespace-nowrap" href={`/claims/${c.id}`}>{c.number}</Link><span className="block text-sm whitespace-nowrap text-muted">{SOURCE[c.source]}, {date(c.created_at)}</span></td><td className="td">{c.lead?.name}<span className="num block text-sm text-muted">{c.lead?.phone}</span></td><td className="td"><Link className="link whitespace-nowrap" href={`/jobs/${c.move_id}`}>{c.move?.number}</Link></td><td className="td min-w-44">{c.items.map((i: any) => i.name).join(', ')}</td><td className="td"><Badge tone={CLAIM[c.status][1]}>{CLAIM[c.status][0]}</Badge></td><td className="td num text-right">{c.claimed_paise ? money(c.claimed_paise) : ''}</td><td className="td num text-right font-semibold">{c.settled_paise ? money(c.settled_paise) : ''}</td></tr>)}
      </Table> : <Empty title="No claims here" />}<Pager of={claims} filters={filters} /></Card>
    </Page>
  )
}
