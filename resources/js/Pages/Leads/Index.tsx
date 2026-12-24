import { Head, Link, router } from '@inertiajs/react'
import { Download, LayoutGrid, List, Phone, SlidersHorizontal, Upload } from 'lucide-react'
import { useEffect, useState, type DragEvent } from 'react'
import { clean, compact, cx, date, shortDate, useShared, when, type Lead, type Paged } from '../../lib'
import { BranchFilter } from '../../parts/Branch'
import { CallForm, Due, LostReason, userName } from '../../parts/forms'
import ImportLeads from '../../parts/ImportLeads'
import { Badge, Card, Confirm, Dot, Empty, Field, go, Input, Modal, Page, Pager, SearchBox, Select, Stars, Table, Tabs } from '../../ui'

type Row = Pick<Lead, 'id' | 'number' | 'name' | 'phone' | 'stage_id' | 'source_id' | 'owner_id' | 'rating' | 'value_paise' | 'tags' | 'pickup_city' | 'drop_city' | 'home_size' | 'move_date' | 'next_follow_up_at' | 'do_not_call' | 'created_at'>
interface Props { filters: Record<string, any>; counts: Record<string, { leads: number; value: number }>; leads?: Paged<Row>; board?: Record<string, Row[]>; views: { id: number; name: string; filters: Record<string, any> }[] }
const route = (l: Row) => [l.pickup_city, l.drop_city].filter(Boolean).join(' to ')

export default function Leads({ filters, counts, leads, board, views }: Props) {
  const { lookups, user } = useShared()
  const [picked, setPicked] = useState<number[]>([])
  const [call, setCall] = useState<Row | null>(null)
  const [open, setOpen] = useState<'import' | 'save' | 'delete' | null>(null)
  const [lost, setLost] = useState<((id: number) => void) | null>(null)
  const [more, setMore] = useState(false)
  const [name, setName] = useState('')
  const [over, setOver] = useState<number | null>(null)
  const set = (patch: Record<string, any>) => { setPicked([]); go({ ...filters, ...patch, page: undefined }) }
  // Leads chosen on another page or with other filters are out of sight, so they must not be changed or deleted.
  const shown = JSON.stringify([filters, leads?.page])
  useEffect(() => setPicked([]), [shown])
  const total = Object.values(counts).reduce((a, c) => a + c.leads, 0)
  const isBoard = filters.view === 'board'
  const narrowed = Object.keys(clean({ ...filters, view: '', sort: '' })).length > 0

  const move = (id: number, stage: number) => {
    const s = lookups.stages.find(x => x.id === stage)!
    const send = (reason?: number) => router.post(`/leads/${id}/stage`, { stage_id: stage, lost_reason_id: reason }, { preserveScroll: true, preserveState: true })
    s.kind === 'lost' ? setLost(() => send) : send()
  }
  const bulk = (data: Record<string, any>) => router.post('/leads/bulk', { ids: picked, ...data }, { preserveScroll: true, preserveState: true, onSuccess: () => setPicked([]) })
  const bulkStage = (id: number) => { const s = lookups.stages.find(x => x.id === id)!; const send = (r?: number) => bulk({ action: 'stage', stage_id: id, lost_reason_id: r }); s.kind === 'lost' ? setLost(() => send) : send() }
  const saveView = () => { if (name.trim()) router.post('/leads/views', { name, ...clean({ ...filters, page: '' }) }, { preserveScroll: true, onSuccess: () => { setOpen(null); setName('') } }) }
  const drop = (e: DragEvent, stage: number) => { e.preventDefault(); setOver(null); const id = +e.dataTransfer.getData('text/plain'); if (id) move(id, stage) }

  return (
    <Page title="Leads" note={`${total.toLocaleString('en-IN')} leads${narrowed ? ' match your filters' : ''}`} actions={<>
      <Tabs label="View" value={isBoard ? 'board' : 'list'} onChange={v => set({ view: v === 'board' ? 'board' : '' })} items={[['list', <span key="l" className="flex items-center gap-1.5"><List size={16} aria-hidden /> List</span>], ['board', <span key="b" className="flex items-center gap-1.5"><LayoutGrid size={16} aria-hidden /> Board</span>]]} />
      {user.manage && <><button className="btn max-md:hidden" onClick={() => setOpen('import')}><Upload size={16} aria-hidden /> Import</button><a className="btn max-md:hidden" href={`/leads/export?${new URLSearchParams(clean({ ...filters, page: '' }))}`}><Download size={16} aria-hidden /> Export</a></>}
    </>}>
      <Head title="Leads" />
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Name, phone or number" />
        <button className="btn md:hidden" aria-expanded={more} onClick={() => setMore(!more)}><SlidersHorizontal size={16} aria-hidden /> Filters</button>
        <div className={cx('flex-wrap items-center gap-2 md:contents', more ? 'flex w-full' : 'hidden')}>
        <BranchFilter value={filters.branch} onChange={branch => set({ branch })} />
        <Select aria-label="Source" className="mt-0! w-auto!" value={filters.source ?? ''} onChange={e => set({ source: e.target.value })}><option value="">Any source</option>{lookups.sources.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
        {user.manage && <Select aria-label="Owner" className="mt-0! w-auto!" value={filters.owner ?? ''} onChange={e => set({ owner: e.target.value })}><option value="">Any owner</option><option value="me">My leads</option><option value="none">No owner</option>{lookups.users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select>}
        <Select aria-label="Follow-up" className="mt-0! w-auto!" value={filters.follow ?? ''} onChange={e => set({ follow: e.target.value })}><option value="">Any follow-up</option><option value="overdue">Late</option><option value="today">Today</option><option value="due">Late or today</option><option value="week">Next 7 days</option></Select>
        <Select aria-label="Sort" className="mt-0! w-auto!" value={filters.sort ?? 'newest'} onChange={e => set({ sort: e.target.value })}><option value="newest">Newest first</option><option value="oldest">Oldest first</option><option value="follow_up">Next follow-up</option><option value="move_date">Move date</option><option value="value">Highest value</option><option value="name">Name</option></Select>
        </div>
        {views.map(v => <span key={v.id} className="btn py-0! pr-1!"><button className="min-h-9" onClick={() => go({ ...v.filters })}>{v.name}</button><button className="px-1.5 text-muted" aria-label={`Remove saved filter ${v.name}`} onClick={() => router.delete(`/leads/views/${v.id}`, { preserveScroll: true })}>×</button></span>)}
        {narrowed && <><button className="link text-sm" onClick={() => setOpen('save')}>Save this filter</button><button className="link text-sm" onClick={() => go({ view: filters.view })}>Clear</button></>}
      </div>

      {!isBoard && <Select aria-label="Stage" className="mt-0! mb-3 sm:hidden" value={filters.stage ?? ''} onChange={e => set({ stage: e.target.value })}><option value="">All stages, {total}</option>{lookups.stages.map(s => <option key={s.id} value={s.id}>{s.name}, {counts[s.id]?.leads ?? 0}</option>)}</Select>}
      {!isBoard && <div className="choices mb-3 max-sm:hidden" role="group" aria-label="Stage">
        <button aria-pressed={!filters.stage} onClick={() => set({ stage: '' })} className="choice">All <span className="num font-normal">{total}</span></button>
        {lookups.stages.map(s => <button key={s.id} aria-pressed={+filters.stage === s.id} onClick={() => set({ stage: s.id })} className="choice"><Dot color={s.color} /> {s.name} <span className="num font-normal">{counts[s.id]?.leads ?? 0}</span></button>)}
      </div>}

      {picked.length > 0 && <div className="sticky top-15 z-10 mb-3 flex flex-wrap items-center gap-2 rounded-xl border border-brand bg-surface p-2.5">
        <span className="px-1 font-semibold">{picked.length} chosen</span>
        <Select aria-label="Move to stage" className="mt-0! w-auto!" value="" onChange={e => bulkStage(+e.target.value)}><option value="">Move to stage</option>{lookups.stages.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
        <Select aria-label="Give to" className="mt-0! w-auto!" value="" onChange={e => bulk({ action: 'owner', owner_id: e.target.value })}><option value="">Give to</option>{lookups.users.filter(u => u.active).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select>
        <button className="btn" onClick={() => setOpen('delete')}>Delete</button><button className="btn" onClick={() => setPicked([])}>Clear</button>
      </div>}

      {leads && <Card flush>
        {leads.data.length ? <><ul className="divide-y divide-line md:hidden">{leads.data.map(l => (
          <li key={l.id} className="px-4 py-3">
            <div className="flex items-start gap-3"><Link href={`/leads/${l.id}`} className="min-w-0 flex-1"><span className="font-semibold">{l.name}</span><span className="block text-sm text-muted">{[route(l), l.home_size, shortDate(l.move_date)].filter(Boolean).join(', ') || l.phone}</span></Link>
              <button className="btn" aria-label={`Call ${l.name}`} onClick={() => setCall(l)}><Phone size={16} aria-hidden /> Call</button></div>
            <div className="mt-2 flex items-center gap-3 text-sm"><Select aria-label={`Stage of ${l.name}`} className="mt-0! w-40! py-1.5!" value={l.stage_id} onChange={e => move(l.id, +e.target.value)}>{lookups.stages.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
              {l.next_follow_up_at && <span>{when(l.next_follow_up_at)} <Due at={l.next_follow_up_at} /></span>}</div>
          </li>))}</ul>
        <div className="max-md:hidden"><Table head={<>{user.manage && <th className="th w-10"><input type="checkbox" className="size-4.5 accent-brand" aria-label="Choose all on this page" checked={picked.length === leads.data.length} onChange={e => setPicked(e.target.checked ? leads.data.map(l => l.id) : [])} /></th>}
          <th className="th">Customer</th><th className="th">Move</th><th className="th">Stage</th><th className="th">Next follow-up</th><th className="th">Owner</th><th className="th text-right">Value</th></>}>
          {leads.data.map(l => (
            <tr key={l.id} className="hover:bg-soft/60">
              {user.manage && <td className="td"><input type="checkbox" className="size-4.5 accent-brand" aria-label={`Choose ${l.name}`} checked={picked.includes(l.id)} onChange={e => setPicked(e.target.checked ? [...picked, l.id] : picked.filter(x => x !== l.id))} /></td>}
              <td className="td min-w-44"><div className="flex items-start gap-1"><button className="btn-icon -ml-2" aria-label={`Call ${l.name}`} title="Call" onClick={() => setCall(l)}><Phone size={18} /></button><div className="min-w-0">{/* Not loaded ahead: the activity log would miss that it was opened. */}<Link href={`/leads/${l.id}`} className="font-semibold hover:underline">{l.name}</Link><span className="num block text-sm text-muted">#{l.number}, <span className="whitespace-nowrap">{l.phone}</span></span>{l.tags?.map(t => <span key={t} className="mr-1"><Badge>{t}</Badge></span>)}</div></div></td>
              <td className="td min-w-32 text-sm">{route(l) || <span className="text-muted">Not known</span>}<span className="block text-muted">{[l.home_size, shortDate(l.move_date)].filter(Boolean).join(', ')}</span></td>
              <td className="td"><Select aria-label={`Stage of ${l.name}`} className="mt-0! w-40! py-1.5!" value={l.stage_id} onChange={e => move(l.id, +e.target.value)}>{lookups.stages.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></td>
              <td className="td text-sm">{l.next_follow_up_at ? <><span className="whitespace-nowrap">{when(l.next_follow_up_at)}</span> <Due at={l.next_follow_up_at} /></> : <span className="text-muted">Not set</span>}</td>
              <td className="td text-sm whitespace-nowrap">{userName(lookups.users, l.owner_id)}<span className="block text-muted">{date(l.created_at)}</span></td>
              <td className="td num text-right">{l.value_paise ? compact(l.value_paise) : ''}</td>
            </tr>))}
        </Table></div></> : <Empty title={narrowed ? 'No lead matches these filters' : 'No leads yet'}>{narrowed ? 'Change or clear the filters above.' : 'Add one with New lead, or import a sheet.'}</Empty>}
        <Pager of={leads} filters={filters} />
      </Card>}

      {board && <div className="grid grid-cols-[repeat(auto-fill,minmax(14rem,1fr))] items-start gap-3">
        {lookups.stages.map(s => (
          <section key={s.id} aria-label={s.name} onDragOver={e => { e.preventDefault(); setOver(s.id) }} onDragLeave={() => setOver(null)} onDrop={e => drop(e, s.id)} className={cx('flex min-w-0 flex-col rounded-xl bg-soft p-2', over === s.id && 'outline-2 outline-brand')}>
            <h2 className="flex items-center gap-2 px-1.5 pt-1 font-semibold"><Dot color={s.color} /> {s.name} <span className="num ml-auto font-normal text-muted">{counts[s.id]?.leads ?? 0}</span></h2>
            <p className="num px-1.5 pb-2 text-sm text-muted">{compact(counts[s.id]?.value ?? 0)}</p>
            <div className="max-h-96 min-h-24 space-y-2 overflow-y-auto">
              {board[s.id]?.map(l => (
                <article key={l.id} draggable onDragStart={e => e.dataTransfer.setData('text/plain', String(l.id))} className="cursor-grab rounded-lg border border-line bg-surface p-3">
                  <Link href={`/leads/${l.id}`} draggable={false} className="font-semibold hover:underline">{l.name}</Link>
                  <p className="text-sm text-muted">{[route(l), l.home_size, shortDate(l.move_date)].filter(Boolean).join(', ')}</p>
                  {l.next_follow_up_at && <p className="mt-1 text-sm">{when(l.next_follow_up_at)} <Due at={l.next_follow_up_at} /></p>}
                  <div className="mt-1.5 flex items-center justify-between text-sm"><span className="num font-semibold">{l.value_paise ? compact(l.value_paise) : ''}</span>{l.rating > 0 && <Stars value={l.rating} />}</div>
                  <div className="mt-2 flex items-center gap-1.5 border-t border-line pt-2">
                    <Select aria-label={`Move ${l.name}`} className="mt-0! min-h-8! py-1! text-sm!" value={l.stage_id} onChange={e => move(l.id, +e.target.value)}>{lookups.stages.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</Select>
                    <button className="btn-icon size-8!" aria-label={`Call ${l.name}`} onClick={() => setCall(l)}><Phone size={16} /></button>
                  </div>
                </article>))}
              {(counts[s.id]?.leads ?? 0) > 40 && <button className="link w-full py-2 text-sm" onClick={() => go({ ...filters, view: '', stage: s.id })}>See all {counts[s.id].leads}</button>}
            </div>
          </section>))}
      </div>}

      {call && <CallForm lead={call} onClose={() => setCall(null)} />}
      {lost && <LostReason onClose={() => setLost(null)} onPick={id => { lost(id); setLost(null) }} />}
      {open === 'import' && <ImportLeads onClose={() => setOpen(null)} />}
      {open === 'delete' && <Confirm title={`Delete ${picked.length} leads?`} text="They disappear from every list. Leads with jobs, invoices or payments are kept." action="Delete" onClose={() => setOpen(null)} onYes={() => { bulk({ action: 'delete' }); setOpen(null) }} />}
      {open === 'save' && <Modal title="Save this filter" onClose={() => setOpen(null)} footer={<button className="btn-primary" disabled={!name.trim()} onClick={saveView}>Save</button>}><form onSubmit={e => { e.preventDefault(); saveView() }}><Field label="Name"><Input data-focus maxLength={60} value={name} onChange={e => setName(e.target.value)} /></Field></form></Modal>}
    </Page>
  )
}
