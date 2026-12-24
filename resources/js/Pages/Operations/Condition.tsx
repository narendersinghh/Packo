import { Head, router, useForm } from '@inertiajs/react'
import { Camera, FileText, X } from 'lucide-react'
import { useState } from 'react'
import { cx, useShared, when } from '../../lib'
import { firstError } from '../../parts/operations'
import { useUnsaved } from '../../parts/unsaved'
import { ConditionDetails } from '../../slots/job/VehicleCondition'
import { Area, Badge, Card, Confirm, Field, Input, Note, Page, Select, Tabs } from '../../ui'

type Stage = 'pickup' | 'delivery'
type Names = Record<string, string>

function Photos({ report, stage, locked }: { report: any; stage: Stage; locked: boolean }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string>()
  const list = report.photos.filter((p: any) => p.stage === stage)
  const add = (files: FileList | null) => {
    if (!files?.length) return
    setBusy(true); setError(undefined)
    router.post(`/condition/${report.id}/${stage}/photos`, { files: [...files] } as any, { preserveScroll: true, onError: e => setError(firstError(e)), onFinish: () => setBusy(false) })
  }
  return (
    <Card title={`Photos (${list.length})`} actions={!locked && <label className={cx('btn cursor-pointer focus-within:outline-2 focus-within:outline-brand', busy && 'opacity-55')}><Camera size={16} aria-hidden /> {busy ? 'Adding' : 'Add photos'}<input type="file" className="sr-only" accept="image/*" multiple disabled={busy} onChange={e => { add(e.target.files); e.target.value = '' }} /></label>}>
      {error && <Note tone="bad" className="mb-3">{error}</Note>}
      {list.length ? <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3">{list.map((p: any, n: number) => <li key={p.id} className="relative"><a href={`/condition-photos/${p.id}`} target="_blank" rel="noopener"><img loading="lazy" src={`/condition-photos/${p.id}`} alt={`Photo ${n + 1} at ${stage}`} className="aspect-4/3 w-full rounded-lg border border-line object-cover" /></a>{!locked && <button className="btn-icon absolute top-1 right-1 bg-surface!" aria-label={`Remove photo ${n + 1}`} onClick={() => router.delete(`/condition-photos/${p.id}`, { preserveScroll: true })}><X size={17} /></button>}</li>)}</ul>
        : <p className="text-muted">Take all four sides, the roof, the meter, and a close picture of every mark.</p>}
    </Card>
  )
}

function StageForm({ report, stage, checklist, states, fuel, locked, worse }: { report: any; stage: Stage; checklist: Names; states: Names; fuel: Names; locked: boolean; worse: string[] }) {
  const saved = report[stage]
  const before = stage === 'delivery' ? report.pickup : null
  const f = useForm<Record<string, any>>({ checks: Object.fromEntries(Object.keys(checklist).map(k => [k, saved?.checks[k] ?? before?.checks[k] ?? ''])), odometer: saved?.odometer ?? '', fuel: saved?.fuel ?? '', damage: saved?.damage ?? '', person: saved?.person ?? '' })
  useUnsaved(f.isDirty, 'Leave without saving this checklist?')
  const open = Object.values(f.data.checks).filter(v => !v).length
  const set = (k: string, v: string) => f.setData('checks', { ...f.data.checks, [k]: v })
  return (
    <form className="space-y-4" onSubmit={e => { e.preventDefault(); f.put(`/condition/${report.id}/${stage}`, { preserveScroll: true, onSuccess: () => f.setDefaults() }) }}>
      {f.hasErrors && <Note tone="bad">{firstError(f.errors)}</Note>}
      {locked && <Note>The delivery part is filled in, so only a manager can change the pickup part.</Note>}
      {before && !saved && <Note>The answers from pickup are filled in. Change what is different now.</Note>}
      <Card><div className="grid gap-3 sm:grid-cols-3">
        <Field label="Odometer (km)" error={f.errors.odometer} hint={before && `${before.odometer} km at pickup`}><Input inputMode="numeric" disabled={locked} value={f.data.odometer} onChange={e => f.setData('odometer', e.target.value.replace(/\D/g, ''))} /></Field>
        <Field label="Fuel" error={f.errors.fuel} hint={before && `${fuel[before.fuel]} at pickup`}><Select disabled={locked} value={f.data.fuel} onChange={e => f.setData('fuel', e.target.value)}><option value="">Choose</option>{Object.entries(fuel).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="Checked together with" error={f.errors.person} hint="Customer or the person there for them"><Input disabled={locked} maxLength={120} value={f.data.person} onChange={e => f.setData('person', e.target.value)} /></Field></div></Card>
      <Card title="Checklist" flush actions={!locked && open > 0 && <button type="button" className="btn" onClick={() => f.setData('checks', Object.fromEntries(Object.entries(f.data.checks).map(([k, v]) => [k, v || 'ok'])))}>Mark the other {open} as good</button>}>
        <ul className="grid sm:grid-cols-2">{Object.entries(checklist).map(([k, l]) => { const v = f.data.checks[k]; return (
          <li key={k} className="flex items-center justify-between gap-3 border-t border-line px-4 py-2"><label htmlFor={`${stage}-${k}`}>{l}{before && before.checks[k] !== 'ok' && <span className="block text-sm text-muted">{states[before.checks[k]]} at pickup</span>}{stage === 'delivery' && worse.includes(k) && <> <Badge tone="bad">New</Badge></>}</label>
            <Select id={`${stage}-${k}`} disabled={locked} className={cx('mt-0! w-32! shrink-0', v && !['ok', 'na'].includes(v) && 'border-bad! text-bad')} value={v} onChange={e => set(k, e.target.value)}><option value="">Choose</option>{Object.entries(states).map(([s, n]) => <option key={s} value={s}>{n}</option>)}</Select></li>) })}</ul></Card>
      <Card title="Damage notes"><Area aria-label="Damage notes" className="mt-0!" disabled={locked} maxLength={3000} placeholder="Where each scratch or dent is, and how big" value={f.data.damage} onChange={e => f.setData('damage', e.target.value)} /></Card>
      {!locked && <div className="flex justify-end"><button className="btn-primary" disabled={f.processing}>Save {stage} condition</button></div>}
    </form>
  )
}

export default function Condition({ report: r, job, customer, checklist, states, fuel, worse, locked }: { report: any; job: any; customer: string; checklist: Names; states: Names; fuel: Names; worse: string[]; locked: boolean }) {
  const { user } = useShared()
  const [stage, setStage] = useState<Stage>(r.pickup_at && !['booked', 'packing'].includes(job.status) ? 'delivery' : 'pickup')
  const [open, setOpen] = useState<'edit' | 'delete' | null>(null)
  return (
    <Page back={{ href: `/jobs/${job.id}`, label: `Job ${job.number}` }} title={`${r.model} ${r.reg_number ?? ''}`} note={[r.kind === 'car' ? 'Car' : 'Bike', r.colour, customer].filter(Boolean).join(', ')} actions={<>
      {(user.manage || !r.pickup_at) && <button className="btn" onClick={() => setOpen('delete')}>Delete</button>}{!locked && <button className="btn" onClick={() => setOpen('edit')}>Edit details</button>}<a className="btn" href={`/condition/${r.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a></>}>
      <Head title="Condition report" />
      {worse.length > 0 && <Note tone="bad" className="mb-4">New at delivery: {worse.map(k => checklist[k]).join(', ')}.</Note>}
      <div className="mb-4 flex flex-wrap items-center gap-3"><Tabs label="Part" value={stage} onChange={v => setStage(v as Stage)} items={[['pickup', 'At pickup'], ['delivery', 'At delivery']]} /><span className="text-sm text-muted">{r[`${stage}_at`] ? `Filled in ${when(r[`${stage}_at`])}` : 'Not filled in yet'}</span></div>
      {(['pickup', 'delivery'] as Stage[]).map(part => <div key={part} hidden={part !== stage}>{part === 'delivery' && !r.pickup_at ? <Note tone="warn">Fill in the pickup part first.</Note>
        // Hidden, not removed, so a half-filled checklist is not lost by looking at the other part.
        : <div className="grid items-start gap-4 lg:grid-cols-[1fr_22rem]"><StageForm key={`${r[`${part}_at`] ?? JSON.stringify(r.pickup)}`} report={r} stage={part} checklist={checklist} states={states} fuel={fuel} locked={part === 'pickup' && locked} worse={worse} /><Photos report={r} stage={part} locked={part === 'pickup' && locked} /></div>}</div>)}
      {open === 'edit' && <ConditionDetails url={`/condition/${r.id}`} method="put" report={r} onClose={() => setOpen(null)} />}
      {open === 'delete' && <Confirm title="Delete this report?" text="The checklist and all its photos are removed for good." action="Delete report" onClose={() => setOpen(null)} onYes={() => router.delete(`/condition/${r.id}`)} />}
    </Page>
  )
}
