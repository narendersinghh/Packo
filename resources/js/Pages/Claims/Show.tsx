import { Head, Link, router, useForm } from '@inertiajs/react'
import { Camera } from 'lucide-react'
import { useState } from 'react'
import { date, money, telLink, today, useShared, when } from '../../lib'
import { CLAIM, ClaimFields, PhotoButton, PROBLEM, SOURCE } from '../../parts/claims'
import { Area, Badge, Card, Empty, Field, Input, Modal, Money, Note, Page, Table } from '../../ui'

const STEP: Record<string, string> = { checking: 'Check again', approved: 'Approve an amount', rejected: 'Reject', settled: 'Mark as paid' }

function Decide({ claim, to, onClose }: { claim: any; to: string; onClose: () => void }) {
  const f = useForm({ status: to, settled_paise: claim.claimed_paise || 0, decision_note: '', settled_on: today(), settled_how: '' })
  const save = () => {
    f.transform(d => ({ status: d.status, ...(to === 'approved' && { settled_paise: d.settled_paise, decision_note: d.decision_note }), ...(to === 'rejected' && { decision_note: d.decision_note }), ...(to === 'settled' && { settled_on: d.settled_on, settled_how: d.settled_how }) }))
    f.post(`/claims/${claim.id}/status`, { preserveScroll: true, onSuccess: onClose })
  }
  return (
    <Modal title={STEP[to]} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className={to === 'rejected' ? 'btn-bad' : 'btn-primary'} disabled={f.processing} onClick={save}>{STEP[to]}</button></>}>
      <div className="space-y-4">
        {to === 'approved' && <Field label="Amount you agree to pay (₹)" error={f.errors.settled_paise} hint={`Asked: ${money(claim.claimed_paise)}. It counts as a cost of this job.`}><Money data-focus value={f.data.settled_paise} onChange={v => f.setData('settled_paise', v)} /></Field>}
        {to !== 'settled' && <Field label={to === 'rejected' ? 'Reason' : 'Note, if any'} error={f.errors.decision_note} hint="The customer sees this on the tracking page."><Area maxLength={500} value={f.data.decision_note} onChange={e => f.setData('decision_note', e.target.value)} /></Field>}
        {to === 'settled' && <><Field label="Paid on" error={f.errors.settled_on}><Input type="date" max={today()} value={f.data.settled_on} onChange={e => f.setData('settled_on', e.target.value)} /></Field>
          <Field label="How it was paid" error={f.errors.settled_how} hint="For example UPI with its reference, or taken off invoice INV/26-27/0012."><Input maxLength={120} value={f.data.settled_how} onChange={e => f.setData('settled_how', e.target.value)} /></Field></>}
      </div>
    </Modal>
  )
}

function Edit({ claim, onClose }: { claim: any; onClose: () => void }) {
  const f = useForm({ items: claim.items, details: claim.details ?? '' })
  return <Modal wide title={`Change ${claim.number}`} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.put(`/claims/${claim.id}`, { preserveScroll: true, onSuccess: onClose })}>Save claim</button></>}><ClaimFields f={f} /></Modal>
}

export default function Show({ claim, lead, next }: { claim: any; lead: any; next: string[] }) {
  const { user } = useShared()
  const [to, setTo] = useState<string | null>(null)
  const [edit, setEdit] = useState(false)
  const [busy, setBusy] = useState(false)
  const open = ['new', 'checking'].includes(claim.status)
  const steps = next.filter(s => user.manage || (claim.status === 'new' && s === 'checking'))
  const act = (s: string) => (s === 'checking' || claim.status === 'settled' ? router.post(`/claims/${claim.id}/status`, { status: s }, { preserveScroll: true }) : setTo(s))
  return (
    <Page back={{ href: '/claims', label: 'Damage claims' }} title={`Claim ${claim.number}`} note={<><Link className="link" href={`/leads/${lead.id}`}>{lead.name}</Link>, <a className="link" href={telLink(lead.phone)}>{lead.phone}</a>, job <Link className="link" href={`/jobs/${claim.move_id}`}>{claim.move.number}</Link></>}
      actions={<>{open && <button className="btn" onClick={() => setEdit(true)}>Change</button>}{steps.map(s => <button key={s} className={claim.status !== 'settled' && (s === 'approved' || s === 'settled') ? 'btn-primary' : 'btn'} onClick={() => act(s)}>{s === 'checking' && claim.status === 'new' ? 'Start checking' : claim.status === 'settled' ? 'Not paid yet' : STEP[s]}</button>)}</>}>
      <Head title={`Claim ${claim.number}`} />
      {open && !user.manage && <Note className="mb-4">A manager decides the amount.</Note>}
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="min-w-0 space-y-4">
          <Card title="Items" flush><Table head={<><th className="th">Item</th><th className="th">Problem</th><th className="th text-right">Asked</th></>}>{claim.items.map((i: any, n: number) => <tr key={n}><td className="td">{i.name}{i.note && <span className="block text-sm text-muted">{i.note}</span>}</td><td className="td whitespace-nowrap">{PROBLEM[i.problem]}</td><td className="td num text-right">{i.paise ? money(i.paise) : 'Not said'}</td></tr>)}</Table>{claim.details && <p className="border-t border-line p-4 whitespace-pre-line">{claim.details}</p>}</Card>
          <Card title="Photos" actions={claim.status !== 'settled' && <PhotoButton busy={busy} onPick={photos => router.post(`/claims/${claim.id}/photos`, { photos }, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) })}><Camera size={16} aria-hidden /> </PhotoButton>}>
            {claim.photos.length ? <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4">{claim.photos.map((p: any, n: number) => <li key={p.id}><a href={`/job-photos/${p.id}`} target="_blank" rel="noopener"><img src={`/job-photos/${p.id}`} loading="lazy" alt={`Photo ${n + 1} from ${SOURCE[p.source].toLowerCase()}`} className="aspect-square w-full rounded-lg bg-soft object-cover" /></a><span className="text-sm text-muted">{SOURCE[p.source]}, {when(p.created_at)}</span></li>)}</ul> : <Empty title="No photos yet" />}</Card>
        </div>
        <Card title="Decision"><dl className="space-y-3">
          <div><dt className="text-sm text-muted">Status</dt><dd><Badge tone={CLAIM[claim.status][1]}>{CLAIM[claim.status][0]}</Badge></dd></div>
          <div><dt className="text-sm text-muted">Reported by</dt><dd>{claim.reported_by} ({SOURCE[claim.source].toLowerCase()}), {date(claim.created_at)}</dd></div>
          <div><dt className="text-sm text-muted">Asked</dt><dd className="num text-lg font-semibold">{money(claim.claimed_paise)}</dd></div>
          {claim.settled_paise > 0 && <div><dt className="text-sm text-muted">Agreed</dt><dd className="num text-lg font-semibold">{money(claim.settled_paise)}</dd></div>}
          {claim.decider && <div><dt className="text-sm text-muted">{claim.status === 'rejected' ? 'Rejected by' : 'Approved by'}</dt><dd>{claim.decider.name}, {date(claim.decided_at)}</dd></div>}
          {claim.decision_note && <div><dt className="text-sm text-muted">Note for the customer</dt><dd>{claim.decision_note}</dd></div>}
          {claim.settled_on && <div><dt className="text-sm text-muted">Paid</dt><dd>{date(claim.settled_on)}{claim.settled_how && `, ${claim.settled_how}`}</dd></div>}
        </dl></Card>
      </div>
      {to && <Decide claim={claim} to={to} onClose={() => setTo(null)} />}
      {edit && <Edit claim={claim} onClose={() => setEdit(false)} />}
    </Page>
  )
}
