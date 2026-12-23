import { router, useForm } from '@inertiajs/react'
import { useState, type ReactNode } from 'react'
import { MODES, money, today, type Named } from '../lib'
import { Badge, Check, Field, Input, Modal, Money, Note, Select, type Tone } from '../ui'

/** The server saves a form with the same key only once, however often the button is pressed. */
export const onceKey = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('')

export const firstError = (errors: Record<string, any>) => Object.values(errors)[0] as string | undefined

/** A window with one form: cancel, save, and the first error that has no field of its own. */
export function FormModal({ title, onClose, onSave, busy, label = 'Save', error, wide, extra, children }: { title: string; onClose: () => void; onSave: () => void; busy?: boolean; label?: string; error?: string; wide?: boolean; extra?: ReactNode; children: ReactNode }) {
  return (
    <Modal wide={wide} title={title} onClose={onClose} footer={<>{extra}<button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn-primary" disabled={busy} onClick={onSave}>{label}</button></>}>
      {error && <Note tone="bad" className="mb-3">{error}</Note>}
      <form className="grid gap-3 sm:grid-cols-2" onSubmit={e => { e.preventDefault(); if (!busy) onSave() }}>{children}<button type="submit" hidden /></form>
    </Modal>
  )
}

export const ModeSelect = ({ value, onChange, label = 'Paid by' }: { value: string; onChange: (v: string) => void; label?: string }) => <Field label={label}><Select value={value} onChange={e => onChange(e.target.value)}>{Object.entries(MODES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>

export const FileInput = ({ label, error, hint, onPick }: { label: string; error?: string; hint?: string; onPick: (f: File | null) => void }) => <Field label={label} error={error} hint={hint} className="sm:col-span-2"><Input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" onChange={e => onPick(e.target.files?.[0] ?? null)} /></Field>

/** How soon a paper runs out. */
export function Expiry({ on }: { on?: string | null }) {
  if (!on) return null
  const days = Math.round((Date.parse(on) - Date.parse(today())) / 864e5)
  const [tone, text]: [Tone, string] = days < 0 ? ['bad', 'Expired'] : days <= 30 ? ['warn', days === 0 ? 'Ends today' : `${days} ${days === 1 ? 'day' : 'days'} left`] : ['good', 'Valid']
  return <Badge tone={tone}>{text}</Badge>
}

const TYPES = ['Tata Ace', 'Bolero pickup', 'Tata 407', '14 ft truck', '17 ft truck', '19 ft truck', '22 ft container', '32 ft container', 'Car carrier']

export function VehicleForm({ vehicle, vendors, hired, onClose, onSaved }: { vehicle?: any; vendors: Named[]; hired?: boolean; onClose: () => void; onSaved?: () => void }) {
  const f = useForm<Record<string, any>>({ number: vehicle?.number ?? '', ownership: vehicle?.ownership ?? (hired ? 'hired' : 'own'), vendor_id: vehicle?.vendor_id ?? '', type: vehicle?.type ?? '', capacity_cft: vehicle?.capacity_cft ?? '', capacity_kg: vehicle?.capacity_kg ?? '', notes: vehicle?.notes ?? '', active: vehicle?.active ?? true })
  const o = { preserveScroll: true, onSuccess: () => { onSaved?.(); onClose() } }
  const save = () => (vehicle ? f.put(`/vehicles/${vehicle.id}`, o) : f.post('/vehicles', o))
  const text = (k: string, label: string, p: any = {}) => <Field label={label} error={f.errors[k]} hint={p.hint} className={p.wide ? 'sm:col-span-2' : undefined}><Input data-focus={p.focus} list={p.list} inputMode={p.mode} value={f.data[k]} onChange={e => f.setData(k, p.upper ? e.target.value.toUpperCase() : e.target.value)} /></Field>
  return (
    <FormModal title={vehicle ? vehicle.number : 'Add a vehicle'} label={vehicle ? 'Save' : 'Add vehicle'} onClose={onClose} onSave={save} busy={f.processing}>
      {text('number', 'Vehicle number', { upper: true, focus: true })}
      {text('type', 'Type', { list: 'vehicle-types' })}<datalist id="vehicle-types">{TYPES.map(t => <option key={t} value={t} />)}</datalist>
      <Field label="Whose vehicle"><Select value={f.data.ownership} onChange={e => f.setData('ownership', e.target.value)}><option value="own">Our own</option><option value="hired">Hired</option></Select></Field>
      {f.data.ownership === 'hired' ? <Field label="Transporter" error={f.errors.vendor_id} hint={vendors.length ? undefined : 'Add transporters on the Vendors page'}><Select value={f.data.vendor_id} onChange={e => f.setData('vendor_id', e.target.value)}><option value="">Not chosen</option>{vendors.map(v => <option key={v.id} value={v.id}>{v.name}</option>)}</Select></Field> : <span className="max-sm:hidden" />}
      {text('capacity_cft', 'Space (CFT)', { mode: 'decimal', hint: 'Compared with the survey' })}{text('capacity_kg', 'Load (kg)', { mode: 'numeric' })}
      {text('notes', 'Notes', { wide: true })}
      {vehicle && <Check label="In use" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />}
    </FormModal>
  )
}

export function VendorForm({ vendor, kinds, onClose }: { vendor?: any; kinds: Record<string, string>; onClose: () => void }) {
  const bank = vendor?.bank ?? {}
  const f = useForm<Record<string, any>>({ ...Object.fromEntries(['name', 'contact_name', 'phone', 'email', 'address', 'gstin', 'notes'].map(k => [k, vendor?.[k] ?? ''])), kind: vendor?.kind ?? 'transporter', active: vendor?.active ?? true, bank: Object.fromEntries(['holder', 'account', 'ifsc', 'bank', 'upi'].map(k => [k, bank[k] ?? ''])) })
  const o = { preserveScroll: true, onSuccess: onClose }
  const text = (k: string, label: string, p: any = {}) => <Field label={label} error={f.errors[k]} className={p.wide ? 'sm:col-span-2' : undefined}><Input data-focus={p.focus} type={p.type} value={f.data[k]} onChange={e => f.setData(k, p.upper ? e.target.value.toUpperCase() : e.target.value)} /></Field>
  return (
    <FormModal wide title={vendor ? vendor.name : 'Add a vendor'} label={vendor ? 'Save' : 'Add vendor'} onClose={onClose} busy={f.processing} onSave={() => (vendor ? f.put(`/vendors/${vendor.id}`, o) : f.post('/vendors', o))}>
      {text('name', 'Name', { focus: true })}
      <Field label="Kind" error={f.errors.kind}><Select value={f.data.kind} onChange={e => f.setData('kind', e.target.value)}>{Object.entries(kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
      {text('contact_name', 'Contact person')}{text('phone', 'Phone', { type: 'tel' })}{text('email', 'Email', { type: 'email' })}{text('gstin', 'GSTIN, if any', { upper: true })}{text('address', 'Address', { wide: true })}{text('notes', 'Notes', { wide: true })}
      <fieldset className="grid gap-3 border-t border-line pt-3 sm:col-span-2 sm:grid-cols-2"><legend className="sr-only">Bank details</legend><p className="font-semibold sm:col-span-2">Bank details <span className="text-sm font-normal text-muted">Stored encrypted, for managers only</span></p>
        {([['holder', 'Account name'], ['account', 'Account number'], ['ifsc', 'IFSC'], ['bank', 'Bank'], ['upi', 'UPI ID']] as const).map(([k, l]) => <Field key={k} label={l} error={(f.errors as any)[`bank.${k}`]}><Input autoComplete="off" value={f.data.bank[k]} onChange={e => f.setData('bank', { ...f.data.bank, [k]: k === 'ifsc' ? e.target.value.toUpperCase() : e.target.value })} /></Field>)}</fieldset>
      {vendor && <Check label="In use" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />}
    </FormModal>
  )
}

/** A cost that a vendor will bill. On a job page the vendor is chosen here; on the vendor's page it is known. */
export function ChargeForm({ vendor, vendors, moveId, jobs, onClose }: { vendor?: Named; vendors?: Named[]; moveId?: number; jobs?: { id: number; number: string }[]; onClose: () => void }) {
  const [who, setWho] = useState<number | ''>(vendor?.id ?? '')
  const f = useForm<Record<string, any>>({ move_id: moveId ?? '', description: '', amount_paise: 0, tax_paise: 0, bill_number: '', charged_on: today(), request_key: onceKey() })
  return (
    <FormModal title={vendor ? `Add a cost from ${vendor.name}` : 'Add a vendor to this job'} label="Add cost" onClose={onClose} busy={f.processing || !who} error={(f.errors as any).move_id} onSave={() => f.post(`/vendors/${who}/charges`, { preserveScroll: true, onSuccess: onClose })}>
      {vendors && <Field label="Vendor" className="sm:col-span-2" hint={vendors.length ? undefined : 'Add vendors on the Vendors page first'}><Select value={who} onChange={e => setWho(+e.target.value || '')}><option value="">Choose</option>{vendors.map(v => <option key={v.id} value={v.id}>{v.name}</option>)}</Select></Field>}
      <Field label="For what" className="sm:col-span-2" error={f.errors.description}><Input data-focus maxLength={200} placeholder="Such as packing team, unloading, crane" value={f.data.description} onChange={e => f.setData('description', e.target.value)} /></Field>
      <Field label="Amount agreed (₹)" error={f.errors.amount_paise} hint="With GST"><Money value={f.data.amount_paise} onChange={v => f.setData('amount_paise', v)} /></Field>
      <Field label="GST in it that you claim back (₹)" error={f.errors.tax_paise} hint="Leave empty if you cannot claim it"><Money value={f.data.tax_paise} onChange={v => f.setData('tax_paise', v)} /></Field>
      <Field label="Bill number" error={f.errors.bill_number}><Input value={f.data.bill_number} onChange={e => f.setData('bill_number', e.target.value)} /></Field>
      <Field label="Date" error={f.errors.charged_on}><Input type="date" value={f.data.charged_on} onChange={e => f.setData('charged_on', e.target.value)} /></Field>
      {jobs && jobs.length > 0 && <Field label="Job"><Select value={f.data.move_id} onChange={e => f.setData('move_id', e.target.value)}><option value="">No job</option>{jobs.map(j => <option key={j.id} value={j.id}>{j.number}</option>)}</Select></Field>}
    </FormModal>
  )
}

export function VendorPayForm({ vendor, moveId, left, jobs, onClose }: { vendor: Named; moveId?: number; left: number; jobs?: { id: number; number: string; left: number }[]; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ move_id: moveId ?? '', amount_paise: Math.max(0, left), mode: 'bank', reference: '', paid_on: today(), notes: '', request_key: onceKey() })
  return (
    <FormModal title={`Pay ${vendor.name}`} label="Save payment" onClose={onClose} busy={f.processing} onSave={() => f.post(`/vendors/${vendor.id}/payments`, { preserveScroll: true, onSuccess: onClose })}>
      <p className="text-muted sm:col-span-2">{left > 0 ? `${money(left)} is still to be paid${moveId ? ' for this job' : ''}.` : 'Nothing is owed now. This will count as paid in advance.'} This records the payment; it does not send money.</p>
      {jobs && jobs.length > 0 && <Field label="For" className="sm:col-span-2"><Select value={f.data.move_id} onChange={e => { const j = jobs.find(x => x.id === +e.target.value); f.setData((d: any) => ({ ...d, move_id: e.target.value, amount_paise: j ? Math.max(0, j.left) : d.amount_paise })) }}><option value="">No single job</option>{jobs.map(j => <option key={j.id} value={j.id}>{j.number}, {money(j.left)} left</option>)}</Select></Field>}
      <Field label="Amount (₹)" error={f.errors.amount_paise}><Money data-focus value={f.data.amount_paise} onChange={v => f.setData('amount_paise', v)} /></Field>
      <ModeSelect value={f.data.mode} onChange={v => f.setData('mode', v)} />
      <Field label="Date" error={f.errors.paid_on}><Input type="date" max={today()} value={f.data.paid_on} onChange={e => f.setData('paid_on', e.target.value)} /></Field>
      <Field label="Reference" error={f.errors.reference}><Input value={f.data.reference} onChange={e => f.setData('reference', e.target.value)} /></Field>
      <Field label="Notes" className="sm:col-span-2" error={f.errors.notes}><Input value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
    </FormModal>
  )
}

/** Cancelling needs a reason, and the entry stays visible. */
export function CancelForm({ title, url, text, onClose }: { title: string; url: string; text: string; onClose: () => void }) {
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string>()
  const [busy, setBusy] = useState(false)
  const save = () => { setBusy(true); router.post(url, { reason }, { preserveScroll: true, onSuccess: page => { if (!(page.props as any).flash?.error) onClose() }, onError: e => setError(firstError(e)), onFinish: () => setBusy(false) }) }
  return (
    <Modal title={title} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Keep it</button><button className="btn-bad" disabled={busy || !reason.trim()} onClick={save}>Cancel entry</button></>}>
      <p className="mb-3">{text}</p><Field label="Reason" error={error}><Input data-focus maxLength={200} value={reason} onChange={e => setReason(e.target.value)} /></Field>
    </Modal>
  )
}

/** Approve at once, or refuse with a reason. */
export function Decide({ expense }: { expense: { id: number; amount_paise: number } }) {
  const [refuse, setRefuse] = useState(false)
  const f = useForm({ approve: false, note: '' })
  return <>
    <span className="flex flex-wrap gap-2"><button className="btn-primary min-h-9! px-3! py-1!" onClick={() => router.post(`/expenses/${expense.id}/decide`, { approve: true }, { preserveScroll: true })}>Approve</button><button className="btn min-h-9! px-3! py-1!" onClick={() => setRefuse(true)}>Refuse</button></span>
    {refuse && <FormModal title={`Refuse ${money(expense.amount_paise)}?`} label="Refuse expense" onClose={() => setRefuse(false)} busy={f.processing} error={(f.errors as any).expense} onSave={() => f.post(`/expenses/${expense.id}/decide`, { preserveScroll: true, onSuccess: () => setRefuse(false) })}>
      <Field label="Why" className="sm:col-span-2" error={f.errors.note}><Input data-focus maxLength={200} value={f.data.note} onChange={e => f.setData('note', e.target.value)} /></Field></FormModal>}
  </>
}

export const EXPENSE_TONE: Record<string, Tone> = { pending: 'warn', approved: 'good', rejected: 'bad', cancelled: 'plain' }
export const EXPENSE_WORD: Record<string, string> = { pending: 'Waiting', approved: 'Approved', rejected: 'Refused', cancelled: 'Cancelled' }
export const left = (paise: number) => (paise < 0 ? <span className="text-warn">{money(-paise)} paid too much</span> : money(paise))
