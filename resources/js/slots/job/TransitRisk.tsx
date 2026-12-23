import { Link, useForm } from '@inertiajs/react'
import { FileText, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { date, money, today, useShared } from '../../lib'
import { Badge, Card, Field, Input, Modal, Money, Note, Select, Table, type Tone } from '../../ui'

export const tab: [string, string] = ['delivery', 'Delivery']
export const order = 65
const STATUS: Record<string, [string, Tone]> = { waiting: ['Waiting for the customer', 'warn'], accepted: ['Accepted', 'good'], declined: ['Declined', 'plain'] }
const KIND: Record<string, string> = { fov: "Carrier's risk (FOV)", insurance: 'Transit insurance' }

function Declare({ job, cover, data, onClose }: { job: any; cover?: any; data: any; onClose: () => void }) {
  const first = data.percents.fov || !data.percents.insurance ? 'fov' : 'insurance'
  const f = useForm({ kind: cover?.kind ?? first, insurer: cover?.insurer ?? '', items: (cover?.items ?? (data.items.length ? data.items : [{ name: '', qty: 1, paise: 0 }])) as { name: string; qty: number | string; paise: number }[] })
  const total = f.data.items.reduce((a, i) => a + i.paise, 0), percent = data.percents[f.data.kind]
  const change = (n: number, p: any) => f.setData('items', f.data.items.map((i, k) => (k === n ? { ...i, ...p } : i)))
  const o = { preserveScroll: true, onSuccess: onClose }
  return (
    <Modal wide title="Declared value and risk" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing || !percent} onClick={() => (cover ? f.put(`/risk-covers/${cover.id}`, o) : f.post(`/jobs/${job.id}/risk`, o))}>Save declaration</button></>}>
      <div className="space-y-4">
        {f.hasErrors && <Note tone="bad">{Object.values(f.errors)[0] as string}</Note>}
        <div className="grid gap-3 sm:grid-cols-2"><Field label="Who carries the risk" hint={f.data.kind === 'fov' ? 'Your company pays for damage up to the declared value. This is not insurance.' : 'An insurance company gives a real policy.'}><Select value={f.data.kind} onChange={e => f.setData('kind', e.target.value)}>{Object.entries(KIND).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
          {f.data.kind === 'insurance' && <Field label="Insurance company" error={f.errors.insurer}><Input value={f.data.insurer} onChange={e => f.setData('insurer', e.target.value)} /></Field>}</div>
        {!percent && <Note tone="warn">The percentage for this is not set yet. An admin can enter it in Settings, Risk, claims and reviews.</Note>}
        <div className="space-y-2">{f.data.items.map((i, n) => <div key={n} className="grid grid-cols-[1fr_4.5rem] items-end gap-2 sm:grid-cols-[1fr_4.5rem_9rem_auto]"><Field label="Item"><Input aria-label={`Item ${n + 1}`} value={i.name} onChange={e => change(n, { name: e.target.value })} /></Field><Field label="Qty"><Input aria-label={`Quantity, item ${n + 1}`} inputMode="numeric" value={i.qty} onChange={e => change(n, { qty: e.target.value })} /></Field>
          <Field label="Value of all (₹)"><Money aria-label={`Value, item ${n + 1}`} value={i.paise} onChange={paise => change(n, { paise })} /></Field><button className="btn-icon" aria-label={`Remove item ${n + 1}`} disabled={f.data.items.length === 1} onClick={() => f.setData('items', f.data.items.filter((_, k) => k !== n))}><Trash2 size={17} /></button></div>)}</div>
        <div className="flex flex-wrap items-center justify-between gap-3"><button className="btn" onClick={() => f.setData('items', [...f.data.items, { name: '', qty: 1, paise: 0 }])}><Plus size={16} aria-hidden /> Add item</button>
          <p className="text-right">Declared: <strong className="num">{money(total)}</strong><br />Charge at {percent}%: <strong className="num">{money(Math.round(total * percent / 100))}</strong></p></div>
      </div>
    </Modal>
  )
}

function Answer({ cover, onClose }: { cover: any; onClose: () => void }) {
  const f = useForm({ status: 'accepted', name: '', on: today() })
  return (
    <Modal title="Answer on paper" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(`/risk-covers/${cover.id}/answer`, { preserveScroll: true, onSuccess: onClose })}>Save answer</button></>}>
      <div className="grid gap-3"><p className="text-muted">Print the PDF, let the customer sign it and keep the paper.</p><Field label="The customer"><Select value={f.data.status} onChange={e => f.setData('status', e.target.value)}><option value="accepted">Accepted</option><option value="declined">Does not want this cover</option></Select></Field>
        <Field label="Name of who signed" error={f.errors.name}><Input value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field><Field label="Date" error={f.errors.on}><Input type="date" max={today()} value={f.data.on} onChange={e => f.setData('on', e.target.value)} /></Field></div>
    </Modal>
  )
}

function Policy({ cover, onClose }: { cover: any; onClose: () => void }) {
  const f = useForm({ insurer: cover.insurer ?? '', policy_number: cover.policy_number ?? '', policy_date: cover.policy_date ?? '' })
  return (
    <Modal title="Insurance policy" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.put(`/risk-covers/${cover.id}/policy`, { preserveScroll: true, onSuccess: onClose })}>Save policy</button></>}>
      <div className="grid gap-3"><Field label="Insurance company" error={f.errors.insurer}><Input value={f.data.insurer} onChange={e => f.setData('insurer', e.target.value)} /></Field><Field label="Policy or certificate number" error={f.errors.policy_number}><Input value={f.data.policy_number} onChange={e => f.setData('policy_number', e.target.value)} /></Field>
        <Field label="Policy date" error={f.errors.policy_date}><Input type="date" value={f.data.policy_date} onChange={e => f.setData('policy_date', e.target.value)} /></Field></div>
    </Modal>
  )
}

export default function TransitRisk({ record, data }: { record: any; data: any }) {
  const { user } = useShared()
  const [open, setOpen] = useState<'new' | 'edit' | 'answer' | 'policy' | null>(null)
  const c = data.cover, close = () => setOpen(null)
  const ready = data.percents.fov > 0 || data.percents.insurance > 0
  return (
    <Card title="Transit risk" actions={<div className="flex flex-wrap gap-2">{c && <a className="btn" href={`/risk-covers/${c.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a>}
      {c?.status === 'waiting' && <><button className="btn" onClick={() => setOpen('edit')}>Change</button><button className="btn" onClick={() => setOpen('answer')}>Answer on paper</button></>}
      {c?.kind === 'insurance' && c.status === 'accepted' && <button className="btn" onClick={() => setOpen('policy')}>{c.policy_number ? 'Change policy' : 'Add policy number'}</button>}
      {ready && record.status !== 'cancelled' && c?.status !== 'waiting' && (c?.status !== 'accepted' || user.manage) && <button className="btn" onClick={() => setOpen('new')}>{c ? 'New declaration' : 'Declare value'}</button>}</div>}>
      {!ready && !c && <Note tone="warn">{user.admin ? <>Enter your percentages in <Link className="link" href="/moving-settings">Settings</Link> first.</> : 'An admin has to enter the percentages in Settings, Risk, claims and reviews first.'}</Note>}
      {ready && !c && <p className="text-muted">Goods travel at the owner's risk until the customer declares a value and accepts the charge.</p>}
      {c && <><p className="flex flex-wrap gap-2 font-semibold">{KIND[c.kind]} <Badge tone={STATUS[c.status][1]}>{STATUS[c.status][0]}</Badge></p>
        <p className="mt-1 text-muted">{c.kind === 'fov' ? 'Your own risk charge, not an insurance policy.' : `${c.insurer}, policy ${c.policy_number ?? 'number not entered yet'}${c.policy_date ? `, ${date(c.policy_date)}` : ''}.`}{c.decided_by && ` ${c.status === 'accepted' ? 'Accepted' : 'Declined'} by ${c.decided_by} on ${date(c.decided_at)}, ${c.decided_how === 'link' ? 'on the tracking page' : 'on paper'}.`}</p>
        <div className="mt-3"><Table head={<><th className="th">Item</th><th className="th text-right">Qty</th><th className="th text-right">Declared</th></>}>{c.items.map((i: any, n: number) => <tr key={n}><td className="td">{i.name}</td><td className="td num text-right">{i.qty}</td><td className="td num text-right">{money(i.paise)}</td></tr>)}</Table></div>
        <p className="mt-3 text-right">Declared <strong className="num">{money(c.declared_paise)}</strong>, charge at {c.percent}% <strong className="num">{money(c.charge_paise)}</strong> before tax</p>
        {c.status === 'accepted' && <p className="mt-1 text-right text-sm text-muted">Add this charge as a line on the invoice. Ask your accountant which tax rule applies.</p>}</>}
      {(open === 'new' || open === 'edit') && <Declare job={record} cover={open === 'edit' ? c : undefined} data={data} onClose={close} />}
      {open === 'answer' && <Answer cover={c} onClose={close} />}
      {open === 'policy' && <Policy cover={c} onClose={close} />}
    </Card>
  )
}
