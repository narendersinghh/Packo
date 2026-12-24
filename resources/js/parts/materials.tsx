import { useForm } from '@inertiajs/react'
import { today, type Named } from '../lib'
import { Check, Field, Input, Money, Note, Select } from '../ui'
import { FormModal, onceKey } from './operations'

export interface Material { id: number; name: string; unit: string; low_stock: number; stock_qty: number; stock_value_paise: number; active: boolean; low: boolean }

export function ItemForm({ item, onClose }: { item?: Material; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ name: item?.name ?? '', unit: item?.unit ?? 'pieces', low_stock: item?.low_stock ?? 0, active: item?.active ?? true })
  const o = { preserveScroll: true, onSuccess: onClose }
  return (
    <FormModal title={item ? item.name : 'Add an item'} label={item ? 'Save' : 'Add item'} onClose={onClose} busy={f.processing} onSave={() => (item ? f.put(`/materials/${item.id}`, o) : f.post('/materials', o))}>
      <Field label="Name" className="sm:col-span-2" error={f.errors.name}><Input data-focus maxLength={80} value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field>
      <Field label="Counted in" error={f.errors.unit}><Input list="units" maxLength={20} value={f.data.unit} onChange={e => f.setData('unit', e.target.value)} /></Field><datalist id="units">{['pieces', 'rolls', 'metres', 'kg', 'packets'].map(u => <option key={u} value={u} />)}</datalist>
      <Field label="Warn when this many are left" error={f.errors.low_stock} hint="0 means no warning"><Input inputMode="decimal" value={f.data.low_stock} onChange={e => f.setData('low_stock', e.target.value)} /></Field>
      {item && <Check label="In use" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />}
    </FormModal>
  )
}

export function BuyForm({ item, vendors, onClose }: { item: Material; vendors: Named[]; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ qty: '', cost_paise: 0, vendor_id: '', owed: false, bill_number: '', entry_date: today(), notes: '', request_key: onceKey() })
  return (
    <FormModal title={`Bought: ${item.name}`} label="Save purchase" onClose={onClose} busy={f.processing} onSave={() => f.post(`/materials/${item.id}/purchases`, { preserveScroll: true, onSuccess: onClose })}>
      <Field label={`Quantity (${item.unit})`} error={f.errors.qty}><Input data-focus inputMode="decimal" value={f.data.qty} onChange={e => f.setData('qty', e.target.value)} /></Field>
      <Field label="Cost of all (₹)" error={f.errors.cost_paise} hint="Without GST that you claim back"><Money value={f.data.cost_paise} onChange={v => f.setData('cost_paise', v)} /></Field>
      <Field label="From" error={f.errors.vendor_id}><Select value={f.data.vendor_id} onChange={e => f.setData((d: any) => ({ ...d, vendor_id: e.target.value, owed: e.target.value ? d.owed : false }))}><option value="">A shop, not in the vendor list</option>{vendors.map(v => <option key={v.id} value={v.id}>{v.name}</option>)}</Select></Field>
      <Field label="Bill number" error={f.errors.bill_number}><Input maxLength={40} value={f.data.bill_number} onChange={e => f.setData('bill_number', e.target.value)} /></Field>
      <Field label="Date" error={f.errors.entry_date}><Input type="date" max={today()} value={f.data.entry_date} onChange={e => f.setData('entry_date', e.target.value)} /></Field>
      <Field label="Notes" error={f.errors.notes}><Input maxLength={300} value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
      {f.data.vendor_id && <Check className="sm:col-span-2" label="Not paid yet. Add it to what we owe this vendor" checked={f.data.owed} onChange={e => f.setData('owed', e.target.checked)} />}
    </FormModal>
  )
}

export function CountForm({ item, onClose }: { item: Material; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ qty: String(item.stock_qty), notes: '' })
  return (
    <FormModal title={`Count: ${item.name}`} label="Save count" onClose={onClose} busy={f.processing} onSave={() => f.post(`/materials/${item.id}/count`, { preserveScroll: true, onSuccess: onClose })}>
      {item.stock_qty <= 0 && <Note className="sm:col-span-2">What a count adds to an empty store has no cost, so jobs would get it for free. Use Bought to enter your first stock with its cost.</Note>}
      <Field label={`Really in the store (${item.unit})`} error={f.errors.qty} hint={`Packo has ${item.stock_qty}`}><Input data-focus inputMode="decimal" value={f.data.qty} onChange={e => f.setData('qty', e.target.value)} /></Field>
      <Field label="Why is it different?" error={f.errors.notes}><Input maxLength={300} placeholder="Such as monthly count" value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field>
    </FormModal>
  )
}
