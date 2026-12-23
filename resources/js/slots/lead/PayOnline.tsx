import { router, useForm } from '@inertiajs/react'
import { Copy } from 'lucide-react'
import { useState } from 'react'
import { date, money, plain, useShared, waLink, when } from '../../lib'
import { Badge, Card, Field, Modal, Money, Note, Select, type Tone } from '../../ui'

export const tab: [string, string] = ['billing', 'Job and billing']
export const order = 20

const TONE: Record<string, Tone> = { creating: 'plain', open: 'info', paid: 'good', cancelled: 'plain', expired: 'warn', failed: 'bad' }
const LABEL: Record<string, string> = { open: 'Waiting for payment', creating: 'Being made', failed: 'Not made' }
const opt = { preserveScroll: true, preserveState: true }

function NewLink({ leadId, data, onClose }: { leadId: number; data: any; onClose: () => void }) {
  const first = data.invoices[0]
  const f = useForm<Record<string, any>>({ invoice_id: first?.id ?? null, quotation_id: first ? null : data.advance?.quotation_id ?? null, amount_paise: first?.balance_paise ?? data.advance?.amount ?? 0 })
  const pick = (v: string) => { const i = data.invoices.find((x: any) => x.id === +v); f.setData({ invoice_id: i?.id ?? null, quotation_id: null, amount_paise: i?.balance_paise ?? data.advance?.amount ?? 0 }) }
  // A booking link closes when the agreed advance is paid. For any other amount it stands on its own.
  const save = () => { f.transform(d => ({ ...d, quotation_id: !d.invoice_id && data.advance && d.amount_paise === data.advance.amount ? data.advance.quotation_id : null })); f.post(`/leads/${leadId}/pay-links`, { ...opt, onSuccess: onClose }) }
  return (
    <Modal title="New payment link" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing || f.data.amount_paise < 100} onClick={save}>{f.processing ? 'Making the link' : 'Make link'}</button></>}>
      <div className="space-y-3">
        {data.test && <Note tone="warn">Razorpay is in test mode. No real money moves, and payments are not added to your books.</Note>}
        <Field label="For"><Select value={f.data.invoice_id ?? ''} onChange={e => pick(e.target.value)}>{data.invoices.map((i: any) => <option key={i.id} value={i.id}>Invoice {i.number}, balance {money(i.balance_paise)}</option>)}<option value="">Booking advance</option></Select></Field>
        <Field label="Amount (₹)" error={f.errors.amount_paise} hint="Lower it to ask for a part."><Money data-focus value={f.data.amount_paise} onChange={v => f.setData('amount_paise', v)} /></Field>
      </div>
    </Modal>
  )
}

export default function PayOnline({ record: lead, data: d }: { record: any; data: any }) {
  const { user, company } = useShared()
  const [open, setOpen] = useState(false)
  const [copied, setCopied] = useState<number | null>(null)
  const act = (id: number, a: string) => router.post(`/pay-links/${id}/${a}`, {}, opt)
  return (
    <Card title={<span className="flex items-center gap-2">Pay online {d.test && <Badge tone="warn">Test mode</Badge>}</span>} actions={d.connected && <button className="btn" onClick={() => setOpen(true)}>New payment link</button>} flush>
      {d.links.length ? <ul className="divide-y divide-line">{d.links.map((l: any) => (
        <li key={l.id} className="px-4 py-3">
          <div className="flex justify-between gap-3"><span><span className="font-medium">{l.for ? `Invoice ${l.for}` : 'Booking advance'}</span><span className="block text-sm text-muted">Made {when(l.created_at)}{l.status === 'open' && `, open until ${date(l.expires_at)}`}</span></span>
            <span className="text-right"><span className="num font-semibold">{money(l.amount_paise)}</span><span className="mt-1 flex justify-end gap-1">{l.test && <Badge tone="warn">Test</Badge>}<Badge tone={TONE[l.status]}>{LABEL[l.status] ?? plain(l.status)}</Badge></span></span></div>
          {l.note && <p className="mt-1 text-sm text-muted">{plain(l.note)}</p>}
          {l.payments.map((p: any) => <div key={p.id} className="mt-2 rounded-lg bg-soft px-3 py-2 text-sm">
            {p.status === 'failed' ? <p><span className="font-medium text-bad">Payment of {money(p.amount_paise)} failed</span>, {when(p.paid_at)}. {p.error}</p>
              : <p><span className="font-medium text-good">{money(p.amount_paise)} paid</span>{p.method && ` by ${plain(p.method).toLowerCase()}`}, {when(p.paid_at)}{p.receipt && <>, receipt <a className="link" href={`/payments/${p.payment_id}/pdf`} target="_blank" rel="noopener">{p.receipt}</a></>}</p>}
            <p className="break-all text-muted">{p.provider_id}</p>
            {p.refunds.map((r: any) => <p key={r.id} className="mt-1 flex flex-wrap items-center gap-2">Refund of {money(r.amount_paise)}: {plain(r.status).toLowerCase()}, {when(r.created_at)}
              {r.status === 'processed' && !r.payment_id && !l.test && <>. Not in the books yet: the money is still on an invoice. Issue a credit note first. {user.manage && <button className="link" onClick={() => router.post(`/online-refunds/${r.id}/enter`, {}, opt)}>Enter it now</button>}</>}</p>)}
          </div>)}
          {l.status === 'open' && l.url && <div className="mt-2 flex flex-wrap gap-2">
            <button className="btn" onClick={() => navigator.clipboard.writeText(l.url).then(() => setCopied(l.id))}><Copy size={16} aria-hidden /> {copied === l.id ? 'Copied' : 'Copy link'}</button>
            {d.whatsapp ? <button className="btn" onClick={() => act(l.id, 'send')}>Send by WhatsApp</button>
              : <a className="btn" target="_blank" rel="noopener" href={waLink(lead.phone, `Hello ${lead.name}, please pay ${money(l.amount_paise)} to ${company.name} here: ${l.url}`)}>Open WhatsApp</a>}
            <button className="btn" onClick={() => act(l.id, 'check')}>Check now</button>
            <button className="btn" onClick={() => confirm('Cancel this payment link? The customer can no longer pay with it.') && act(l.id, 'cancel')}>Cancel link</button>
          </div>}
        </li>))}</ul> : <p className="px-4 pt-1 pb-4 text-muted">Make a link, and the customer pays by UPI, card or bank. The payment is matched to the invoice by itself.</p>}
      {open && <NewLink leadId={lead.id} data={d} onClose={() => setOpen(false)} />}
    </Card>
  )
}
