import { Head, router, useForm } from '@inertiajs/react'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useShared } from '../lib'
import { Area, Badge, Card, Check, Confirm, Empty, Field, Input, Modal, Page, Select } from '../ui'

function Edit({ item, company, onClose }: { item: any; company: any; onClose: () => void }) {
  const { lookups } = useShared()
  const f = useForm<Record<string, any>>({ id: item.id ?? null, name: item.name ?? '', address: item.address ?? '', state_code: item.state_code ?? company.state_code ?? '', gstin: item.gstin ?? '', phone: item.phone ?? '', invoice_prefix: item.invoice_prefix ?? '', credit_note_prefix: item.credit_note_prefix ?? '', active: item.active ?? true })
  const box = (k: string, label: string, hint?: string, upper?: boolean) => <Field label={label} hint={hint} error={f.errors[k]}><Input data-focus={k === 'name' || undefined} value={f.data[k]} onChange={e => f.setData(k, upper ? e.target.value.toUpperCase() : e.target.value)} /></Field>
  const far = f.data.state_code && f.data.state_code !== company.state_code
  return (
    <Modal title={item.id ? 'Edit branch' : 'New branch'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post('/branches', { preserveScroll: true, onSuccess: onClose })}>Save branch</button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        {box('name', 'Name')}{box('phone', 'Phone')}
        <Field label="Address on invoices" className="sm:col-span-2" error={f.errors.address}><Area rows={2} value={f.data.address} onChange={e => f.setData('address', e.target.value)} /></Field>
        <Field label="State" error={f.errors.state_code}><Select value={f.data.state_code} onChange={e => f.setData('state_code', e.target.value)}><option value="">Choose</option>{Object.entries(lookups.states).sort((a, b) => a[1].localeCompare(b[1])).map(([c, n]) => <option key={c} value={c}>{n}</option>)}</Select></Field>
        {box('gstin', 'GSTIN', far ? 'This branch is in another state. Without its own GSTIN it cannot charge GST.' : 'Leave empty to use the company GSTIN.', true)}
        {box('invoice_prefix', 'Invoice prefix', `Leave empty to share the company series (${company.invoice_prefix}).`, true)}{box('credit_note_prefix', 'Credit note prefix', `The company uses ${company.credit_note_prefix}.`, true)}
        <p className="text-sm text-muted sm:col-span-2">With its own prefix, the branch gets its own numbers, for example {f.data.invoice_prefix || 'DEL'}/26-27/0001. Set it at the start of a financial year.</p>
        <Check label="In use" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />
      </div>
    </Modal>
  )
}

export default function Branches({ branches, people, office: company }: { branches: any[]; people: any[]; office: any }) {
  const { lookups } = useShared()
  const [edit, setEdit] = useState<any>(null)
  const [del, setDel] = useState<any>(null)
  return (
    <Page back={{ href: '/settings', label: 'Settings' }} title="Branches" note="Only needed when you work from more than one office." actions={<button className="btn-primary" onClick={() => setEdit({})}><Plus size={16} aria-hidden /> New branch</button>}>
      <Head title="Branches" />
      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title="Offices" flush>{branches.length ? <ul className="divide-y divide-line">{branches.map(b => <li key={b.id} className="flex items-start justify-between gap-3 px-4 py-3"><div className="min-w-0"><p className="font-medium">{b.name} {!b.active && <Badge>Not in use</Badge>}</p><p className="break-words text-muted">{b.address}, {lookups.states[b.state_code]}</p><p className="text-sm text-muted">{b.gstin ? `GSTIN ${b.gstin}` : b.state_code === company.state_code ? 'Uses the company GSTIN' : 'No GSTIN: cannot charge GST'}{b.invoice_prefix && `, invoices ${b.invoice_prefix}`}{b.phone && `, ${b.phone}`}</p></div><span className="flex"><button className="btn-icon" aria-label={`Edit ${b.name}`} onClick={() => setEdit(b)}><Pencil size={17} /></button><button className="btn-icon" aria-label={`Delete ${b.name}`} onClick={() => setDel(b)}><Trash2 size={17} /></button></span></li>)}</ul> : <Empty title="No branches">Everything is billed from the company address in Settings.</Empty>}</Card>
        {branches.length > 0 && <Card title="Who works where" flush><p className="px-4 pb-2 text-sm text-muted">A new lead goes to the branch of its owner. People still see the same leads as before.</p><ul className="divide-y divide-line">{people.map(p => <li key={p.id} className="flex items-center justify-between gap-3 px-4 py-2"><span className="min-w-0 truncate">{p.name}</span><Select aria-label={`Branch of ${p.name}`} className="mt-0! w-44!" value={p.branch_id ?? ''} onChange={e => router.post(`/branches/people/${p.id}`, { branch_id: +e.target.value || null }, { preserveScroll: true })}><option value="">Main office</option>{branches.filter(b => b.active || b.id === p.branch_id).map(b => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></li>)}</ul></Card>}
      </div>
      {edit && <Edit item={edit} company={company} onClose={() => setEdit(null)} />}
      {del && <Confirm title={`Delete ${del.name}?`} text="Its people, leads and jobs go back to the main office." action="Delete branch" onClose={() => setDel(null)} onYes={() => { router.delete(`/branches/${del.id}`, { preserveScroll: true }); setDel(null) }} />}
    </Page>
  )
}
