import { Head, Link, router, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { date, useShared, type Named, type Paged } from '../../lib'
import { Expiry, FileInput, FormModal, VehicleForm } from '../../parts/operations'
import { Badge, Card, Confirm, Empty, Field, go, Input, Modal, Note, Page, Pager, SearchBox, Select, Table } from '../../ui'

type Kinds = Record<string, string>

function PaperForm({ vehicle, kind, label, doc, onClose }: { vehicle: any; kind: string; label: string; doc?: any; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ number: doc?.number ?? '', expires_on: doc?.expires_on ?? '', file: null })
  return (
    <FormModal title={`${label} of ${vehicle.number}`} onClose={onClose} busy={f.processing} onSave={() => f.post(`/vehicles/${vehicle.id}/documents/${kind}`, { preserveScroll: true, onSuccess: onClose })}>
      <Field label="Valid until" error={f.errors.expires_on}><Input type="date" data-focus value={f.data.expires_on} onChange={e => f.setData('expires_on', e.target.value)} /></Field>
      <Field label="Number" error={f.errors.number}><Input maxLength={60} value={f.data.number} onChange={e => f.setData('number', e.target.value)} /></Field>
      <FileInput label="Photo or PDF" hint={doc?.mime ? 'Choose a file only to replace the saved one' : undefined} error={(f.errors as any).file ?? (f.errors as any).files} onPick={x => f.setData('file', x)} />
    </FormModal>
  )
}

function Papers({ vehicle, kinds, onClose }: { vehicle: any; kinds: Kinds; onClose: () => void }) {
  const [edit, setEdit] = useState<string | null>(null)
  const find = (k: string) => vehicle.documents.find((d: any) => d.kind === k)
  return <>
    <Modal title={`Papers of ${vehicle.number}`} onClose={onClose}><ul className="divide-y divide-line">{Object.entries(kinds).map(([k, l]) => { const d = find(k); return (
      <li key={k} className="flex flex-wrap items-center justify-between gap-2 py-2.5"><span><span className="font-medium">{l}</span> <Expiry on={d?.expires_on} /><span className="block text-sm text-muted">{d ? [d.number, d.expires_on ? `until ${date(d.expires_on)}` : 'no end date'].filter(Boolean).join(', ') : 'Not filled in'}</span></span>
        <span className="flex gap-3">{d?.mime && <a className="link" href={`/vehicles/${vehicle.id}/documents/${k}`} target="_blank" rel="noopener">Open</a>}<button className="link" onClick={() => setEdit(k)}>{d ? 'Change' : 'Fill in'}</button></span></li>) })}</ul></Modal>
    {edit && <PaperForm vehicle={vehicle} kind={edit} label={kinds[edit]} doc={find(edit)} onClose={() => setEdit(null)} />}
  </>
}

export default function Vehicles({ vehicles, filters, papers, vendors, reminder, kinds }: { vehicles: Paged<any>; filters: Record<string, any>; papers: number; vendors: Named[]; reminder: number | null; kinds: Kinds }) {
  const { lookups } = useShared()
  const [form, setForm] = useState<any>(null)
  const [open, setOpen] = useState<number | null>(null)
  const [del, setDel] = useState<any>(null)
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  const current = vehicles.data.find(v => v.id === open)
  /** The paper that runs out first says how the vehicle stands. */
  const first = (v: any) => v.documents.filter((d: any) => d.expires_on).sort((a: any, b: any) => a.expires_on.localeCompare(b.expires_on))[0]
  return (
    <Page title="Vehicles" actions={<button className="btn-primary" onClick={() => setForm({})}><Plus size={17} aria-hidden /> Add vehicle</button>}>
      <Head title="Vehicles" />
      {papers > 0 && filters.show !== 'papers' && <Note tone="warn" className="mb-3">{papers} {papers === 1 ? 'vehicle has' : 'vehicles have'} papers that expired or end within 30 days. <button className="font-semibold underline" onClick={() => set({ show: 'papers' })}>Show</button></Note>}
      <div className="mb-3 flex flex-wrap items-center gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Number, type or transporter" />
        <Select aria-label="Which" className="mt-0! w-auto!" value={filters.show ?? ''} onChange={e => set({ show: e.target.value })}><option value="">In use</option><option value="own">Our own</option><option value="hired">Hired</option><option value="papers">Papers ending</option><option value="off">Switched off</option></Select></div>
      <Card flush>{vehicles.data.length ? <Table head={<><th className="th">Vehicle</th><th className="th">Space and load</th><th className="th">Papers</th><th className="th">Today</th><th className="th"><span className="sr-only">Actions</span></th></>}>
        {vehicles.data.map(v => { const d = first(v); return <tr key={v.id}><td className="td"><span className="font-semibold whitespace-nowrap">{v.number}</span><span className="block text-sm text-muted">{v.type}{v.ownership === 'hired' && `, hired${v.vendor ? ` from ${v.vendor.name}` : ''}`}</span></td>
          <td className="td num whitespace-nowrap">{[v.capacity_cft && `${v.capacity_cft} CFT`, v.capacity_kg && `${v.capacity_kg} kg`].filter(Boolean).join(', ') || <span className="text-muted">Not filled in</span>}</td>
          <td className="td">{d ? <><Expiry on={d.expires_on} /><span className="block text-sm whitespace-nowrap text-muted">{kinds[d.kind]}, {date(d.expires_on)}</span></> : <span className="text-muted">Not filled in</span>}</td>
          <td className="td whitespace-nowrap">{v.job ? <Link className="link" href={`/jobs/${v.job.id}`}>{v.job.number}</Link> : v.active ? <Badge tone="good">Free</Badge> : <Badge>Off</Badge>}</td>
          <td className="td"><span className="flex justify-end gap-x-4 text-sm"><button className="link" onClick={() => setOpen(v.id)}>Papers</button><button className="link" onClick={() => setForm(v)}>Edit</button><button className="link text-bad!" onClick={() => setDel(v)}>Delete</button></span></td></tr> })}
      </Table> : <Empty title="No vehicles here">Add your own trucks and the ones you hire, with their size and papers.</Empty>}<Pager of={vehicles} filters={filters} /></Card>
      <label className="mt-3 flex flex-wrap items-center gap-2 text-sm text-muted">Reminders come 30 and 7 days before a paper or licence ends, as a task for <Select className="mt-0! w-auto!" value={reminder ?? ''} onChange={e => router.put('/vehicles/reminder', { user_id: +e.target.value }, { preserveScroll: true })}>{lookups.users.filter(u => u.active && u.role !== 'sales').map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></label>
      {form && <VehicleForm vehicle={form.id ? form : undefined} vendors={vendors} onClose={() => setForm(null)} />}
      {current && <Papers vehicle={current} kinds={kinds} onClose={() => setOpen(null)} />}
      {del && <Confirm title={`Delete ${del.number}?`} text="This only works for a vehicle that was never on a job. Otherwise switch it off under Edit." action="Delete vehicle" onClose={() => setDel(null)} onYes={() => router.delete(`/vehicles/${del.id}`, { preserveScroll: true, onFinish: () => setDel(null) })} />}
    </Page>
  )
}
