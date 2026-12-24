import { Head, router, useForm } from '@inertiajs/react'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Badge, Card, Check, Confirm, Empty, Field, Input, Modal, Note, Page } from '../ui'

const only = (v: string) => v.replace(/[^\d.]/g, '')
const blank = { name: '', cft: '', charge: '', included_km: '', per_km: '' }

function Edit({ item, labels, onClose }: { item: any; labels: Record<string, string>; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ id: item.id ?? null, name: item.name ?? '', rates: Object.fromEntries(Object.keys(labels).map(k => [k, item.rates?.[k] || ''])), vehicles: item.vehicles ?? [], is_default: item.is_default ?? false, active: item.active ?? true })
  const errors = f.errors as Record<string, string>
  const vehicle = (n: number, k: string, v: string) => f.setData('vehicles', f.data.vehicles.map((x: any, i: number) => (i === n ? { ...x, [k]: v } : x)))
  return (
    <Modal wide title={item.id ? 'Edit rate card' : 'New rate card'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post('/rate-cards', { preserveScroll: true, onSuccess: onClose })}>Save rate card</button></>}>
      <div className="space-y-5">
        {f.hasErrors && !errors.name && <Note tone="bad">{Object.values(errors)[0]}</Note>}
        <Field label="Name" error={errors.name} hint="For example: Local moves, or City to city"><Input data-focus value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field>
        <div><h3 className="font-semibold">Rates in rupees</h3><p className="text-sm text-muted">Leave empty what you do not charge.</p>
          <div className="mt-2 grid items-end gap-3 sm:grid-cols-3">{Object.entries(labels).map(([k, l]) => <Field key={k} label={l}><Input inputMode="decimal" className="num" value={f.data.rates[k]} onChange={e => f.setData('rates', { ...f.data.rates, [k]: only(e.target.value) })} /></Field>)}</div></div>
        <div><h3 className="font-semibold">Vehicles</h3><p className="text-sm text-muted">Add these only if you charge by vehicle. The charge is for one trip.</p>
          <ul className="mt-2 space-y-3">{f.data.vehicles.map((v: any, n: number) => <li key={n} className="grid grid-cols-2 items-end gap-2 border-b border-line pb-3 sm:grid-cols-6">
            <Field label="Vehicle" className="col-span-2"><Input value={v.name} onChange={e => vehicle(n, 'name', e.target.value)} /></Field>
            {([['cft', 'Holds (CFT)'], ['charge', 'Charge (₹)'], ['included_km', 'Km included'], ['per_km', 'Each km after (₹)']] as const).map(([k, l]) => <Field key={k} label={l}><Input inputMode="decimal" className="num" value={v[k] || ''} onChange={e => vehicle(n, k, only(e.target.value))} /></Field>)}
            <button type="button" className="link col-span-2 justify-self-start text-sm sm:col-span-6" onClick={() => f.setData('vehicles', f.data.vehicles.filter((_: any, i: number) => i !== n))}>Remove {v.name || 'vehicle'}</button></li>)}</ul>
          <button type="button" className="btn mt-3" onClick={() => f.setData('vehicles', [...f.data.vehicles, blank])}><Plus size={16} aria-hidden /> Add vehicle</button></div>
        <div><Check label="Use this card first" checked={f.data.is_default} onChange={e => f.setData('is_default', e.target.checked)} /><Check label="In use" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} /></div>
      </div>
    </Modal>
  )
}

export default function RateCards({ cards, labels, start }: { cards: any[]; labels: Record<string, string>; start: Record<string, number> }) {
  const [edit, setEdit] = useState<any>(null)
  const [del, setDel] = useState<any>(null)
  const old = Object.keys(start).length > 0
  return (
    <Page back={{ href: '/settings?tab=rates', label: 'Settings' }} title="Rate cards" note="Packo suggests quotation lines from these. Staff can change every line." actions={<button className="btn-primary" onClick={() => setEdit(old ? { name: 'Standard', rates: start } : {})}><Plus size={16} aria-hidden /> New rate card</button>}>
      <Head title="Rate cards" />
      {old && <Note className="mb-4">You entered rates in Settings before. They are used until you save your first card, and the new card starts with them.</Note>}
      <Card flush>{cards.length ? <ul className="divide-y divide-line">{cards.map(c => <li key={c.id} className="flex items-start justify-between gap-3 px-4 py-3"><div className="min-w-0"><p className="font-medium">{c.name} {c.is_default && <Badge tone="info">Used first</Badge>} {!c.active && <Badge>Not in use</Badge>}</p><p className="text-sm text-muted">{Object.keys(c.rates).length} rates{c.vehicles.length > 0 && `, ${c.vehicles.length} ${c.vehicles.length === 1 ? 'vehicle' : 'vehicles'}`}</p></div><span className="flex"><button className="btn-icon" aria-label={`Edit ${c.name}`} onClick={() => setEdit(c)}><Pencil size={17} /></button><button className="btn-icon" aria-label={`Delete ${c.name}`} onClick={() => setDel(c)}><Trash2 size={17} /></button></span></li>)}</ul> : <Empty title="No rate cards yet">Packo does not guess prices. Enter your own, and Work out from rates on a quotation will use them.</Empty>}</Card>
      {edit && <Edit item={edit} labels={labels} onClose={() => setEdit(null)} />}
      {del && <Confirm title={`Delete ${del.name}?`} text="Quotations made with it stay as they are." action="Delete" onClose={() => setDel(null)} onYes={() => { router.delete(`/rate-cards/${del.id}`, { preserveScroll: true }); setDel(null) }} />}
    </Page>
  )
}
