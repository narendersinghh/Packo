import { Head, Link, useForm } from '@inertiajs/react'
import { Paperclip } from 'lucide-react'
import { date, MODES, money, type Paged } from '../../lib'
import { Decide, EXPENSE_TONE, EXPENSE_WORD } from '../../parts/operations'
import { Badge, Card, Empty, Field, go, Input, Money, Page, Pager, Select, Table } from '../../ui'

export default function Expenses({ expenses, filters, kinds, limit, waiting, totals }: { expenses: Paged<any>; filters: Record<string, any>; kinds: Record<string, string>; limit: number; waiting: number; totals: Record<string, number> }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  const f = useForm({ limit_paise: limit })
  const sum = Object.values(totals).reduce((a, b) => a + b, 0)
  return (
    <Page title="Trip expenses" note={waiting ? `${waiting} waiting for approval` : 'Nothing is waiting for approval'}>
      <Head title="Trip expenses" />
      <form className="mb-4 flex flex-wrap items-end gap-2" onSubmit={e => { e.preventDefault(); f.put('/expenses/limit', { preserveScroll: true, onSuccess: () => f.setDefaults() }) }}>
        <Field label="A manager must approve expenses above (₹)" error={f.errors.limit_paise}><Money value={f.data.limit_paise} onChange={v => f.setData('limit_paise', v)} /></Field><button className="btn" disabled={!f.isDirty || f.processing}>Save amount</button></form>
      <div className="mb-3 flex flex-wrap items-end gap-2">
        <Field label="Status"><Select className="w-auto!" value={filters.status ?? ''} onChange={e => set({ status: e.target.value })}><option value="">All</option>{Object.entries(EXPENSE_WORD).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="For"><Select className="w-auto!" value={filters.kind ?? ''} onChange={e => set({ kind: e.target.value })}><option value="">Everything</option>{Object.entries(kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="From"><Input type="date" value={filters.from ?? ''} onChange={e => set({ from: e.target.value })} /></Field><Field label="To"><Input type="date" value={filters.to ?? ''} onChange={e => set({ to: e.target.value })} /></Field>
      </div>
      {sum > 0 && <p className="mb-3 flex flex-wrap gap-2"><Badge tone="good">Approved {money(sum)}</Badge>{Object.entries(totals).map(([k, n]) => <Badge key={k}>{kinds[k]} {money(n)}</Badge>)}</p>}
      <Card flush>{expenses.data.length ? <Table head={<><th className="th">Date</th><th className="th">Job</th><th className="th">For</th><th className="th">Paid by</th><th className="th">Added by</th><th className="th text-right">Amount</th><th className="th">Status</th></>}>
        {expenses.data.map(e => <tr key={e.id}><td className="td whitespace-nowrap">{date(e.spent_on)}</td><td className="td"><Link className="link whitespace-nowrap" href={`/jobs/${e.move_id}`}>{e.move?.number}</Link></td><td className="td">{kinds[e.kind]}{e.vendor && `, ${e.vendor.name}`}<span className="block text-sm text-muted">{e.notes}</span>{e.mime && <a className="link inline-flex items-center gap-1 text-sm" href={`/expenses/${e.id}/bill`} target="_blank" rel="noopener"><Paperclip size={15} aria-hidden /> Bill</a>}</td><td className="td">{e.worker?.name ?? 'The office'}<span className="block text-sm text-muted">{MODES[e.mode]}</span></td><td className="td">{e.recorder?.name}</td><td className="td num text-right font-semibold">{money(e.amount_paise)}</td>
          <td className="td">{e.status === 'pending' ? <Decide expense={e} /> : <Badge tone={EXPENSE_TONE[e.status]}>{EXPENSE_WORD[e.status]}</Badge>}{e.decision_note && <span className="block text-sm text-muted">{e.decision_note}</span>}</td></tr>)}
      </Table> : <Empty title="No expenses here">They are added on the page of each job.</Empty>}<Pager of={expenses} filters={filters} /></Card>
    </Page>
  )
}
