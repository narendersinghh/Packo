import { Head, Link, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useEffect, useState } from 'react'
import { plus, shortDate, today, useShared, xsrf, type Paged } from '../../lib'
import { Area, Badge, Card, Check, Empty, Field, go, Input, Modal, Note, Page, Pager, Select, Table, Tabs } from '../../ui'

const QUIET: [string, string][] = [['', 'Any'], ['0', 'Never called'], ['7', 'No call in the last 7 days'], ['30', 'No call in the last 30 days'], ['90', 'No call in the last 90 days']]

function Form({ onClose }: { onClose: () => void }) {
  const { lookups } = useShared()
  const f = useForm({ name: '', note: '', due_on: plus(1).slice(0, 10), people: [] as number[], keep_owner: true, filters: {} as Record<string, any> })
  const [found, setFound] = useState<{ total: number; max: number } | null>(null)
  const filters = JSON.stringify(f.data.filters)
  useEffect(() => {
    const c = new AbortController()
    const t = setTimeout(() => fetch('/calls/lists/preview', { method: 'POST', body: JSON.stringify({ filters: JSON.parse(filters) }), headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, signal: c.signal })
      .then(r => (r.ok ? r.json() : null)).then(setFound).catch(() => {}), 300)
    return () => { clearTimeout(t); c.abort() }
  }, [filters])
  const set = (k: string, v: any) => f.setData('filters', { ...f.data.filters, [k]: v })
  const flip = (list: number[], id: number) => (list.includes(id) ? list.filter(x => x !== id) : [...list, id])
  const chips = (label: string, key: 'stages' | 'sources', items: { id: number; name: string }[], hint?: string) => (
    <fieldset className="sm:col-span-2"><legend className="text-sm font-medium">{label}</legend><div className="mt-1.5 flex flex-wrap gap-1.5">{items.map(s => { const on = (f.data.filters[key] ?? []).includes(s.id); return <button key={s.id} type="button" aria-pressed={on} className={on ? 'btn-primary' : 'btn'} onClick={() => set(key, flip(f.data.filters[key] ?? [], s.id))}>{s.name}</button> })}</div>{hint && <p className="mt-1 text-sm text-muted">{hint}</p>}</fieldset>
  )
  const day = (label: string, key: string) => <Field label={label}><Input type="date" value={f.data.filters[key] ?? ''} onChange={e => set(key, e.target.value)} /></Field>
  const errors = f.errors as Record<string, string>
  return (
    <Modal wide title="New call list" onClose={onClose} footer={<><p role="status" className="mr-auto self-center font-medium">{found ? `${found.total.toLocaleString('en-IN')} leads match${found.total && !f.data.people.length ? '. Tick who calls them.' : ''}` : ''}</p><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing || !found?.total || !f.data.people.length} onClick={() => f.post('/calls/lists')}>Make list</button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Name" error={errors.name}><Input data-focus value={f.data.name} placeholder="Old enquiries from Pune" onChange={e => f.setData('name', e.target.value)} /></Field>
        <Field label="Finish by" error={errors.due_on}><Input type="date" min={today()} value={f.data.due_on} onChange={e => f.setData('due_on', e.target.value)} /></Field>
        <Field label="What to say" hint="The caller sees this with every lead" className="sm:col-span-2" error={errors.note}><Area rows={2} value={f.data.note} onChange={e => f.setData('note', e.target.value)} /></Field>
        {errors.filters && <Note tone="bad" className="sm:col-span-2">{errors.filters}</Note>}
        {chips('Stage', 'stages', lookups.stages, 'With no stage chosen: every lead that is not booked or closed.')}
        {chips('Source', 'sources', lookups.sources)}
        <Field label="Last call"><Select value={f.data.filters.quiet_days ?? ''} onChange={e => set('quiet_days', e.target.value === '' ? null : Number(e.target.value))}>{QUIET.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="Owner"><Select value={f.data.filters.owner ?? ''} onChange={e => set('owner', e.target.value)}><option value="">Anyone</option><option value="none">No owner</option>{lookups.users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>
        <Field label="From or to city"><Input value={f.data.filters.city ?? ''} onChange={e => set('city', e.target.value)} /></Field>
        <Field label="Tag"><Input value={f.data.filters.tag ?? ''} onChange={e => set('tag', e.target.value)} /></Field>
        {day('Lead added from', 'from')}{day('Lead added until', 'to')}{day('Moving from', 'move_from')}{day('Moving until', 'move_to')}
        {found && found.total > found.max && <Note tone="warn" className="sm:col-span-2">A list holds {found.max.toLocaleString('en-IN')} leads. The newest go in.</Note>}
        <fieldset className="sm:col-span-2"><legend className="text-sm font-medium">Share between</legend><div className="grid sm:grid-cols-2">{lookups.users.filter(u => u.active).map(u => <Check key={u.id} label={u.name} checked={f.data.people.includes(u.id)} onChange={() => f.setData('people', flip(f.data.people, u.id))} />)}</div>{errors.people && <p role="alert" className="text-sm text-bad">{errors.people}</p>}
          <Check label="Leads stay with their owner when the owner is ticked" checked={f.data.keep_owner} onChange={e => f.setData('keep_owner', e.target.checked)} /></fieldset>
      </div>
      <p className="mt-3 text-sm text-muted">Left out by itself: customers who asked not to be called, wrong numbers, and leads waiting on another open list.</p>
    </Modal>
  )
}

export default function Lists({ lists, filters }: { lists: Paged<any>; filters: Record<string, any> }) {
  const [adding, setAdding] = useState(false)
  return (
    <Page title="Call lists" back={{ href: '/calls', label: 'Next call' }} actions={<><Tabs label="Show" value={filters.show ?? 'open'} onChange={show => go({ show })} items={[['open', 'Open'], ['closed', 'Closed']]} /><button className="btn-primary" onClick={() => setAdding(true)}><Plus size={17} aria-hidden /> New list</button></>}>
      <Head title="Call lists" />
      <Card flush>{lists.data.length ? <Table head={<><th className="th">List</th><th className="th">Finish by</th><th className="th text-right">Leads</th><th className="th text-right">Left</th><th className="th text-right">Interested</th></>}>{lists.data.map(l => (
        <tr key={l.id}><td className="td"><Link className="link" href={`/calls/lists/${l.id}`}>{l.name}</Link><span className="block text-sm text-muted">{l.creator?.name}</span></td><td className="td whitespace-nowrap">{shortDate(l.due_on)} {l.status === 'open' && l.left_count > 0 && l.due_on < today() && <Badge tone="bad">Late</Badge>}</td><td className="td num text-right">{l.items_count}</td><td className="td num text-right">{l.left_count}</td><td className="td num text-right">{l.interested_count}</td></tr>))}</Table>
        : <Empty title={filters.show === 'closed' ? 'No closed lists' : 'No open lists'}>Choose leads with filters, share them between people, and set a date.</Empty>}
        <Pager of={lists} filters={filters} /></Card>
      {adding && <Form onClose={() => setAdding(false)} />}
    </Page>
  )
}
