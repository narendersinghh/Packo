import { Head, Link } from '@inertiajs/react'
import { date, money, plain, when, type Paged } from '../../lib'
import { Badge, Card, Empty, go, Page, Pager, SearchBox, Table, Tabs } from '../../ui'
import { QUOTE_TONE } from '../../parts/tones'

export default function Quotations({ quotations, filters }: { quotations: Paged<any>; filters: Record<string, any> }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Quotations" note="Start a new one from the lead's page.">
      <Head title="Quotations" />
      <div className="mb-3 flex flex-wrap gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Customer or number" /><Tabs label="Status" value={filters.status ?? ''} onChange={status => set({ status })} items={[['', 'All'], ['draft', 'Draft'], ['sent', 'Sent'], ['accepted', 'Accepted'], ['rejected', 'Rejected'], ['expired', 'Expired']]} /></div>
      <Card flush>{quotations.data.length ? <Table head={<><th className="th">Number</th><th className="th">Customer</th><th className="th">Date</th><th className="th">Valid until</th><th className="th">Status</th><th className="th text-right">Total</th></>}>
        {quotations.data.map(q => { const s = q.expired ? 'expired' : q.status; return <tr key={q.id} className="hover:bg-soft/60"><td className="td"><Link className="link whitespace-nowrap" href={`/quotations/${q.id}`}>{q.label}</Link></td><td className="td"><Link className="hover:underline" href={`/leads/${q.lead_id}`}>{q.customer_name}</Link></td><td className="td whitespace-nowrap">{date(q.issue_date)}</td><td className="td whitespace-nowrap">{date(q.valid_until)}</td><td className="td"><Badge tone={QUOTE_TONE[s]}>{plain(s)}</Badge>{q.viewed_at && q.status === 'sent' && <span className="block text-sm text-muted">Opened {when(q.viewed_at)}</span>}</td><td className="td num text-right font-semibold">{money(q.total_paise)}</td></tr> })}
      </Table> : <Empty title="No quotations here" />}<Pager of={quotations} filters={filters} /></Card>
    </Page>
  )
}
