import { Head, Link, router } from '@inertiajs/react'
import { useState } from 'react'
import { date, plain, useShared, when, type Paged } from '../../lib'
import { userName } from '../../parts/forms'
import { Badge, Bars, Card, Check, Confirm, Empty, Field, go, Input, Modal, Note, Page, Pager, Select, Table } from '../../ui'

export default function List({ list, people, results, items, filters }: { list: any; people: any[]; results: Record<string, number>; items: Paged<any>; filters: Record<string, any> }) {
  const { lookups } = useShared()
  const [share, setShare] = useState<number[] | null>(null)
  const [ask, setAsk] = useState<'close' | 'delete' | null>(null)
  const [due, setDue] = useState<string | null>(null)
  const left = people.reduce((n, p) => n + p.left, 0)
  const o = { preserveScroll: true, onSuccess: () => { setShare(null); setAsk(null); setDue(null) } }
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title={list.name} back={{ href: '/calls/lists', label: 'Call lists' }} note={`Finish by ${date(list.due_on)}. ${left} calls left.${list.creator ? ` Made by ${list.creator.name}.` : ''}`}
      actions={<>{list.status === 'open' ? <><button className="btn" disabled={!left} onClick={() => setShare(people.map(p => p.user_id).filter(id => lookups.users.find(u => u.id === id)?.active))}>Share again</button><button className="btn" onClick={() => setDue(list.due_on)}>Change date</button><button className="btn" onClick={() => setAsk('close')}>Close list</button></> : <button className="btn" onClick={() => router.put(`/calls/lists/${list.id}`, { status: 'open' }, o)}>Open again</button>}<button className="btn text-bad!" onClick={() => setAsk('delete')}>Delete</button></>}>
      <Head title={list.name} />
      {list.status === 'closed' && <Note tone="plain" className="mb-4">This list is closed. Nobody gets calls from it.</Note>}
      {list.note && <Note className="mb-4 whitespace-pre-line">{list.note}</Note>}
      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title="By person" flush><Table head={<><th className="th">Person</th><th className="th text-right">Leads</th><th className="th text-right">Left</th><th className="th text-right">Calls</th><th className="th text-right">Interested</th></>}>{people.map(p => <tr key={p.user_id}><td className="td font-medium">{userName(lookups.users, p.user_id)}</td><td className="td num text-right">{p.total}</td><td className="td num text-right">{p.left}</td><td className="td num text-right">{p.attempts}</td><td className="td num text-right">{p.interested}</td></tr>)}</Table></Card>
        <Card title="Results so far">{Object.keys(results).length ? <Bars rows={Object.entries(results).map(([k, v]) => ({ label: plain(k), value: Number(v) })).sort((a, b) => b.value - a.value)} /> : <Empty title="No calls yet" />}</Card>
      </div>
      <Card title="Leads" className="mt-4" flush actions={<span className="flex flex-wrap gap-2"><Select aria-label="Person" className="mt-0! w-auto!" value={filters.person ?? ''} onChange={e => set({ person: e.target.value })}><option value="">Everyone</option>{people.map(p => <option key={p.user_id} value={p.user_id}>{userName(lookups.users, p.user_id)}</option>)}</Select>
        <Select aria-label="State" className="mt-0! w-auto!" value={filters.state ?? ''} onChange={e => set({ state: e.target.value })}><option value="">All</option><option value="pending">Left to call</option><option value="done">Done</option><option value="removed">Removed</option></Select></span>}>
        {items.data.length ? <Table head={<><th className="th">Lead</th><th className="th">Person</th><th className="th">Result</th><th className="th">When</th></>}>{items.data.map(i => <tr key={i.id}><td className="td">{i.lead ? <Link className="link" href={`/leads/${i.lead.id}`}>{i.lead.name}</Link> : <span className="text-muted">Deleted lead</span>}<span className="block text-sm text-muted">{[i.lead?.pickup_city, i.lead?.drop_city].filter(Boolean).join(' to ')}</span></td><td className="td">{i.user?.name}</td>
          <td className="td">{i.result ? plain(i.result) : <span className="text-muted">Not called</span>} {i.status === 'pending' && i.attempts > 0 && <Badge>Tried {i.attempts}</Badge>}</td><td className="td whitespace-nowrap">{i.done_at ? when(i.done_at) : i.retry_at ? `Again ${when(i.retry_at)}` : ''}</td></tr>)}</Table> : <Empty title="No leads here" />}
        <Pager of={items} filters={filters} />
      </Card>
      {share && <Modal title={`Share ${left} calls`} onClose={() => setShare(null)} footer={<><button className="btn" onClick={() => setShare(null)}>Cancel</button><button className="btn-primary" disabled={!share.length} onClick={() => router.post(`/calls/lists/${list.id}/share`, { people: share }, o)}>Share calls</button></>}>
        <p>The calls that are left are shared equally between the people you tick. A promised call-back stays with the person who promised it, if they are ticked.</p>
        <div className="mt-3">{lookups.users.filter(u => u.active).map(u => <Check key={u.id} label={u.name} checked={share.includes(u.id)} onChange={e => setShare(e.target.checked ? [...share, u.id] : share.filter(x => x !== u.id))} />)}</div></Modal>}
      {due !== null && <Modal title="Change date" onClose={() => setDue(null)} footer={<button className="btn-primary" disabled={!due} onClick={() => router.put(`/calls/lists/${list.id}`, { due_on: due }, o)}>Save date</button>}><Field label="Finish by"><Input type="date" value={due} onChange={e => setDue(e.target.value)} /></Field></Modal>}
      {ask === 'close' && <Confirm bad={false} title="Close this list?" text={`${left} leads are not called yet. Nobody gets calls from a closed list. You can open it again.`} action="Close list" onClose={() => setAsk(null)} onYes={() => router.put(`/calls/lists/${list.id}`, { status: 'closed' }, o)} />}
      {ask === 'delete' && <Confirm title="Delete this list?" text="The list and its progress disappear. The leads and the calls that were made stay." action="Delete list" onClose={() => setAsk(null)} onYes={() => router.delete(`/calls/lists/${list.id}`)} />}
    </Page>
  )
}
