import { Head, Link, router, useForm } from '@inertiajs/react'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { money, plain, when, type Paged } from '../lib'
import Variables from '../parts/Variables'
import { Area, Badge, Card, Check, Confirm, Empty, Field, Input, Modal, Note, Page, Pager, Select, Table, type Tone } from '../ui'

const day = (n: number) => (n === 0 ? 'On the due date' : `${Math.abs(n)} day${Math.abs(n) === 1 ? '' : 's'} ${n < 0 ? 'before' : 'after'} the due date`)
const NAME: Record<string, string> = { whatsapp: 'WhatsApp', email: 'Email' }
const TONE: Record<string, Tone> = { sent: 'good', failed: 'bad', sending: 'warn', queued: 'info', dropped: 'plain' }
const LABEL: Record<string, string> = { sending: 'Not certain', queued: 'Waiting to go out', dropped: 'Not needed' }
const BODY = 'Hello {customer},\n\nThe balance on invoice {invoice} is {balance}. It is due on {due_date}.\n\nIf you have already paid, please ignore this email.\n\n{company}\n{company_phone}'

function Edit({ item, variables, connected, onClose }: { item: any; variables: Record<string, string>; connected: Record<string, boolean>; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ id: item.id ?? null, channel: item.channel ?? (connected.whatsapp || !connected.email ? 'whatsapp' : 'email'), side: (item.days ?? 3) < 0 ? 'before' : 'after', count: String(Math.abs(item.days ?? 3)), template: item.template ?? 'payment_reminder', subject: item.subject ?? 'Payment for invoice {invoice}', body: item.body ?? BODY, active: item.active ?? true })
  const save = () => { f.transform(d => ({ id: d.id, channel: d.channel, days: (d.side === 'before' ? -1 : 1) * (parseInt(d.count) || 0) || 0, active: d.active, ...(d.channel === 'email' ? { subject: d.subject, body: d.body } : { template: d.template }) })); f.post('/reminders', { preserveScroll: true, onSuccess: onClose }) }
  return (
    <Modal wide title={item.id ? 'Edit reminder' : 'New reminder'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={save}>Save reminder</button></>}>
      <div className="space-y-3">
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          <Field label="Days" error={f.errors.days}><Input data-focus inputMode="numeric" value={f.data.count} onChange={e => f.setData('count', e.target.value.replace(/\D/g, ''))} /></Field>
          <Field label="When"><Select value={f.data.side} onChange={e => f.setData('side', e.target.value)}><option value="before">before the due date</option><option value="after">after the due date</option></Select></Field>
          <Field label="Send by"><Select value={f.data.channel} onChange={e => f.setData('channel', e.target.value)}><option value="whatsapp">WhatsApp</option><option value="email">Email</option></Select></Field>
        </div>
        {!connected[f.data.channel] && <Note tone="warn">{NAME[f.data.channel]} is not connected yet, so this reminder cannot go out.</Note>}
        {f.data.channel === 'whatsapp' ? <Field label="WhatsApp template" error={f.errors.template} hint="An approved template with four blanks, in this order: customer name, invoice number, balance, due date."><Input value={f.data.template} onChange={e => f.setData('template', e.target.value)} /></Field> : <>
          <Field label="Subject" error={f.errors.subject}><Input value={f.data.subject} onChange={e => f.setData('subject', e.target.value)} /></Field>
          <Field label="Message" error={f.errors.body}><Area rows={9} value={f.data.body} onChange={e => f.setData('body', e.target.value)} /></Field>
          <Variables items={connected.razorpay ? variables : Object.fromEntries(Object.entries(variables).filter(([k]) => k !== 'pay_link'))} onPick={t => f.setData('body', `${f.data.body}${t}`)} /></>}
        <Check label="Switched on" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />
      </div>
    </Modal>
  )
}

export default function Reminders({ rules, hours, variables, connected, log }: { rules: any[]; hours: { from: string; to: string }; variables: Record<string, string>; connected: Record<string, boolean>; log: Paged<any> }) {
  const [edit, setEdit] = useState<any>(null)
  const [del, setDel] = useState<any>(null)
  const h = useForm(hours)
  return (
    <Page title="Payment reminders" note="Packo reminds customers about unpaid invoices, once for each step, and stops when the invoice is paid." actions={<button className="btn-primary" onClick={() => setEdit({})}><Plus size={16} aria-hidden /> New reminder</button>}>
      <Head title="Payment reminders" />
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <Card title="Steps" flush>{rules.length ? <ul className="divide-y divide-line">{rules.map(r => <li key={r.id} className="flex items-center justify-between gap-3 px-4 py-2"><span><span className="font-medium">{day(r.days)}</span> {!r.active && <Badge>Off</Badge>} {r.active && !connected[r.channel] && <Badge tone="warn">Not connected</Badge>}<span className="block text-sm text-muted">{NAME[r.channel]}: {r.channel === 'email' ? r.subject : r.template}</span></span><span className="flex"><button className="btn-icon" aria-label={`Edit reminder ${day(r.days)}`} onClick={() => setEdit(r)}><Pencil size={17} /></button><button className="btn-icon" aria-label={`Delete reminder ${day(r.days)}`} onClick={() => setDel(r)}><Trash2 size={17} /></button></span></li>)}</ul> : <Empty title="No reminders yet">Nothing is sent until you add a step. For example: 3 days before, on the due date, and 7 days after.</Empty>}</Card>
        <Card title="Send only between"><form onSubmit={e => { e.preventDefault(); h.post('/reminders/hours', { preserveScroll: true }) }}>
          <div className="grid grid-cols-2 gap-3"><Field label="From" error={h.errors.from}><Input type="time" value={h.data.from} onChange={e => h.setData('from', e.target.value)} /></Field><Field label="To" error={h.errors.to}><Input type="time" value={h.data.to} onChange={e => h.setData('to', e.target.value)} /></Field></div>
          <p className="mt-2 text-sm text-muted">Indian time. To leave one customer out, open the lead and switch reminders off under Job and billing.</p><button className="btn mt-3" disabled={h.processing}>Save times</button></form></Card>
      </div>
      <Card title="What was sent" className="mt-4" flush>{log.data.length ? <Table head={<><th className="th">Time</th><th className="th">Customer</th><th className="th">Invoice</th><th className="th">Step</th><th className="th text-right">Balance then</th><th className="th">Result</th></>}>
        {log.data.map(l => <tr key={l.id}><td className="td whitespace-nowrap">{when(l.created_at)}</td><td className="td"><Link className="hover:underline" href={`/leads/${l.lead_id}?tab=billing`}>{l.customer}</Link></td><td className="td"><Link className="link whitespace-nowrap" href={`/invoices/${l.invoice_id}`}>{l.number}</Link></td><td className="td">{day(l.days)}<span className="block text-sm text-muted">{NAME[l.channel]}</span></td><td className="td num text-right">{money(l.balance_paise)}</td><td className="td"><Badge tone={TONE[l.status]}>{LABEL[l.status] ?? plain(l.status)}</Badge>{l.error && <span className="mt-1 block max-w-xs text-sm text-muted">{l.error}</span>}</td></tr>)}
      </Table> : <Empty title="Nothing sent yet" />}<Pager of={log} filters={{}} /></Card>
      {edit && <Edit item={edit} variables={variables} connected={connected} onClose={() => setEdit(null)} />}
      {del && <Confirm title="Delete this reminder?" text="Customers no longer get it. The list of sent reminders stays." action="Delete" onClose={() => setDel(null)} onYes={() => { router.delete(`/reminders/${del.id}`, { preserveScroll: true }); setDel(null) }} />}
    </Page>
  )
}
