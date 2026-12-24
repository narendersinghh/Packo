import { Head, Link, useForm } from '@inertiajs/react'
import { ReportTabs } from '../parts/ReportTabs'
import { Pencil } from 'lucide-react'
import { useState } from 'react'
import { compact, PERIODS, useShared } from '../lib'
import { Card, Empty, Field, go, Input, Modal, Page, Select, Table, Tabs } from '../ui'

interface Row { id: string | number | null; source_id: number | null; name: string | null; total: number; booked: number; value: number; lost: number }
const pct = (a: number, b: number) => (b ? `${Math.round((a / b) * 100)}%` : '')
const Stat = ({ label, value }: { label: string; value: string | number }) => <div className="card p-4"><p className="text-sm text-muted">{label}</p><p className="num mt-1 text-2xl font-bold">{value}</p></div>
const BY: [string, string][] = [['source', 'Source'], ['campaign', 'Campaign'], ['ad', 'Ad'], ['form', 'Form'], ['page', 'Landing page']]

function Rename({ kind, row, onClose }: { kind: string; row: Row; onClose: () => void }) {
  const f = useForm({ kind, id: String(row.id), source_id: row.source_id, name: row.name ?? '' })
  const save = () => f.post('/ad-report/name', { preserveScroll: true, onSuccess: onClose })
  return <Modal title={`Name for ${kind} ${row.id}`} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={save}>Save name</button></>}>
    <form onSubmit={e => { e.preventDefault(); save() }}><Field label="Name" hint="Used for old leads and for every new one with this number." error={f.errors.name}><Input data-focus value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field></form></Modal>
}

export default function AdReport({ filters, by, period, total, again, rows }: { filters: Record<string, any>; by: string; period: string; total: Omit<Row, 'id' | 'name' | 'source_id'>; again: number; rows: Row[] }) {
  const { lookups, user } = useShared()
  const [naming, setNaming] = useState<Row | null>(null)
  const source = (id: number | null) => lookups.sources.find(s => s.id === id)?.name ?? 'Not known'
  const set = (p: Record<string, any>) => go({ ...filters, ...p })
  const label = BY.find(b => b[0] === by)![1]
  const numbered = ['campaign', 'ad', 'form'].includes(by)
  const cells = (r: Omit<Row, 'id' | 'name' | 'source_id'>) => <><td className="td num text-right">{r.total}</td><td className="td num text-right">{r.booked}</td><td className="td num text-right font-semibold">{pct(r.booked, r.total)}</td><td className="td num text-right">{compact(r.value)}</td><td className="td num text-right">{r.lost}</td></>
  return (
    <Page title="Ad report" note="Which sources, campaigns and ads bring bookings." actions={<>
      <Select aria-label="Source" className="mt-0! w-auto!" value={filters.source ?? ''} onChange={e => set({ source: e.target.value })}><option value="">All sources</option>{lookups.sources.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
      <Select aria-label="Period" className="mt-0! w-auto!" value={period} onChange={e => set({ period: e.target.value })}>{PERIODS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></>}>
      <Head title="Ad report" />
      <ReportTabs value="ads" period={period} />
      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5"><Stat label="New leads" value={total.total} /><Stat label="Booked" value={`${total.booked}${total.total ? ` (${pct(total.booked, total.total)})` : ''}`} /><Stat label="Value of bookings" value={compact(total.value)} /><Stat label="Lost" value={total.lost} /><Stat label="Enquired again" value={again} /></div>
      <div className="mb-3"><Tabs label="Group by" value={by} onChange={v => set({ by: v })} items={BY} /></div>
      <Card flush>
        {rows.length ? <Table head={<><th className="th">{label}</th>{by !== 'source' && <th className="th">Source</th>}<th className="th text-right">Leads</th><th className="th text-right">Booked</th><th className="th text-right">Rate</th><th className="th text-right">Value</th><th className="th text-right">Lost</th></>}>
          {rows.map((r, i) => <tr key={i}><td className="td max-w-80 break-words">{by === 'source' ? (r.source_id ? <Link className="link" href={`/leads?source=${r.source_id}`}>{source(r.source_id)}</Link> : 'Not known')
            : r.id == null ? <span className="text-muted">Not recorded</span> : <span className="inline-flex items-center gap-1"><span>{r.name ?? `Number ${r.id}`}</span>{user.manage && numbered && /^\d{5,}$/.test(String(r.id)) && <button className="btn-icon size-8!" aria-label={`Give ${r.name ?? r.id} a name`} title="Give it a name" onClick={() => setNaming(r)}><Pencil size={15} /></button>}</span>}</td>
            {by !== 'source' && <td className="td whitespace-nowrap">{source(r.source_id)}</td>}{cells(r)}</tr>)}</Table> : <Empty title="No leads in this period" />}
        <p className="px-4 py-3 text-sm text-muted">Leads that arrived in this period. A lead counts for the enquiry that made it, even when the customer enquires again later. "Not recorded" are leads typed in by hand or without an ad.</p>
      </Card>
      {naming && <Rename kind={by} row={naming} onClose={() => setNaming(null)} />}
    </Page>
  )
}
