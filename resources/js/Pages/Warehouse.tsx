import { Head, Link } from '@inertiajs/react'
import { compact, date, money, today, type Paged } from '../lib'
import { Badge, Card, Empty, go, Page, Pager, SearchBox, Table, Tabs } from '../ui'

export default function Warehouse({ rows, filters, summary }: { rows: Paged<any>; filters: Record<string, any>; summary: { count: number; packages: number; monthly: number; due: number } }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Storage" note="Goods kept in your warehouse. Add or release goods on the page of the job.">
      <Head title="Storage" />
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">{[['Customers in storage', String(summary.count)], ['Packages', summary.packages.toLocaleString('en-IN')], ['Charged each month', compact(summary.monthly)], ['With something to bill or collect', String(summary.due)]].map(([l, v]) => <div key={l} className="card p-4"><p className="text-sm text-muted">{l}</p><p className="num mt-1 text-2xl font-bold">{v}</p></div>)}</div>
      <div className="mb-3 flex flex-wrap gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Customer, job or location" /><Tabs label="Show" value={filters.show ?? 'active'} onChange={show => set({ show })} items={[['active', 'In storage'], ['due', 'To bill or collect'], ['late', 'Past the end date'], ['ended', 'Released']]} /></div>
      <Card flush>{rows.data.length ? <Table head={<><th className="th">Customer</th><th className="th">Location</th><th className="th text-right">Packages</th><th className="th">From</th><th className="th">Until</th><th className="th">Next bill</th><th className="th text-right">Monthly</th><th className="th text-right">To collect</th></>}>
        {rows.data.map(g => <tr key={g.id} className="hover:bg-soft/60"><td className="td"><Link className="link" href={`/jobs/${g.move.id}`}>{g.lead?.name}</Link><span className="block text-sm text-muted"><span className="whitespace-nowrap">{g.move.number},</span> <span className="whitespace-nowrap">{g.lead?.phone}</span></span></td><td className="td min-w-32">{g.location}</td><td className="td num text-right whitespace-nowrap">{g.packages_left} of {g.packages}</td><td className="td whitespace-nowrap">{date(g.started_on)}</td>
          <td className="td whitespace-nowrap">{date(g.ended_on ?? g.ends_on) || <span className="text-muted">Open</span>}{g.status === 'active' && g.ends_on && g.ends_on < today() && <> <Badge tone="bad">Late</Badge></>}</td><td className="td whitespace-nowrap">{date(g.next_bill_on)}</td><td className="td num text-right">{money(g.monthly_paise)}</td>
          <td className="td num text-right font-semibold whitespace-nowrap">{g.unpaid_paise > 0 && money(g.unpaid_paise)}{g.drafts > 0 && <span className="block"><Badge tone="warn">{g.drafts === 1 ? '1 draft to issue' : `${g.drafts} drafts to issue`}</Badge></span>}</td></tr>)}
      </Table> : <Empty title="No goods here" />}<Pager of={rows} filters={filters} /></Card>
    </Page>
  )
}
