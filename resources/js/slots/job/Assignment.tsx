import { router } from '@inertiajs/react'
import { FileText, Phone, Plus, Trash2, TriangleAlert } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { cx, shortDate, telLink, useShared, xsrf } from '../../lib'
import { VehicleForm } from '../../parts/operations'
import { Badge, Card, Empty, Field, Input, Modal, Money, Note, Select } from '../../ui'

export const tab: [string, string] = ['plan', 'Plan and crew']
export const order = 5

interface Warning { key: string; text: string; strong: boolean; reason: string | null; by: string | null }
interface Row { vehicle_id: number | ''; from_date: string; to_date: string; driver_id: number | '' | null; driver_name: string | null; driver_phone: string | null; driver_days?: number | string | null; vendor_id?: number | '' | null; hire_paise?: number; hire_tax_paise?: number }
interface Member { worker_id: number | ''; from_date: string; to_date: string; days?: number | string | null }
interface Options {
  vehicles: Row[]; crew: Member[]; version: string; span: [string | null, string | null]; volume: number
  vehicleList: { id: number; number: string; type: string; ownership: string; capacity_cft: number | null; vendor_id?: number | null }[]
  workerList: { id: number; name: string; role: string; drives: boolean }[]; vendorList: { id: number; name: string }[]
  busy: Record<'vehicle' | 'worker', Record<number, [string, string][]>>
}

const count = (a: string, b: string) => (a && b && b >= a ? Math.round((Date.parse(b) - Date.parse(a)) / 864e5) + 1 : '')
const dates = (a: string, b: string) => (a === b ? shortDate(a) : `${shortDate(a)} to ${shortDate(b)}`)

const Warnings = ({ list }: { list: Warning[] }) => <ul className="space-y-1.5">{list.map(w => (
  <li key={w.key} className={cx('flex gap-2 rounded-lg px-3 py-2', w.reason ? 'bg-soft' : w.strong ? 'bg-bad-soft text-bad' : 'bg-warn-soft text-warn')}><TriangleAlert size={17} aria-hidden className="mt-0.5 shrink-0" /><span className="min-w-0">{w.text}{w.reason && <span className="block text-sm text-muted">Accepted by {w.by ?? 'a manager'}: {w.reason}</span>}</span></li>))}</ul>

function Editor({ job, onClose }: { job: any; onClose: () => void }) {
  const { user } = useShared()
  const [o, setO] = useState<Options | null>(null)
  const [vehicles, setVehicles] = useState<Row[]>([])
  const [crew, setCrew] = useState<Member[]>([])
  const [warnings, setWarnings] = useState<Warning[]>([])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [adding, setAdding] = useState(false)
  const [broken, setBroken] = useState(false)
  const latest = useRef(0)

  const load = (keep = false) => fetch(`/jobs/${job.id}/assignment`, { headers: { Accept: 'application/json' } }).then(r => (r.ok ? r.json() : Promise.reject())).then((d: Options) => { setO(d); if (!keep) { setVehicles(d.vehicles); setCrew(d.crew) } }).catch(() => setBroken(true))
  useEffect(() => { load() }, [])

  const rows = {
    vehicles: vehicles.map(v => {
      const hired = o?.vehicleList.find(x => x.id === v.vehicle_id)?.ownership === 'hired'
      return { ...v, driver_name: v.driver_id ? null : v.driver_name, driver_phone: v.driver_id ? null : v.driver_phone, ...(user.manage ? { vendor_id: hired ? v.vendor_id : null, hire_paise: hired ? v.hire_paise ?? 0 : 0, hire_tax_paise: hired ? v.hire_tax_paise ?? 0 : 0 } : {}) }
    }), crew,
  }
  const whole = vehicles.every(v => v.vehicle_id && v.from_date && v.to_date >= v.from_date) && crew.every(w => w.worker_id && w.from_date && w.to_date >= w.from_date)
  const check = () => {
    const turn = ++latest.current
    if (!o || !whole || !(vehicles.length || crew.length)) { setWarnings([]); return }
    fetch(`/jobs/${job.id}/assignment/check`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: JSON.stringify(rows) })
      .then(r => (r.ok ? r.json() : null)).then(d => { if (d && turn === latest.current) setWarnings(d.warnings) }).catch(() => {})
  }
  const signature = JSON.stringify([vehicles.map(v => [v.vehicle_id, v.driver_id, v.from_date, v.to_date]), crew.map(w => [w.worker_id, w.from_date, w.to_date])])
  useEffect(() => { const t = setTimeout(check, 300); return () => clearTimeout(t) }, [signature, !o])

  const open = warnings.filter(w => w.strong && !w.reason)
  const save = () => {
    setBusy(true); setErrors({})
    router.put(`/jobs/${job.id}/assignment`, { ...rows, version: o!.version, accept: open.map(w => w.key), reason } as any, {
      preserveScroll: true, onSuccess: page => { if (!(page.props as any).flash?.error) onClose() }, onError: e => { setErrors(e); if (e.warnings) check() }, onFinish: () => setBusy(false),
    })
  }
  if (!o) return <Modal wide title="Vehicle and crew" onClose={onClose}>{broken ? <Note tone="bad">This could not be loaded. Close it and try again.</Note> : <p className="text-muted">Loading</p>}</Modal>

  const span = { from_date: o.span[0] ?? '', to_date: o.span[1] ?? '' }
  const taken = (what: 'vehicle' | 'worker', id: number, r: { from_date: string; to_date: string }) => (o.busy[what][id] ?? []).some(([a, b]) => a <= (r.to_date || r.from_date) && b >= r.from_date)
  const setV = (n: number, p: Partial<Row>) => setVehicles(vehicles.map((v, i) => (i === n ? { ...v, ...p } : v)))
  const setW = (n: number, p: Partial<Member>) => setCrew(crew.map((w, i) => (i === n ? { ...w, ...p } : w)))
  const used = [...crew.map(w => w.worker_id), ...vehicles.map(v => v.driver_id)]
  const space = vehicles.reduce((a, v) => a + (o.vehicleList.find(x => x.id === v.vehicle_id)?.capacity_cft ?? 0), 0)
  const list = o.workerList.map(w => ({ ...w, label: `${w.name}, ${w.role}` }))
  const other = Object.entries(errors).filter(([k]) => !['reason', 'warnings'].includes(k))
  const day = (label: string, value: string, set: (v: string) => void, min?: string) => <Field label={label}><Input type="date" min={min} value={value} onChange={e => set(e.target.value)} /></Field>

  return (
    <Modal wide title="Vehicle and crew" onClose={onClose} footer={<>{open.length > 0 && !reason.trim() && <span className="mr-auto self-center text-sm text-bad">{open.length === 1 ? '1 warning' : `${open.length} warnings`} at the end of this list</span>}<button className="btn" onClick={onClose}>Cancel</button><button className={open.length ? 'btn-bad' : 'btn-primary'} disabled={busy || !whole || (open.length > 0 && (!user.manage || !reason.trim()))} onClick={save}>{open.length ? 'Save anyway' : 'Save'}</button></>}>
      <div className="space-y-5">
        {other.length > 0 && <Note tone="bad">{other[0][1]}</Note>}
        {!o.span[0] && <Note tone="warn">This job has no dates yet. Save them under Plan first, so they fill in here by themselves.</Note>}
        <section aria-label="Vehicles">
          <div className="mb-2 flex flex-wrap items-center justify-between gap-2"><h3 className="font-semibold">Vehicles {o.volume > 0 && <span className="text-sm font-normal text-muted">Survey {o.volume} CFT{space > 0 && `, chosen ${space} CFT`}</span>}</h3>
            <span className="flex flex-wrap gap-2">{user.manage && <button className="btn" onClick={() => setAdding(true)}>New vehicle</button>}<button className="btn" onClick={() => setVehicles([...vehicles, { vehicle_id: '', driver_id: '', driver_name: '', driver_phone: '', ...span }])}><Plus size={16} aria-hidden /> Add vehicle</button></span></div>
          {!vehicles.length && <p className="text-muted">No vehicle chosen.</p>}
          <ul className="space-y-3">{vehicles.map((v, n) => { const chosen = o.vehicleList.find(x => x.id === v.vehicle_id); return (
            <li key={n} className="grid grid-cols-2 gap-3 rounded-lg border border-line p-3 sm:grid-cols-4">
              <Field label="Vehicle" className="col-span-2" error={errors[`vehicles.${n}.vehicle_id`]}><Select value={v.vehicle_id} onChange={e => { const x = o.vehicleList.find(y => y.id === +e.target.value); setV(n, { vehicle_id: +e.target.value || '', vendor_id: x?.vendor_id ?? '' }) }}><option value="">Choose</option>{o.vehicleList.filter(x => x.id === v.vehicle_id || !vehicles.some(y => y.vehicle_id === x.id)).map(x => <option key={x.id} value={x.id}>{[x.number, x.type, x.capacity_cft && `${x.capacity_cft} CFT`, x.ownership === 'hired' && 'hired'].filter(Boolean).join(', ')}{taken('vehicle', x.id, v) ? ' (busy)' : ''}</option>)}</Select></Field>
              {day('From', v.from_date, d => setV(n, { from_date: d, driver_days: '', ...(v.to_date < d ? { to_date: d } : {}) }))}{day('To', v.to_date, d => setV(n, { to_date: d, driver_days: '' }), v.from_date)}
              <Field label="Driver" className="col-span-2" error={errors[`vehicles.${n}.driver_id`]}><Select value={v.driver_id ?? ''} onChange={e => setV(n, { driver_id: +e.target.value || '', driver_days: '' })}><option value="">Not in the list</option>{list.filter(w => w.drives && (w.id === v.driver_id || !used.includes(w.id))).map(w => <option key={w.id} value={w.id}>{w.name}{taken('worker', w.id, v) ? ' (busy)' : ''}</option>)}</Select></Field>
              {v.driver_id ? (user.manage ? <Field label="Paid days"><Input inputMode="decimal" placeholder={String(count(v.from_date, v.to_date))} value={v.driver_days ?? ''} onChange={e => setV(n, { driver_days: e.target.value })} /></Field> : <span />)
                : <><Field label="Driver name"><Input maxLength={80} value={v.driver_name ?? ''} onChange={e => setV(n, { driver_name: e.target.value })} /></Field><Field label="Driver phone"><Input type="tel" maxLength={20} value={v.driver_phone ?? ''} onChange={e => setV(n, { driver_phone: e.target.value })} /></Field></>}
              {user.manage && chosen?.ownership === 'hired' && <><Field label="Hired from" className="col-span-2" error={errors[`vehicles.${n}.vendor_id`]}><Select value={v.vendor_id ?? ''} onChange={e => setV(n, { vendor_id: +e.target.value || '' })}><option value="">Choose</option>{o.vendorList.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></Field>
                <Field label="Hire (₹)" error={errors[`vehicles.${n}.hire_paise`]}><Money value={v.hire_paise ?? 0} onChange={p => setV(n, { hire_paise: p })} /></Field><Field label="GST in it (₹)" error={errors[`vehicles.${n}.hire_tax_paise`]}><Money value={v.hire_tax_paise ?? 0} onChange={p => setV(n, { hire_tax_paise: p })} /></Field></>}
              <button className="btn col-span-2 justify-self-start sm:col-span-4" onClick={() => setVehicles(vehicles.filter((_, i) => i !== n))}><Trash2 size={16} aria-hidden /> Take off</button>
            </li>) })}</ul>
        </section>
        <section aria-label="Crew">
          <div className="mb-2 flex flex-wrap items-center justify-between gap-2"><h3 className="font-semibold">Crew</h3><button className="btn" onClick={() => setCrew([...crew, { worker_id: '', ...span, days: '' }])}><Plus size={16} aria-hidden /> Add person</button></div>
          {!crew.length && <p className="text-muted">Nobody chosen.</p>}
          <ul className="space-y-3">{crew.map((w, n) => (
            <li key={n} className="grid grid-cols-2 items-end gap-3 border-b border-line pb-3 sm:grid-cols-[2fr_1fr_1fr_5rem_auto]">
              <Field label="Person" className="max-sm:col-span-2" error={errors[`crew.${n}.worker_id`]}><Select value={w.worker_id} onChange={e => setW(n, { worker_id: +e.target.value || '' })}><option value="">Choose</option>{list.filter(x => x.id === w.worker_id || !used.includes(x.id)).map(x => <option key={x.id} value={x.id}>{x.label}{taken('worker', x.id, w) ? ' (busy)' : ''}</option>)}</Select></Field>
              {day('From', w.from_date, d => setW(n, { from_date: d, days: '', ...(w.to_date < d ? { to_date: d } : {}) }))}{day('To', w.to_date, d => setW(n, { to_date: d, days: '' }), w.from_date)}
              {user.manage ? <Field label="Paid days"><Input inputMode="decimal" placeholder={String(count(w.from_date, w.to_date))} value={w.days ?? ''} onChange={e => setW(n, { days: e.target.value })} /></Field> : <span className="max-sm:hidden" />}
              <button className="btn-icon justify-self-end" aria-label={`Take off person ${n + 1}`} onClick={() => setCrew(crew.filter((_, i) => i !== n))}><Trash2 size={17} /></button>
            </li>))}</ul>
          {!o.workerList.length && <p className="mt-2 text-sm text-muted">{user.manage ? 'Add your people on the Workers page first.' : 'A manager has to add workers first.'}</p>}
        </section>
        {o.span[0] && (vehicles.length > 0 || crew.length > 0) && <button className="btn" onClick={() => { setVehicles(vehicles.map(v => ({ ...v, ...span, driver_days: '' }))); setCrew(crew.map(w => ({ ...w, ...span, days: '' }))) }}>Use the job's dates for everyone ({dates(o.span[0], o.span[1]!)})</button>}
        <div aria-live="polite" className="space-y-3">{warnings.length > 0 && <Warnings list={warnings} />}
          {open.length > 0 && (user.manage ? <Field label="Why is this all right?" error={errors.reason} hint="Your name and this reason stay with the job."><Input maxLength={300} value={reason} onChange={e => setReason(e.target.value)} /></Field> : <Note tone="warn">Choose something else, or ask a manager to assign this one.</Note>)}</div>
      </div>
      {adding && <VehicleForm hired vendors={o.vendorList} onClose={() => setAdding(false)} onSaved={() => load(true)} />}
    </Modal>
  )
}

export default function Assignment({ record: job, data }: { record: any; data: { vehicles: any[]; crew: any[]; warnings: Warning[] } }) {
  const { user } = useShared()
  const [edit, setEdit] = useState(false)
  const none = !data.vehicles.length && !data.crew.length
  const phone = (n?: string | null) => n && <a className="link inline-flex items-center gap-1" href={telLink(n)}><Phone size={14} aria-hidden />{n}</a>
  return (
    <Card title="Vehicle and crew" actions={<div className="flex flex-wrap gap-2"><a className="btn" href={`/jobs/${job.id}/loading-slip/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> Loading slip</a><button className={none ? 'btn-primary' : 'btn'} onClick={() => setEdit(true)}>{none ? 'Assign' : 'Change'}</button></div>}>
      {data.warnings.length > 0 && <div className="mb-3"><Warnings list={data.warnings} /></div>}
      {none ? <Empty title="Nobody assigned yet">Choose the vehicle, the driver and the crew. Packo warns you when they are already on another job.</Empty> : <div className="space-y-3">
        <ul className="divide-y divide-line">{data.vehicles.map(v => <li key={v.id} className="flex flex-wrap items-start justify-between gap-2 py-2"><span><span className="font-semibold">{v.number}</span> <span className="text-muted">{v.type}</span> {v.ownership === 'hired' && <Badge>Hired</Badge>}<span className="block text-sm">{v.driver_name || 'No driver'} {phone(v.driver_phone)}</span></span>
          <span className="text-right text-sm text-muted">{dates(v.from_date, v.to_date)}{user.manage && v.hire_paise > 0 && <a className="link block" href={`/job-vehicles/${v.id}/hire-slip/pdf`} target="_blank" rel="noopener">Hire slip</a>}</span></li>)}</ul>
        {data.crew.length > 0 && <ul className="flex flex-wrap gap-2">{data.crew.map(w => <li key={w.worker_id} className="rounded-lg bg-soft px-3 py-1.5"><span className="font-medium">{w.name}</span> <span className="text-sm text-muted">{w.role}, {dates(w.from_date, w.to_date)}</span></li>)}</ul>}
      </div>}
      {edit && <Editor job={job} onClose={() => setEdit(false)} />}
    </Card>
  )
}
