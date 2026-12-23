import { Head, Link, router, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { date, money, telLink, type Paged } from '../../lib'
import { Expiry, FormModal } from '../../parts/operations'
import { Badge, Card, Check, Confirm, Empty, Field, go, Input, Money, Page, Pager, SearchBox, Select, Table } from '../../ui'

function WorkerForm({ worker, roles, onClose }: { worker?: any; roles: Record<string, string>; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ name: worker?.name ?? '', role: worker?.role ?? 'packer', phone: worker?.phone ?? '', licence_number: worker?.licence_number ?? '', licence_expires_on: worker?.licence_expires_on ?? '', day_rate_paise: worker?.day_rate_paise ?? 0, notes: worker?.notes ?? '', active: worker?.active ?? true })
  const o = { preserveScroll: true, onSuccess: onClose }
  const text = (k: string, label: string, p: any = {}) => <Field label={label} error={f.errors[k]} hint={p.hint} className={p.wide ? 'sm:col-span-2' : undefined}><Input type={p.type} data-focus={p.focus} value={f.data[k]} onChange={e => f.setData(k, e.target.value)} /></Field>
  return (
    <FormModal title={worker ? worker.name : 'Add a person'} label={worker ? 'Save' : 'Add person'} onClose={onClose} busy={f.processing} onSave={() => (worker ? f.put(`/workers/${worker.id}`, o) : f.post('/workers', o))}>
      {text('name', 'Name', { focus: true })}
      <Field label="Work" error={f.errors.role}><Select value={f.data.role} onChange={e => f.setData('role', e.target.value)}>{Object.entries(roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
      {text('phone', 'Phone', { type: 'tel' })}
      <Field label="Rate for a day (₹)" error={f.errors.day_rate_paise} hint="Counts for jobs assigned from now on"><Money value={f.data.day_rate_paise} onChange={v => f.setData('day_rate_paise', v)} /></Field>
      {text('licence_number', 'Driving licence number', { hint: f.data.role === 'driver' ? undefined : 'Only if they also drive' })}{text('licence_expires_on', 'Licence valid until', { type: 'date' })}
      {text('notes', 'Notes', { wide: true })}
      {worker && <Check label="Works with us" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />}
    </FormModal>
  )
}

export default function Workers({ workers, filters, roles }: { workers: Paged<any>; filters: Record<string, any>; roles: Record<string, string> }) {
  const [form, setForm] = useState<any>(null)
  const [del, setDel] = useState<any>(null)
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Workers" note="Drivers, packers, loaders and supervisors. They do not sign in to Packo." actions={<button className="btn-primary" onClick={() => setForm({})}><Plus size={17} aria-hidden /> Add person</button>}>
      <Head title="Workers" />
      <div className="mb-3 flex flex-wrap items-center gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Name or phone" />
        <Select aria-label="Work" className="mt-0! w-auto!" value={filters.role ?? ''} onChange={e => set({ role: e.target.value })}><option value="">All work</option>{Object.entries(roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
        <Select aria-label="Which" className="mt-0! w-auto!" value={filters.show ?? ''} onChange={e => set({ show: e.target.value })}><option value="">Working with us</option><option value="licence">Licence ending</option><option value="off">Switched off</option></Select></div>
      <Card flush>{workers.data.length ? <Table head={<><th className="th">Name</th><th className="th">Phone</th><th className="th">Licence</th><th className="th text-right">Day rate</th><th className="th">Today</th><th className="th"><span className="sr-only">Actions</span></th></>}>
        {workers.data.map(w => <tr key={w.id}><td className="td"><span className="font-medium">{w.name}</span><span className="block text-sm text-muted">{roles[w.role]}</span></td><td className="td whitespace-nowrap">{w.phone && <a className="link num" href={telLink(w.phone)}>{w.phone}</a>}</td>
          <td className="td">{w.licence_number || w.licence_expires_on ? <>{w.licence_number} <Expiry on={w.licence_expires_on} /><span className="block text-sm whitespace-nowrap text-muted">{w.licence_expires_on && `until ${date(w.licence_expires_on)}`}</span></> : w.role === 'driver' && <span className="text-muted">Not filled in</span>}</td>
          <td className="td num text-right">{money(w.day_rate_paise)}</td><td className="td whitespace-nowrap">{w.job ? <Link className="link" href={`/jobs/${w.job.id}`}>{w.job.number}</Link> : w.active ? <Badge tone="good">Free</Badge> : <Badge>Off</Badge>}</td>
          <td className="td"><span className="flex justify-end gap-x-4 text-sm"><button className="link" onClick={() => setForm(w)}>Edit</button><button className="link text-bad!" onClick={() => setDel(w)}>Delete</button></span></td></tr>)}
      </Table> : <Empty title="Nobody here">Add the people who go on jobs, so you can assign them and see who is free.</Empty>}<Pager of={workers} filters={filters} /></Card>
      {form && <WorkerForm worker={form.id ? form : undefined} roles={roles} onClose={() => setForm(null)} />}
      {del && <Confirm title={`Delete ${del.name}?`} text="This only works for someone who was never on a job. Otherwise switch them off under Edit." action="Delete person" onClose={() => setDel(null)} onYes={() => router.delete(`/workers/${del.id}`, { preserveScroll: true, onFinish: () => setDel(null) })} />}
    </Page>
  )
}
