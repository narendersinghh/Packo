import { Head, router, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { plain, useShared } from '../lib'
import { Badge, Card, Check, Confirm, Field, Input, Modal, Note, Page, Select, Table } from '../ui'

const ROLES: [string, string][] = [['admin', 'Everything, including team, settings and logs'], ['manager', 'All leads, jobs and money. No team or settings'], ['sales', 'Only their own leads and the work on them']]

function PersonForm({ person, onClose }: { person?: any; onClose: () => void }) {
  const f = useForm({ name: person?.name ?? '', email: person?.email ?? '', phone: person?.phone ?? '', role: person?.role ?? 'sales', in_rotation: person?.in_rotation ?? true, ...(person ? { active: person.active } : {}) } as Record<string, any>)
  const o = { preserveScroll: true, onSuccess: onClose }
  const save = () => (person ? f.put(`/team/${person.id}`, o) : f.post('/team', o))
  return (
    <Modal title={person ? person.name : 'Add a person'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={save}>{person ? 'Save' : 'Add person'}</button></>}>
      <form className="space-y-3" onSubmit={e => { e.preventDefault(); save() }}><Field label="Name" error={f.errors.name}><Input data-focus value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field><Field label="Work email" error={f.errors.email}><Input type="email" value={f.data.email} onChange={e => f.setData('email', e.target.value)} /></Field><Field label="Phone" error={f.errors.phone}><Input type="tel" value={f.data.phone} onChange={e => f.setData('phone', e.target.value)} /></Field>
        <Field label="Role" error={f.errors.role} hint={ROLES.find(r => r[0] === f.data.role)?.[1]}><Select value={f.data.role} onChange={e => f.setData('role', e.target.value)}>{ROLES.map(([r]) => <option key={r} value={r}>{plain(r)}</option>)}</Select></Field>
        <Check label="Gets new leads in turn" checked={f.data.in_rotation} onChange={e => f.setData('in_rotation', e.target.checked)} />
        {person && !person.active && <Check label="Account is on" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />}<button type="submit" hidden /></form>
    </Modal>
  )
}

export default function Team({ people }: { people: any[] }) {
  const { user } = useShared()
  const [form, setForm] = useState<any>(null)
  const [off, setOff] = useState<any>(null)
  const [to, setTo] = useState<number[]>([])
  const [reset, setReset] = useState<any>(null)
  return (
    <Page title="Team" actions={<button className="btn-primary" onClick={() => setForm({})}><Plus size={17} aria-hidden /> Add person</button>}>
      <Head title="Team" />
      <Card flush><Table head={<><th className="th">Person</th><th className="th">Role</th><th className="th text-right">Open leads</th><th className="th">New leads</th><th className="th">Two-step login</th><th className="th"><span className="sr-only">Actions</span></th></>}>
        {people.map(p => <tr key={p.id} className={p.active ? '' : 'text-muted'}><td className="td"><span className="font-medium">{p.name}</span> {!p.active && <Badge>Switched off</Badge>}<span className="block text-sm text-muted">{p.email}</span></td><td className="td">{plain(p.role)}</td><td className="td num text-right">{p.open_leads}</td><td className="td">{p.in_rotation ? (p.available ? 'In turn' : 'Away') : 'Not in turn'}</td><td className="td">{p.two_factor ? <Badge tone="good">On</Badge> : <Badge tone={p.role === 'sales' ? 'plain' : 'warn'}>Off</Badge>}</td>
          <td className="td"><span className="flex flex-wrap justify-end gap-x-4 gap-y-1 text-sm"><button className="link" onClick={() => setForm(p)}>Edit</button>{p.active && <button className="link" onClick={() => router.post(`/team/${p.id}/link`, {}, { preserveScroll: true })}>Password link</button>}{p.two_factor && p.id !== user.id && <button className="link" onClick={() => setReset(p)}>Clear two-step</button>}{p.active && p.id !== user.id && <button className="link text-bad!" onClick={() => { setTo([]); setOff(p) }}>Switch off</button>}</span></td></tr>)}
      </Table></Card>
      {form && <PersonForm person={form.id ? form : undefined} onClose={() => setForm(null)} />}
      {reset && <Confirm title={`Clear two-step login for ${reset.name}?`} text="Do this only if they lost their phone and you are sure it is them asking. They can then sign in with just the password until they set it up again." action="Clear it" onClose={() => setReset(null)} onYes={() => router.post(`/team/${reset.id}/reset-two-factor`, {}, { preserveScroll: true, onSuccess: () => setReset(null) })} />}
      {off && <Modal title={`Switch off ${off.name}`} onClose={() => setOff(null)} footer={<><button className="btn" onClick={() => setOff(null)}>Cancel</button><button className="btn-bad" disabled={!to.length} onClick={() => router.post(`/team/${off.id}/deactivate`, { to }, { preserveScroll: true, onSuccess: () => setOff(null) })}>Hand over and switch off</button></>}>
        <p>{off.name} is signed out at once. Their {off.open_leads} open leads are shared equally between the people you tick.</p>
        <div className="mt-3">{people.filter(p => p.active && p.id !== off.id).map(p => <Check key={p.id} label={p.name} checked={to.includes(p.id)} onChange={e => setTo(e.target.checked ? [...to, p.id] : to.filter(x => x !== p.id))} />)}</div>
        {people.filter(p => p.active && p.id !== off.id).length === 0 && <Note tone="warn">Add another person first.</Note>}
      </Modal>}
    </Page>
  )
}
