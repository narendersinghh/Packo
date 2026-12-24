import { Head, Link } from '@inertiajs/react'
import { compact, date, isPast, money, type Paged } from '../../lib'
import { BranchFilter } from '../../parts/Branch'
import { PAY_TONE, PAY_WORD } from '../../parts/tones'
import { Badge, Card, Empty, go, Page, Pager, SearchBox, Table, Tabs } from '../../ui'

export default function Invoices({ invoices, filters, summary }: { invoices: Paged<any>; filters: Record<string, any>; summary: Record<string, number> }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Invoices" note="Start a new one from the lead or the job.">
      <Head title="Invoices" />
      <div className="mb-4 grid grid-cols-2 gap-3 max-sm:[&>:last-child]:col-span-2 sm:grid-cols-3">{[['Billed this month', summary.month], ['Still to collect', summary.due], ['Past the due date', summary.overdue]].map(([l, v]) => <div key={l} className="card p-4"><p className="text-sm text-muted">{l}</p><p className="num mt-1 text-2xl font-bold">{compact(v as number)}</p></div>)}</div>
      <div className="mb-3 flex flex-wrap gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Customer or number" /><BranchFilter value={filters.branch} onChange={branch => set({ branch })} /><Tabs label="Status" value={filters.status ?? ''} onChange={status => set({ status })} items={[['', 'All'], ['draft', 'Draft'], ['unpaid', 'Unpaid'], ['partial', 'Part paid'], ['paid', 'Paid'], ['overdue', 'Overdue'], ['credit_note', 'Credit notes']]} /></div>
      <Card flush>{invoices.data.length ? <Table head={<><th className="th">Number</th><th className="th">Customer</th><th className="th">Date</th><th className="th">Due</th><th className="th">Status</th><th className="th text-right">Total</th><th className="th text-right">Balance</th></>}>
        {invoices.data.map(i => <tr key={i.id} className="hover:bg-soft/60"><td className="td"><Link className="link whitespace-nowrap" href={`/invoices/${i.id}`}>{i.number ?? 'Draft'}</Link>{i.type === 'credit_note' && <span className="block text-sm text-muted">Credit note</span>}</td><td className="td"><Link className="hover:underline" href={`/leads/${i.lead_id}`}>{i.customer_name}</Link></td><td className="td whitespace-nowrap">{date(i.issue_date)}</td><td className="td whitespace-nowrap">{i.type === 'invoice' && date(i.due_date)}{i.balance_paise > 0 && i.due_date && isPast(i.due_date) && <> <Badge tone="bad">Late</Badge></>}</td><td className="td"><Badge tone={PAY_TONE[i.pay_status]}>{PAY_WORD[i.pay_status]}</Badge></td><td className="td num text-right">{money(i.total_paise)}</td><td className="td num text-right font-semibold">{i.balance_paise > 0 ? money(i.balance_paise) : ''}</td></tr>)}
      </Table> : <Empty title="No invoices here" />}<Pager of={invoices} filters={filters} /></Card>
    </Page>
  )
}
