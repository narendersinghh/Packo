import { useForm } from '@inertiajs/react'
import { useState } from 'react'
import { inputTime, isPast, MODES, money, plus, telLink, today, useShared, type Lead } from '../lib'
import { Area, Badge, Field, Input, Modal, Money, Note, Select } from '../ui'

const Actions = ({ onClose, onSave, busy, label }: { onClose: () => void; onSave: () => void; busy: boolean; label: string }) => (
  <><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={busy} onClick={onSave}>{label}</button></>
)

export const StageBadge = ({ id }: { id: number }) => {
  const s = useShared().lookups.stages.find(x => x.id === id)
  return s ? <span className="inline-flex items-center gap-1.5 whitespace-nowrap"><span aria-hidden className="size-2.5 rounded-full" style={{ background: s.color }} />{s.name}</span> : null
}
export const Due = ({ at }: { at: string }) => (isPast(at) ? <Badge tone="bad">Late</Badge> : null)
export const userName = (users: { id: number; name: string }[], id?: number | null) => users.find(u => u.id === id)?.name ?? 'No owner'

/** Dial, then record what happened. */
export function CallForm({ lead, onClose }: { lead: Pick<Lead, 'id' | 'name' | 'phone' | 'do_not_call'>; onClose: () => void }) {
  const [started, setStarted] = useState<number | null>(null)
  const f = useForm({ direction: 'outgoing', outcome: 'connected', result: '', duration_sec: 0, notes: '', next_follow_up_at: '' })
  const [min, setMin] = useState('')
  const save = () => { f.transform(d => ({ ...d, result: d.outcome === 'connected' && d.result ? d.result : null, duration_sec: Math.round((parseFloat(min) || 0) * 60), next_follow_up_at: d.next_follow_up_at || null })); f.post(`/leads/${lead.id}/calls`, { preserveScroll: true, onSuccess: onClose }) }
  const choice = (key: 'outcome' | 'result', items: [string, string][]) => (
    <div role="group" className="mt-1.5 flex flex-wrap gap-2">{items.map(([v, l]) => <button key={v} type="button" aria-pressed={f.data[key] === v} onClick={() => f.setData(key, v)} className={f.data[key] === v ? 'btn-primary' : 'btn'}>{l}</button>)}</div>
  )
  const hint = f.data.outcome === 'connected' ? (f.data.result === 'interested' ? 'Leave empty for tomorrow at 11 am, or the time that is already planned.' : undefined)
    : f.data.outcome === 'wrong_number' ? undefined : 'Leave empty, and a follow-up that is due comes back in about 3 hours.'
  return (
    <Modal title={`Call ${lead.name}`} onClose={onClose} footer={<Actions onClose={onClose} onSave={save} busy={f.processing} label="Save call" />}>
      <div className="space-y-4">
        {lead.do_not_call && <Note tone="bad">This customer asked not to be called.</Note>}
        <a href={telLink(lead.phone)} className="btn-primary w-full text-base" onClick={() => setStarted(Date.now())}>Dial {lead.phone}</a>
        {started && !min && <button type="button" className="btn w-full" onClick={() => setMin(((Date.now() - started) / 60000).toFixed(1))}>Call ended: fill in the time</button>}
        <div><p className="text-sm font-medium">What happened?</p>{choice('outcome', [['connected', 'Spoke'], ['no_answer', 'No answer'], ['busy', 'Busy'], ['switched_off', 'Switched off'], ['wrong_number', 'Wrong number']])}</div>
        {f.data.outcome === 'connected' && <div><p className="text-sm font-medium">What did they say?</p>{choice('result', [['interested', 'Interested'], ['call_back', 'Call back'], ['not_interested', 'Not interested'], ['do_not_call', 'Do not call again']])}</div>}
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Direction"><Select value={f.data.direction} onChange={e => f.setData('direction', e.target.value)}><option value="outgoing">I called them</option><option value="incoming">They called me</option></Select></Field>
          {f.data.outcome === 'connected' && <Field label="Minutes" error={f.errors.duration_sec}><Input inputMode="decimal" value={min} onChange={e => setMin(e.target.value)} /></Field>}
        </div>
        <Field label={f.data.outcome === 'connected' && f.data.result === 'call_back' ? 'Call back at' : 'Next follow-up'} hint={hint} error={f.errors.next_follow_up_at}><Input type="datetime-local" value={f.data.next_follow_up_at} onChange={e => f.setData('next_follow_up_at', e.target.value)} /></Field>
        <div className="flex flex-wrap gap-2">{([['In 2 hours', inputTime(new Date(Date.now() + 72e5))], ['Tomorrow 11 am', plus(1)], ['In 3 days', plus(3)]] as const).map(([l, v]) => <button key={l} type="button" className="btn" onClick={() => f.setData('next_follow_up_at', v)}>{l}</button>)}</div>
        <Field label="Notes" error={f.errors.notes}><Area value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
      </div>
    </Modal>
  )
}

export function TaskForm({ leadId, task, onClose }: { leadId?: number; task?: any; onClose: () => void }) {
  const { lookups, user } = useShared()
  const f = useForm({ title: task?.title ?? '', type: task?.type ?? lookups.taskTypes[0], priority: task?.priority ?? 'medium', due_at: inputTime(task?.due_at) || plus(1), notes: task?.notes ?? '', assignee_id: task?.assignee_id ?? user.id, lead_id: task?.lead_id ?? leadId ?? null })
  const save = () => { const o = { preserveScroll: true, onSuccess: onClose }; task ? f.put(`/tasks/${task.id}`, o) : f.post('/tasks', o) }
  const bind = (k: 'title' | 'type' | 'priority' | 'due_at' | 'notes' | 'assignee_id') => ({ value: f.data[k], onChange: (e: any) => f.setData(k, e.target.value) })
  return (
    <Modal title={task ? 'Edit task' : 'New task'} onClose={onClose} footer={<Actions onClose={onClose} onSave={save} busy={f.processing} label="Save task" />}>
      <form className="grid gap-3 sm:grid-cols-2" onSubmit={e => { e.preventDefault(); save() }}>
        <Field label="Task" className="sm:col-span-2" error={f.errors.title}><Input data-focus {...bind('title')} /></Field>
        <Field label="Due" error={f.errors.due_at}><Input type="datetime-local" {...bind('due_at')} /></Field>
        <Field label="Type" error={f.errors.type}><Select {...bind('type')}>{[...new Set([...lookups.taskTypes, f.data.type])].map(t => <option key={t}>{t}</option>)}</Select></Field>
        <Field label="Priority"><Select {...bind('priority')}>{['low', 'medium', 'high', 'urgent'].map(p => <option key={p} value={p}>{p[0].toUpperCase() + p.slice(1)}</option>)}</Select></Field>
        {user.manage && <Field label="For" error={f.errors.assignee_id}><Select {...bind('assignee_id')}>{lookups.users.filter(u => u.active || u.id === f.data.assignee_id).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>}
        <Field label="Notes" className="sm:col-span-2" error={f.errors.notes}><Area {...bind('notes')} /></Field>
        <button type="submit" hidden />
      </form>
    </Modal>
  )
}

export function PaymentForm({ leadId, invoice, unallocated = 0, onClose }: { leadId: number; invoice?: { id: number; number: string; balance_paise: number }; unallocated?: number; onClose: () => void }) {
  const { user } = useShared()
  const f = useForm({ kind: 'receipt', amount_paise: invoice?.balance_paise ?? 0, mode: 'upi', reference: '', received_on: today(), notes: '', invoice_id: invoice?.id ?? null })
  const save = () => f.post(`/leads/${leadId}/payments`, { preserveScroll: true, onSuccess: onClose })
  return (
    <Modal title={invoice ? `Payment for ${invoice.number}` : f.data.kind === 'refund' ? 'Refund' : 'Record advance'} onClose={onClose} footer={<Actions onClose={onClose} onSave={save} busy={f.processing} label="Save" />}>
      <div className="grid gap-3 sm:grid-cols-2">
        {invoice ? <p className="text-muted sm:col-span-2">Balance: {money(invoice.balance_paise)}</p> : <p className="text-muted sm:col-span-2">An advance is matched to the invoice by itself when the invoice is issued.</p>}
        {!invoice && user.manage && unallocated > 0 && <Field label="Type"><Select value={f.data.kind} onChange={e => f.setData('kind', e.target.value)}><option value="receipt">Money received</option><option value="refund">Refund to customer (up to {money(unallocated)})</option></Select></Field>}
        <Field label="Amount (₹)" error={f.errors.amount_paise}><Money data-focus value={f.data.amount_paise} onChange={v => f.setData('amount_paise', v)} /></Field>
        <Field label="Paid by"><Select value={f.data.mode} onChange={e => f.setData('mode', e.target.value)}>{Object.entries(MODES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="Date" error={f.errors.received_on}><Input type="date" max={today()} value={f.data.received_on} onChange={e => f.setData('received_on', e.target.value)} /></Field>
        <Field label="Reference" error={f.errors.reference}><Input value={f.data.reference} onChange={e => f.setData('reference', e.target.value)} /></Field>
        <Field label="Notes" className="sm:col-span-2" error={f.errors.notes}><Input value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
      </div>
    </Modal>
  )
}

export function LostReason({ onPick, onClose }: { onPick: (id: number) => void; onClose: () => void }) {
  const { lookups } = useShared()
  return <Modal title="Why was this lead lost?" onClose={onClose}><div className="grid gap-2">{lookups.lostReasons.map(r => <button key={r.id} className="btn justify-start!" onClick={() => onPick(r.id)}>{r.name}</button>)}</div></Modal>
}
