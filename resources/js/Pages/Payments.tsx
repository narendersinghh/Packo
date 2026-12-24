import { Head, Link, router } from '@inertiajs/react'
import { useState } from 'react'
import { cx, date, MODES, money, useShared, type Paged } from '../lib'
import { Badge, Card, Empty, Field, go, Input, Modal, Note, Page, Pager, Select, Table } from '../ui'

export default function Payments({ payments, filters, totals }: { payments: Paged<any>; filters: Record<string, any>; totals: { mode: string; kind: string; amount: number }[] }) {
  const { user } = useShared()
  const [cancel, setCancel] = useState<any>(null)
  const [reason, setReason] = useState('')
  const [error, setError] = useState('')
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  const net = totals.reduce((a, t) => a + (t.kind === 'refund' ? -t.amount : t.amount), 0)
  return (
    <Page title="Payments" note={`${money(net)} received${Object.keys(filters).length ? ' in this view' : ' so far'}`}>
      <Head title="Payments" />
      <div className="mb-3 flex flex-wrap items-end gap-2">
        <Field label="Paid by"><Select className="w-auto!" value={filters.mode ?? ''} onChange={e => set({ mode: e.target.value })}><option value="">Any way</option>{Object.entries(MODES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="From"><Input type="date" value={filters.from ?? ''} onChange={e => set({ from: e.target.value })} /></Field><Field label="To"><Input type="date" value={filters.to ?? ''} onChange={e => set({ to: e.target.value })} /></Field>
        <p className="flex flex-wrap gap-2 pb-1.5">{Object.entries(MODES).map(([k, l]) => { const n = totals.filter(t => t.mode === k).reduce((a, t) => a + (t.kind === 'refund' ? -t.amount : t.amount), 0); return n ? <Badge key={k}>{l} {money(n)}</Badge> : null })}</p>
      </div>
      <Card flush>{payments.data.length ? <Table head={<><th className="th">Number</th><th className="th">Date</th><th className="th">Customer</th><th className="th">Paid by</th><th className="th">Recorded by</th><th className="th text-right">Amount</th><th className="th"><span className="sr-only">Actions</span></th></>}>
        {payments.data.map(p => <tr key={p.id}><td className="td"><a className="link whitespace-nowrap" href={`/payments/${p.id}/pdf`} target="_blank" rel="noopener">{p.number}</a></td><td className="td whitespace-nowrap">{date(p.received_on)}</td><td className="td"><Link className="hover:underline" href={`/leads/${p.lead_id}?tab=billing`}>{p.lead?.name ?? 'Deleted lead'}</Link></td><td className="td">{MODES[p.mode]}<span className="block text-sm text-muted">{p.reference}</span></td><td className="td">{p.recorder?.name ?? 'Paid online'}</td>
          <td className={cx('td num text-right font-semibold', p.voided_at && 'text-muted line-through')}>{p.kind === 'refund' && '-'}{money(p.amount_paise)}</td><td className="td text-right">{p.voided_at ? <span title={p.void_reason}><Badge tone="bad">Cancelled</Badge></span> : user.manage && <button className="link text-sm" onClick={() => { setReason(''); setError(''); setCancel(p) }}>Cancel</button>}</td></tr>)}
      </Table> : <Empty title="No payments here">Record them on the lead, the job or the invoice.</Empty>}<Pager of={payments} filters={filters} /></Card>
      {cancel && <Modal title={`Cancel ${cancel.number}?`} onClose={() => setCancel(null)} footer={<><button className="btn" onClick={() => setCancel(null)}>Keep it</button><button className="btn-bad" disabled={!reason.trim()} onClick={() => router.post(`/payments/${cancel.id}/void`, { reason }, { preserveScroll: true, onSuccess: () => setCancel(null), onError: e => setError(Object.values(e)[0]) })}>Cancel entry</button></>}>{error && <Note tone="bad" className="mb-3"><span role="alert">{error}</span></Note>}<p className="mb-3">The entry stays in the list as cancelled. {cancel.kind === 'refund' ? 'The money counts as an advance of the customer again.' : 'If the money was used on an invoice, its balance goes back up.'}</p><Field label="Reason"><Input data-focus maxLength={200} value={reason} onChange={e => setReason(e.target.value)} /></Field></Modal>}
    </Page>
  )
}
