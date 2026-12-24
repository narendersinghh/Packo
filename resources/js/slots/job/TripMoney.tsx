import { router, useForm } from '@inertiajs/react'
import { Paperclip, Plus } from 'lucide-react'
import { useState } from 'react'
import { date, MODES, money, today, useShared, type Named } from '../../lib'
import { Decide, EXPENSE_TONE, EXPENSE_WORD, FileInput, firstError, FormModal, ModeSelect, onceKey } from '../../parts/operations'
import { Badge, Card, Confirm, Empty, Field, Input, Money, Select } from '../../ui'

export const tab: [string, string] = ['costs', 'Costs']
export const order = 20

interface Balance { worker_id: number; name: string; advance: number; spent: number; waiting: number; balance: number }
interface Data { kinds: Record<string, string>; limit: number; expenses: any[]; advances: any[]; balances: Balance[]; settlements: any[]; people: (Named & { role: string })[]; vendors: Named[] }

function ExpenseForm({ job, data, onClose }: { job: any; data: Data; onClose: () => void }) {
  const { user } = useShared()
  const f = useForm<Record<string, any>>({ kind: 'diesel', amount_paise: 0, mode: 'cash', worker_id: '', vendor_id: '', spent_on: today(), notes: '', file: null, request_key: onceKey() })
  return (
    <FormModal title="Add trip expense" label="Save expense" onClose={onClose} busy={f.processing} error={f.errors.request_key} onSave={() => f.post(`/jobs/${job.id}/expenses`, { preserveScroll: true, onSuccess: onClose })}>
      <Field label="For" error={f.errors.kind}><Select value={f.data.kind} onChange={e => f.setData('kind', e.target.value)}>{Object.entries(data.kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
      <Field label="Amount (₹)" error={f.errors.amount_paise} hint={!user.manage && f.data.amount_paise > data.limit ? `Above ${money(data.limit)}, so a manager has to approve it` : undefined}><Money data-focus value={f.data.amount_paise} onChange={v => f.setData('amount_paise', v)} /></Field>
      {f.data.kind === 'vendor' && <Field label="Vendor" className="sm:col-span-2" error={f.errors.vendor_id} hint="This counts as paid to the vendor. Write what they charge under Vendors on this job."><Select value={f.data.vendor_id} onChange={e => f.setData('vendor_id', e.target.value)}><option value="">Choose</option>{data.vendors.map(v => <option key={v.id} value={v.id}>{v.name}</option>)}</Select></Field>}
      {f.data.kind === 'labour' && <p className="text-sm text-muted sm:col-span-2">Only for outside labour paid on the spot. The day rates of your own people are counted from Vehicle and crew.</p>}
      {f.data.kind === 'material' && <p className="text-sm text-muted sm:col-span-2">Only for material bought on the way. Material from your store is counted under Packing material.</p>}
      <Field label="Who paid" error={f.errors.worker_id}><Select value={f.data.worker_id} onChange={e => f.setData('worker_id', e.target.value)}><option value="">The office</option>{data.people.map(p => <option key={p.id} value={p.id}>{p.name}, from the advance</option>)}</Select></Field>
      <ModeSelect label="How" value={f.data.mode} onChange={v => f.setData('mode', v)} />
      <Field label="Date" error={f.errors.spent_on}><Input type="date" max={today()} value={f.data.spent_on} onChange={e => f.setData('spent_on', e.target.value)} /></Field>
      <Field label="Notes" error={f.errors.notes}><Input maxLength={300} value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
      <FileInput label="Photo of the bill" error={(f.errors as any).file ?? (f.errors as any).files} onPick={x => f.setData('file', x)} />
    </FormModal>
  )
}

function AdvanceForm({ job, people, onClose }: { job: any; people: Data['people']; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ worker_id: (people.find(p => p.role === 'driver') ?? people[0])?.id ?? '', amount_paise: 0, mode: 'cash', given_on: today(), notes: '', request_key: onceKey() })
  return (
    <FormModal title="Give an advance for this trip" label="Save advance" onClose={onClose} busy={f.processing} onSave={() => f.post(`/jobs/${job.id}/advances`, { preserveScroll: true, onSuccess: onClose })}>
      <Field label="To" error={f.errors.worker_id}><Select value={f.data.worker_id} onChange={e => f.setData('worker_id', e.target.value)}><option value="">Choose</option>{people.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
      <Field label="Amount (₹)" error={f.errors.amount_paise}><Money data-focus value={f.data.amount_paise} onChange={v => f.setData('amount_paise', v)} /></Field>
      <ModeSelect value={f.data.mode} onChange={v => f.setData('mode', v)} />
      <Field label="Date" error={f.errors.given_on}><Input type="date" max={today()} value={f.data.given_on} onChange={e => f.setData('given_on', e.target.value)} /></Field>
      <Field label="Notes" className="sm:col-span-2" error={f.errors.notes}><Input maxLength={300} value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
    </FormModal>
  )
}

function SettleForm({ job, b, onClose }: { job: any; b: Balance; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ worker_id: b.worker_id, balance_paise: b.balance, mode: 'cash', settled_on: today(), notes: '' })
  return (
    <FormModal title={`Settle with ${b.name}`} label="Settle" onClose={onClose} busy={f.processing} error={firstError(f.errors)} onSave={() => f.post(`/jobs/${job.id}/settlements`, { preserveScroll: true, onSuccess: onClose })}>
      <dl className="space-y-1 sm:col-span-2"><div className="flex justify-between"><dt>Advance given</dt><dd className="num">{money(b.advance)}</dd></div><div className="flex justify-between"><dt>Spent, with approval</dt><dd className="num">{money(b.spent)}</dd></div>
        <div className="flex justify-between border-t border-line pt-1 text-lg font-bold"><dt>{b.balance >= 0 ? `${b.name} returns` : `You pay ${b.name}`}</dt><dd className="num">{money(Math.abs(b.balance))}</dd></div></dl>
      {b.balance !== 0 && <ModeSelect label="How" value={f.data.mode} onChange={v => f.setData('mode', v)} />}
      <Field label="Date"><Input type="date" max={today()} value={f.data.settled_on} onChange={e => f.setData('settled_on', e.target.value)} /></Field>
      <Field label="Notes" className="sm:col-span-2"><Input maxLength={300} value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
    </FormModal>
  )
}

export default function TripMoney({ record: job, data }: { record: any; data: Data }) {
  const { user } = useShared()
  const [open, setOpen] = useState<'expense' | 'advance' | null>(null)
  const [settle, setSettle] = useState<Balance | null>(null)
  const [cancel, setCancel] = useState<{ url: string; text: string; undo?: boolean } | null>(null)
  const total = data.expenses.filter(e => e.status === 'approved').reduce((a, e) => a + e.amount_paise, 0)
  // Money given to a vendor on the way is part of what the vendor charges, so profit does not count it here.
  const toVendors = data.expenses.filter(e => e.status === 'approved' && e.kind === 'vendor').reduce((a, e) => a + e.amount_paise, 0)
  const act = (c: NonNullable<typeof cancel>) => { setCancel(null); c.undo ? router.delete(c.url, { preserveScroll: true }) : router.post(c.url, {}, { preserveScroll: true }) }
  return (
    <Card title={<>Trip expenses {total > 0 && <span className="num text-sm font-normal text-muted">{money(total)}{toVendors > 0 && `, ${money(toVendors)} of it to vendors`}</span>}</>} flush actions={<div className="flex flex-wrap gap-2">{user.manage && data.people.length > 0 && <button className="btn" onClick={() => setOpen('advance')}>Give advance</button>}<button className="btn" onClick={() => setOpen('expense')}><Plus size={16} aria-hidden /> Add expense</button></div>}>
      {data.expenses.length ? <ul className="divide-y divide-line">{data.expenses.map(e => (
        <li key={e.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 px-4 py-2.5">
          <span className="min-w-0"><span className="font-medium">{data.kinds[e.kind] ?? e.kind}</span>{e.vendor && `, ${e.vendor.name}`} {e.status !== 'approved' && <Badge tone={EXPENSE_TONE[e.status]}>{EXPENSE_WORD[e.status]}</Badge>}<span className="block text-sm text-muted">{[date(e.spent_on), MODES[e.mode], e.worker ? `paid by ${e.worker.name}` : 'paid by the office', e.notes, e.decision_note && `refused: ${e.decision_note}`].filter(Boolean).join(', ')}</span></span>
          <span className="ml-auto flex flex-wrap items-center justify-end gap-x-3 gap-y-1">{e.mime && <a className="link inline-flex items-center gap-1 text-sm" href={`/expenses/${e.id}/bill`} target="_blank" rel="noopener"><Paperclip size={15} aria-hidden /> Bill</a>}<span className={e.status === 'approved' ? 'num font-semibold' : e.status === 'pending' ? 'num' : 'num text-muted line-through'}>{money(e.amount_paise)}</span>
            {e.status === 'pending' && user.manage && <Decide expense={e} />}
            {!e.trip_settlement_id && ((user.manage && e.status === 'approved') || (e.status === 'pending' && (user.manage || e.recorded_by === user.id))) && <button className="link text-sm" onClick={() => setCancel({ url: `/expenses/${e.id}/cancel`, text: `${data.kinds[e.kind]} of ${money(e.amount_paise)} will not count any more. It stays in the list as cancelled.` })}>Cancel</button>}</span>
        </li>))}</ul> : <Empty title="No expenses yet">Add diesel, toll, parking and other costs of this trip, with a photo of the bill.</Empty>}
      {(data.balances.length > 0 || data.advances.length > 0) && <div className="border-t border-line px-4 py-3"><h3 className="mb-2 font-semibold">Advances</h3>
        <ul className="space-y-2">{data.balances.map(b => <li key={b.worker_id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-soft px-3 py-2"><span><span className="font-medium">{b.name}</span><span className="block text-sm text-muted">Took {money(b.advance)}, spent {money(b.spent)}{b.waiting > 0 && `, ${money(b.waiting)} waiting for approval`}</span></span><span className="flex items-center gap-3"><span className="num font-semibold">{b.balance >= 0 ? `Has ${money(b.balance)}` : `Gets ${money(-b.balance)}`}</span>{user.manage && <button className="btn" disabled={b.waiting > 0} onClick={() => setSettle(b)}>Settle</button>}</span></li>)}</ul>
        <ul className="mt-2 space-y-1 text-sm">{data.advances.map(a => <li key={a.id} className="flex flex-wrap justify-between gap-2"><span>{date(a.given_on)}: {money(a.amount_paise)} to {a.name}, {MODES[a.mode]}{a.notes && `, ${a.notes}`}</span>{user.manage && !a.trip_settlement_id && <button className="link" onClick={() => setCancel({ url: `/advances/${a.id}/cancel`, text: `The advance of ${money(a.amount_paise)} to ${a.name} is taken out.` })}>Cancel</button>}</li>)}
          {data.settlements.map(s => <li key={`s${s.id}`} className="flex flex-wrap justify-between gap-2"><span>{date(s.settled_on)}: settled with {s.name}, {s.balance_paise > 0 ? `${money(s.balance_paise)} returned` : s.balance_paise < 0 ? `${money(-s.balance_paise)} paid` : 'nothing left over'}</span>{user.manage && <button className="link" onClick={() => setCancel({ url: `/settlements/${s.id}`, undo: true, text: 'The advances and expenses are open again, so you can correct them and settle once more.' })}>Undo</button>}</li>)}</ul></div>}
      {open === 'expense' && <ExpenseForm job={job} data={data} onClose={() => setOpen(null)} />}
      {open === 'advance' && <AdvanceForm job={job} people={data.people} onClose={() => setOpen(null)} />}
      {settle && <SettleForm job={job} b={settle} onClose={() => setSettle(null)} />}
      {cancel && <Confirm title={cancel.undo ? 'Undo this settlement?' : 'Cancel this entry?'} text={cancel.text} action={cancel.undo ? 'Undo settlement' : 'Cancel entry'} onClose={() => setCancel(null)} onYes={() => act(cancel)} />}
    </Card>
  )
}
