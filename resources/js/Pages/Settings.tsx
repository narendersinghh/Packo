import { Head, router, useForm } from '@inertiajs/react'
import { ArrowDown, ArrowUp, Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { cx, date, plain, today, useShared, type Stage } from '../lib'
import { Area, Badge, Card, Check, Confirm, Dot, Field, Input, Modal, Note, Page, Select } from '../ui'

const TABS: [string, string][] = [['company', 'Company'], ['tax', 'Tax rules'], ['rates', 'Rates'], ['stages', 'Stages'], ['lists', 'Sources and reasons'], ['fields', 'Your fields'], ['items', 'Survey items'], ['documents', 'Numbers and terms']]
const opt = { preserveScroll: true, preserveState: true }
type Def = [key: string, label: string, type?: 'text' | 'number' | 'date' | 'color' | 'check' | 'area' | [string, string][], hint?: string]

/** One small form for every list in Settings. */
function Editor({ list, title, defs, item, onClose }: { list: string; title: string; defs: Def[]; item: Record<string, any>; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ id: item.id ?? null, ...Object.fromEntries(defs.map(([k, , t]) => [k, item[k] ?? (t === 'check' ? false : '')])) })
  const save = () => { f.transform(d => ({ ...d, ...(typeof d.options === 'string' ? { options: d.options.split(',').map((x: string) => x.trim()).filter(Boolean) } : {}) })); f.post(`/settings/list/${list}`, { ...opt, onSuccess: onClose }) }
  return (
    <Modal title={title} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={save}>Save</button></>}>
      <div className="space-y-3">{defs.map(([k, label, type = 'text', hint], n) => type === 'check' ? <div key={k}><Check label={label} checked={!!f.data[k]} onChange={e => f.setData(k, e.target.checked)} />{hint && <p className="text-sm text-muted">{hint}</p>}</div> : (
        <Field key={k} label={label} hint={hint} error={f.errors[k]}>{Array.isArray(type) ? <Select value={f.data[k]} onChange={e => f.setData(k, e.target.value)}>{type.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</Select> : type === 'area' ? <Area value={f.data[k]} onChange={e => f.setData(k, e.target.value)} />
          : <Input data-focus={!n || undefined} type={type === 'number' ? 'text' : type} inputMode={type === 'number' ? 'decimal' : undefined} className={type === 'color' ? 'h-11 w-20! p-1!' : ''} value={Array.isArray(f.data[k]) ? f.data[k].join(', ') : f.data[k]} onChange={e => f.setData(k, e.target.value)} />}</Field>))}</div>
    </Modal>
  )
}

function ListCard({ list, title, note, items, defs, label, blank, single }: { list: string; title: string; note?: string; items: any[]; defs: Def[]; label: (i: any) => React.ReactNode; blank: Record<string, any>; single: string }) {
  const [edit, setEdit] = useState<any>(null)
  const [del, setDel] = useState<any>(null)
  return (
    <Card title={title} actions={<button className="btn" onClick={() => setEdit(blank)}><Plus size={16} aria-hidden /> Add {single}</button>} flush>
      {note && <p className="px-4 pb-2 text-muted">{note}</p>}
      <ul className="divide-y divide-line">{items.map(i => <li key={i.id} className="flex items-center justify-between gap-3 px-4 py-1.5"><div className="min-w-0">{label(i)}</div><span className="flex"><button className="btn-icon" aria-label={`Edit ${i.name ?? i.label}`} onClick={() => setEdit(i)}><Pencil size={17} /></button><button className="btn-icon" aria-label={`Delete ${i.name ?? i.label}`} onClick={() => setDel(i)}><Trash2 size={17} /></button></span></li>)}{!items.length && <li className="px-4 py-6 text-center text-muted">Nothing here yet</li>}</ul>
      {edit && <Editor list={list} title={edit.id ? `Edit ${single}` : `Add ${single}`} defs={defs} item={edit} onClose={() => setEdit(null)} />}
      {del && <Confirm title={`Delete ${del.name ?? del.label}?`} text="Anything already saved with it stays as it is." action="Delete" onClose={() => setDel(null)} onYes={() => { router.delete(`/settings/list/${list}/${del.id}`, opt); setDel(null) }} />}
    </Card>
  )
}

function Company({ details }: { details: any }) {
  const { lookups } = useShared()
  const f = useForm<Record<string, any>>({ ...Object.fromEntries(['name', 'legal_name', 'phone', 'email', 'website', 'address', 'state_code', 'gstin', 'pan'].map(k => [k, details[k] ?? ''])), bank: { holder: '', bank: '', account: '', ifsc: '', upi: '', ...details.bank }, logo: null })
  const box = (k: string, label: string, upper?: boolean) => <Field label={label} error={f.errors[k]}><Input value={f.data[k]} onChange={e => f.setData(k, upper ? e.target.value.toUpperCase() : e.target.value)} /></Field>
  return (
    <form onSubmit={e => { e.preventDefault(); f.post('/settings/company', { ...opt, forceFormData: true, onSuccess: () => f.setData('logo', null) }) }} className="space-y-4">
      <Card title="Company"><div className="grid gap-3 sm:grid-cols-2">{box('name', 'Name')}{box('legal_name', 'Legal name on documents')}{box('phone', 'Phone')}{box('email', 'Email')}{box('website', 'Website')}<Field label="Logo" hint={details.has_logo ? 'A logo is saved. Choose a file to replace it.' : 'JPG, PNG or WebP, up to 4 MB'} error={f.errors.logo}><Input type="file" accept="image/jpeg,image/png,image/webp" onChange={e => f.setData('logo', e.target.files?.[0] ?? null)} /></Field>
        <Field label="Address" className="sm:col-span-2" error={f.errors.address}><Area rows={2} value={f.data.address} onChange={e => f.setData('address', e.target.value)} /></Field></div></Card>
      <Card title="Tax details"><div className="grid gap-3 sm:grid-cols-3"><Field label="State" error={f.errors.state_code}><Select value={f.data.state_code} onChange={e => f.setData('state_code', e.target.value)}><option value="">Choose</option>{Object.entries(lookups.states).sort((a, b) => a[1].localeCompare(b[1])).map(([c, n]) => <option key={c} value={c}>{n}</option>)}</Select></Field>{box('gstin', 'GSTIN', true)}{box('pan', 'PAN', true)}</div></Card>
      <Card title="Bank details on invoices"><div className="grid gap-3 sm:grid-cols-3">{([['holder', 'Account name'], ['bank', 'Bank'], ['account', 'Account number'], ['ifsc', 'IFSC'], ['upi', 'UPI ID']] as const).map(([k, l]) => <Field key={k} label={l}><Input autoComplete="off" value={f.data.bank[k] ?? ''} onChange={e => f.setData('bank', { ...f.data.bank, [k]: e.target.value })} /></Field>)}</div></Card>
      <button className="btn-primary" disabled={f.processing}>Save company details</button>
    </form>
  )
}

function Options({ settings, title, note, defs }: { settings: any; title: string; note?: string; defs: Def[] }) {
  const f = useForm<Record<string, any>>(Object.fromEntries(defs.map(([k]) => [k, settings[k] ?? ''])))
  return (
    <Card title={title}><form onSubmit={e => { e.preventDefault(); f.put('/settings/options', opt) }}>{note && <p className="mb-3 text-muted">{note}</p>}
      <div className="grid gap-3 sm:grid-cols-3">{defs.map(([k, l, t, h]) => <Field key={k} label={l} hint={h} error={f.errors[k]} className={t === 'area' ? 'sm:col-span-3' : undefined}>{t === 'area' ? <Area rows={4} value={f.data[k]} onChange={e => f.setData(k, e.target.value)} /> : <Input inputMode={t === 'number' ? 'numeric' : undefined} value={f.data[k]} onChange={e => f.setData(k, t === 'number' ? e.target.value : e.target.value.toUpperCase())} />}</Field>)}</div>
      <button className="btn-primary mt-4" disabled={f.processing}>Save</button></form></Card>
  )
}

function Rates({ rates }: { rates: Record<string, number> }) {
  const [r, setR] = useState<Record<string, any>>(rates)
  const rows: [string, string][] = [['base_charge', 'Base charge for every move (₹)'], ['included_km', 'Distance included in it (km)'], ['per_km', 'Each km after that (₹)'], ['transport_per_cft', 'Transport per CFT (₹)'], ['packing_per_cft', 'Packing per CFT (₹)'], ['loading_per_cft', 'Loading per CFT (₹)'], ['unloading_per_cft', 'Unloading per CFT (₹)'], ['floor_per_cft', 'Stairs: per CFT for each floor (₹)'], ['car', 'Each car (₹)'], ['bike', 'Each bike (₹)'], ['insurance_percent', 'Risk cover (% of declared value)']]
  return (
    <Card title="Rates for the price calculator"><p className="mb-3 text-muted">Packo suggests quotation lines from these. Leave 0 for anything you do not charge. Staff can change every suggested line.</p>
      <form onSubmit={e => { e.preventDefault(); router.put('/settings/options', { rates: Object.fromEntries(rows.map(([k]) => [k, +r[k] || 0])) }, opt) }}><div className="grid gap-3 sm:grid-cols-3">{rows.map(([k, l]) => <Field key={k} label={l}><Input inputMode="decimal" className="num" value={r[k]} onChange={e => setR({ ...r, [k]: e.target.value.replace(/[^\d.]/g, '') })} /></Field>)}</div><button className="btn-primary mt-4">Save rates</button></form></Card>
  )
}

function Stages() {
  const { lookups } = useShared()
  const [edit, setEdit] = useState<any>(null)
  const [del, setDel] = useState<Stage | null>(null)
  const [to, setTo] = useState('')
  const s = lookups.stages
  const swap = (i: number, by: number) => { const ids = s.map(x => x.id); [ids[i], ids[i + by]] = [ids[i + by], ids[i]]; router.post('/settings/stages/order', { ids }, opt) }
  return (
    <Card title="Stages" actions={<button className="btn" onClick={() => setEdit({ color: '#0284c7', kind: 'open' })}><Plus size={16} aria-hidden /> Add stage</button>} flush>
      <ol className="divide-y divide-line">{s.map((x, i) => <li key={x.id} className="flex items-center gap-2 px-4 py-1.5"><Dot color={x.color} /><span className="min-w-0 flex-1">{x.name} {x.is_initial && <Badge tone="info">First</Badge>} {x.kind !== 'open' && <Badge tone={x.kind === 'lost' ? 'bad' : 'good'}>{{ booked: 'Counts as booked', won: 'Move finished', lost: 'Lost' }[x.kind]}</Badge>}</span>
        <button className="btn-icon" disabled={!i} aria-label={`Move ${x.name} up`} onClick={() => swap(i, -1)}><ArrowUp size={17} /></button><button className="btn-icon" disabled={i === s.length - 1} aria-label={`Move ${x.name} down`} onClick={() => swap(i, 1)}><ArrowDown size={17} /></button><button className="btn-icon" aria-label={`Edit ${x.name}`} onClick={() => setEdit(x)}><Pencil size={17} /></button><button className="btn-icon" aria-label={`Delete ${x.name}`} onClick={() => { setTo(''); setDel(x) }}><Trash2 size={17} /></button></li>)}</ol>
      {edit && <Editor list="stages" title={edit.id ? 'Edit stage' : 'Add stage'} item={edit} onClose={() => setEdit(null)} defs={[['name', 'Name'], ['color', 'Colour', 'color'], ['kind', 'Meaning', [['open', 'Still open'], ['booked', 'Booking confirmed'], ['won', 'Move finished'], ['lost', 'Lost']]], ['is_initial', 'New leads start here', 'check']]} />}
      {del && <Modal title={`Delete ${del.name}?`} onClose={() => setDel(null)} footer={<><button className="btn" onClick={() => setDel(null)}>Keep it</button><button className="btn-bad" onClick={() => { router.delete(`/settings/stages/${del.id}`, { ...opt, data: { move_to: to || null } }); setDel(null) }}>Delete stage</button></>}><Field label="Move its leads to"><Select value={to} onChange={e => setTo(e.target.value)}><option value="">There are no leads in it</option>{s.filter(x => x.id !== del.id && x.kind === del.kind).map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></Field></Modal>}
    </Card>
  )
}

export default function Settings({ tab: first, details, settings, fields, items, taxes }: any) {
  const { lookups } = useShared()
  const [tab, setTab] = useState(TABS.some(t => t[0] === first) ? first : 'company')
  const pick = (t: string) => { setTab(t); history.replaceState(history.state, '', `/settings?tab=${t}`) }
  const [types, setTypes] = useState<string>(settings.task_types.join(', '))
  return (
    <Page title="Settings">
      <Head title="Settings" />
      <div className="grid items-start gap-4 lg:grid-cols-[13rem_1fr]">
        <nav aria-label="Settings" className="flex gap-1 overflow-x-auto lg:flex-col">{TABS.map(([k, l]) => <button key={k} aria-current={k === tab ? 'page' : undefined} onClick={() => pick(k)} className={cx('min-h-10 rounded-lg px-3 text-left font-medium whitespace-nowrap', k === tab ? 'bg-brand-soft text-brand-text' : 'hover:bg-soft')}>{l}</button>)}</nav>
        <div className="min-w-0 space-y-4">
          {tab === 'company' && <Company details={details} />}
          {tab === 'tax' && <><Note tone="warn">GST on moving depends on your registration, the customer and whether you issue an LR. Ask your accountant to check each rule, then tick Confirmed. Invoices cannot be issued with an unconfirmed rule.</Note>
            <ListCard list="taxes" title="Tax rules" single="tax rule" items={taxes} blank={{ mode: 'forward', rate: '', effective_from: today() }} label={(t: any) => <><span className="font-medium">{t.name}</span> {t.confirmed ? <Badge tone="good">Confirmed</Badge> : <Badge tone="warn">Not confirmed</Badge>}<span className="block text-sm text-muted">{t.mode === 'forward' ? `${t.rate}% charged on the invoice` : t.mode === 'reverse' ? `${t.rate}% paid by the customer (reverse charge)` : 'No tax'}{t.sac && `, SAC ${t.sac}`}, from {date(t.effective_from)}{t.effective_to && ` to ${date(t.effective_to)}`}</span></>}
              defs={[['name', 'Name staff will see'], ['mode', 'How tax works', [['forward', 'You charge it on the invoice'], ['reverse', 'The customer pays it (reverse charge)'], ['exempt', 'Exempt']]], ['rate', 'Rate (%)', 'number'], ['sac', 'SAC code'], ['note', 'Note printed on the document'], ['effective_from', 'Applies from', 'date'], ['effective_to', 'Applies until', 'date', 'Leave empty if it is still in force'], ['confirmed', 'Confirmed by our accountant', 'check', 'Changing the rate, type or SAC clears this, so tick it again after checking.']]} /></>}
          {tab === 'rates' && <Rates rates={settings.rates} />}
          {tab === 'stages' && <><Stages /><Card title="New leads"><Check label="Give each new lead to the next available person" checked={settings.auto_assign} onChange={e => router.put('/settings/options', { auto_assign: e.target.checked }, opt)} /><p className="text-sm text-muted">Choose who takes part on the Team page.</p></Card></>}
          {tab === 'lists' && <div className="grid items-start gap-4 xl:grid-cols-2"><ListCard list="sources" title="Lead sources" single="source" items={lookups.sources} blank={{}} label={(i: any) => i.name} defs={[['name', 'Name']]} /><ListCard list="reasons" title="Reasons for losing a lead" single="reason" items={lookups.lostReasons} blank={{}} label={(i: any) => i.name} defs={[['name', 'Reason']]} />
            <Card title="Task types"><Field label="Types" hint="Separate with commas"><Input value={types} onChange={e => setTypes(e.target.value)} /></Field><button className="btn-primary mt-3" onClick={() => router.put('/settings/options', { task_types: types.split(',').map(t => t.trim()).filter(Boolean) }, opt)}>Save types</button></Card></div>}
          {tab === 'fields' && <ListCard list="fields" title="Your own lead fields" note="Extra details to record on every lead." single="field" items={fields} blank={{ type: 'text', active: true }} label={(i: any) => <>{i.label} <span className="text-sm text-muted">{plain(i.type)}{i.required && ', needed'}</span> {!i.active && <Badge>Hidden</Badge>}</>} defs={[['label', 'Name'], ['type', 'Type', [['text', 'Short text'], ['textarea', 'Long text'], ['number', 'Number'], ['date', 'Date'], ['dropdown', 'Choose from a list'], ['yesno', 'Yes or no']]], ['options', 'Choices, for a list', 'text', 'Separate with commas'], ['required', 'Must be filled in', 'check'], ['active', 'Show on the lead form', 'check']]} />}
          {tab === 'items' && <ListCard list="items" title="Survey items" note="Volumes are starting values. Correct them to match how you measure." single="item" items={items} blank={{ room: 'Other' }} label={(i: any) => <>{i.name} <span className="num text-sm text-muted">{i.room}, {i.cft} CFT</span></>} defs={[['name', 'Item'], ['room', 'Room'], ['cft', 'Volume in CFT', 'number']]} />}
          {tab === 'documents' && <><Options settings={settings} title="Number prefixes" note="Numbers restart each financial year, for example INV/26-27/0001. Change a prefix only at the start of a year." defs={[['invoice_prefix', 'Invoice'], ['credit_note_prefix', 'Credit note'], ['quotation_prefix', 'Quotation'], ['receipt_prefix', 'Receipt'], ['lr_prefix', 'LR'], ['job_prefix', 'Job']]} />
            <Options settings={settings} title="Days and terms" defs={[['quotation_valid_days', 'Quotation valid for (days)', 'number'], ['invoice_due_days', 'Invoice due after (days)', 'number'], ['quotation_terms', 'Quotation terms', 'area'], ['invoice_terms', 'Invoice terms', 'area'], ['lr_terms', 'LR terms', 'area']]} /></>}
        </div>
      </div>
    </Page>
  )
}
