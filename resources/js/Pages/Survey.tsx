import { Head, Link, router, useForm } from '@inertiajs/react'
import { Minus, Phone, Plus, Trash2 } from 'lucide-react'
import { useMemo, useState } from 'react'
import { inputTime, telLink, useShared } from '../lib'
import { useUnsaved } from '../parts/unsaved'
import { Area, Card, Confirm, Empty, Field, Input, Money, Note, Page, Select } from '../ui'

interface Item { room: string; name: string; qty: number; cft: number; fragile: boolean; dismantle: boolean; declared_value_paise: number; remarks: string | null }

export default function Survey({ survey, library }: { survey: any; library: { id: number; room: string; name: string; cft: number }[] }) {
  const { lookups } = useShared()
  const f = useForm({ mode: survey.mode, status: survey.status, scheduled_at: inputTime(survey.scheduled_at), surveyor_id: survey.surveyor_id ?? '', notes: survey.notes ?? '', items: survey.items.map((i: any) => ({ room: i.room, name: i.name, qty: i.qty, cft: i.cft, fragile: i.fragile, dismantle: i.dismantle, declared_value_paise: i.declared_value_paise, remarks: i.remarks })) as Item[] })
  const rooms = useMemo(() => [...new Set(library.map(l => l.room))], [library])
  const [room, setRoom] = useState(rooms[0] ?? 'Other')
  const [find, setFind] = useState('')
  const [own, setOwn] = useState({ name: '', cft: '' })
  const [del, setDel] = useState(false)
  const items = f.data.items
  const setItems = (i: Item[]) => f.setData('items', i)
  const change = (n: number, patch: Partial<Item>) => setItems(items.map((x, i) => (i === n ? { ...x, ...patch } : x)))
  const add = (name: string, cft: number, r = room) => {
    const at = items.findIndex(i => i.name === name && i.room === r)
    at >= 0 ? change(at, { qty: items[at].qty + 1 }) : setItems([...items, { room: r, name, qty: 1, cft, fragile: false, dismantle: false, declared_value_paise: 0, remarks: null }])
  }
  useUnsaved(f.isDirty && !del, 'Leave without saving this survey?')
  const empty = items.filter(i => !(+i.cft > 0)).length
  const cft = items.reduce((a, i) => a + i.qty * (+i.cft || 0), 0)
  const shown = library.filter(l => (find ? l.name.toLowerCase().includes(find.toLowerCase()) : l.room === room))
  const save = (status?: string) => { f.transform(d => ({ ...d, status: status ?? d.status, scheduled_at: d.scheduled_at || null, surveyor_id: d.surveyor_id || null })); f.put(`/surveys/${survey.id}`, { preserveScroll: true, preserveState: true, onSuccess: () => { const saved = { ...f.data, status: status ?? f.data.status }; f.setDefaults(saved); f.setData(saved) } }) }
  return (
    <Page back={survey.lead.open ? { href: `/leads/${survey.lead.id}?tab=quotes`, label: survey.lead.name } : { href: '/calendar', label: 'Calendar' }} title="Survey" note={`${items.reduce((a, i) => a + i.qty, 0)} items, ${+cft.toFixed(2)} CFT. ${survey.lead.name}${survey.lead.from ? `, ${survey.lead.from}` : ''}`} actions={<>
      <button className="btn-icon" aria-label="Delete survey" onClick={() => setDel(true)}><Trash2 size={18} /></button>
      {survey.lead.phone && <a className="btn" href={telLink(survey.lead.phone)}><Phone size={16} aria-hidden /> Call</a>}{survey.lead.open && survey.status === 'done' && <Link className="btn" href={`/leads/${survey.lead.id}/quotations/new`}>Make quotation</Link>}
      {f.data.status !== 'done' && <button className="btn" disabled={f.processing} onClick={() => save()}>Save</button>}<button className="btn-primary" disabled={f.processing} onClick={() => save('done')}>{f.data.status === 'done' ? 'Save survey' : 'Save as done'}</button></>}>
      <Head title="Survey" />
      {f.hasErrors && <p role="alert" className="mb-3 rounded-lg bg-bad-soft px-3 py-2 text-bad">{Object.values(f.errors)[0] as string}</p>}
      <Card className="mb-4"><div className="grid gap-3 sm:grid-cols-4">
        <Field label="How"><Select value={f.data.mode} onChange={e => f.setData('mode', e.target.value)}><option value="visit">Home visit</option><option value="video">Video call</option><option value="photos">From photos</option></Select></Field>
        <Field label="When"><Input type="datetime-local" value={f.data.scheduled_at} onChange={e => f.setData('scheduled_at', e.target.value)} /></Field>
        <Field label="Who"><Select value={f.data.surveyor_id} onChange={e => f.setData('surveyor_id', e.target.value)}><option value="">Not decided</option>{lookups.users.filter(u => u.active || u.id === survey.surveyor_id).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>
        <Field label="Status"><Select value={f.data.status} onChange={e => f.setData('status', e.target.value)}><option value="scheduled">Planned</option><option value="done">Done</option><option value="cancelled">Cancelled</option></Select></Field>
      </div></Card>
      <div className="grid items-start gap-4 lg:grid-cols-[22rem_1fr]">
        <Card title="Add items">
          <Input type="search" aria-label="Find an item" placeholder="Find an item" className="mt-0!" value={find} onChange={e => setFind(e.target.value)} />
          {!find && <div className="mt-3 flex flex-wrap gap-1.5" role="group" aria-label="Room">{rooms.map(r => <button key={r} aria-pressed={r === room} className={r === room ? 'btn-primary min-h-9! px-3! py-1!' : 'btn min-h-9! px-3! py-1!'} onClick={() => setRoom(r)}>{r}</button>)}</div>}
          <ul className="mt-3 max-h-80 divide-y divide-line overflow-y-auto">{shown.map(l => <li key={l.id}><button className="flex w-full items-center justify-between gap-2 py-2 text-left hover:text-brand-text" onClick={() => add(l.name, l.cft, l.room)}><span>{l.name}</span><span className="num flex items-center gap-2 text-sm text-muted">{l.cft} CFT <Plus size={17} aria-hidden /></span></button></li>)}{!shown.length && <li className="py-3 text-muted">Not in the list. Add it below.</li>}</ul>
          <form className="mt-3 flex items-end gap-2 border-t border-line pt-3" onSubmit={e => { e.preventDefault(); if (own.name.trim()) { add(own.name.trim(), +own.cft || 0); setOwn({ name: '', cft: '' }) } }}>
            <Field label="Other item" className="flex-1"><Input maxLength={80} value={own.name} onChange={e => setOwn({ ...own, name: e.target.value })} /></Field><Field label="CFT" className="w-20"><Input inputMode="decimal" value={own.cft} onChange={e => setOwn({ ...own, cft: e.target.value })} /></Field><button className="btn">Add</button>
          </form>
        </Card>
        <Card title="Item list" flush>
          {empty > 0 && <Note tone="warn" className="mx-4 mb-3">{empty === 1 ? '1 item has' : `${empty} items have`} no CFT, so the volume is too low.</Note>}
          {items.length ? [...new Set(items.map(i => i.room))].map(r => (
            <div key={r}><h3 className="bg-soft px-4 py-1.5 text-sm font-semibold">{r}, {+items.filter(i => i.room === r).reduce((a, i) => a + i.qty * (+i.cft || 0), 0).toFixed(2)} CFT</h3>
              <ul className="divide-y divide-line">{items.map((i, n) => i.room === r && (
                <li key={n} className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-2 px-4 py-2.5">
                  <span className="self-center font-medium">{i.name}</span>
                  <span className="flex items-center gap-1"><button className="btn-icon" aria-label={`One less ${i.name}`} onClick={() => (i.qty > 1 ? change(n, { qty: i.qty - 1 }) : setItems(items.filter((_, k) => k !== n)))}>{i.qty > 1 ? <Minus size={17} /> : <Trash2 size={17} />}</button><span className="num w-7 text-center font-semibold">{i.qty}</span><button className="btn-icon" aria-label={`One more ${i.name}`} onClick={() => change(n, { qty: i.qty + 1 })}><Plus size={17} /></button></span>
                  <div className="col-span-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                    <label className="flex items-center gap-1.5">CFT each <Input inputMode="decimal" aria-label={`CFT of ${i.name}`} className="num mt-0! min-h-8! w-18! py-1!" value={i.cft} onChange={e => change(n, { cft: e.target.value as any })} /></label>
                    <label className="flex items-center gap-1.5"><input type="checkbox" className="size-4 accent-brand" checked={i.fragile} onChange={e => change(n, { fragile: e.target.checked })} /> Fragile</label>
                    <label className="flex items-center gap-1.5"><input type="checkbox" className="size-4 accent-brand" checked={i.dismantle} onChange={e => change(n, { dismantle: e.target.checked })} /> Needs taking apart</label>
                    <label className="flex items-center gap-1.5">Value ₹ <Money aria-label={`Declared value of ${i.name}`} className="mt-0! min-h-8! w-26! py-1!" value={i.declared_value_paise} onChange={v => change(n, { declared_value_paise: v })} /></label>
                  </div>
                </li>))}</ul></div>)) : <Empty title="No items yet">Tap items on the left. Tap again to add more of the same.</Empty>}
          <div className="p-4"><Field label="Notes" error={f.errors.notes}><Area value={f.data.notes} onChange={e => f.setData('notes', e.target.value)} /></Field></div>
        </Card>
      </div>
      {del && <Confirm title="Delete this survey?" text="The item list is removed." action="Delete survey" onClose={() => setDel(false)} onYes={() => router.delete(`/surveys/${survey.id}`)} />}
    </Page>
  )
}
