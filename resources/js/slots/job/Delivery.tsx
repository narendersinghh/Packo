import { router, useForm } from '@inertiajs/react'
import { Camera, FileText, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { inputTime, plain, today, useShared, when } from '../../lib'
import { PhotoButton, SOURCE } from '../../parts/claims'
import { Area, Card, Confirm, Empty, Field, Input, Modal, Note, Select } from '../../ui'

export const tab: [string, string] = ['delivery', 'Delivery']
export const order = 60

function Paper({ id, relations, onClose }: { id: number; relations: Record<string, string>; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ receiver_name: '', relation: 'self', signed_at: inputTime(new Date()), place: '', remarks: '', paper: null })
  const text = (k: string) => ({ value: f.data[k], onChange: (e: any) => f.setData(k, e.target.value) })
  return (
    <Modal title="Delivery signed on paper" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(`/jobs/${id}/proof`, { preserveScroll: true, onSuccess: onClose })}>Save delivery proof</button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Note tone="warn" className="sm:col-span-2">This marks the job as delivered and cannot be changed later.</Note>
        <Field label="Receiver's full name" error={f.errors.receiver_name}><Input data-focus {...text('receiver_name')} /></Field>
        <Field label="Who is it?"><Select {...text('relation')}>{Object.entries(relations).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="Signed on" error={f.errors.signed_at}><Input type="datetime-local" max={`${today()}T23:59`} {...text('signed_at')} /></Field>
        <Field label="Place" error={f.errors.place}><Input {...text('place')} /></Field>
        <Field label="Damaged or missing items" className="sm:col-span-2" error={f.errors.remarks}><Area {...text('remarks')} /></Field>
        <Field label="Photo of the signed paper" className="sm:col-span-2" error={f.errors.paper}><Input type="file" accept="image/jpeg,image/png,image/webp" onChange={e => f.setData('paper', e.target.files?.[0] ?? null)} /></Field>
      </div>
    </Modal>
  )
}

export default function Delivery({ record, data }: { record: any; data: any }) {
  const { user } = useShared()
  const [paper, setPaper] = useState(false)
  const [all, setAll] = useState(false)
  const [gone, setGone] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [stage, setStage] = useState('packing')
  const { proof, photos } = data
  return (
    <Card title="Delivery proof and photos" actions={proof ? <a className="btn" href={`/delivery-proofs/${proof.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a> : record.status !== 'cancelled' && <button className="btn" onClick={() => setPaper(true)}>Signed on paper</button>}>
      {proof ? <Note tone={proof.remarks || proof.missing ? 'warn' : 'good'}><p className="font-semibold">Received by {proof.receiver_name} ({proof.relation.toLowerCase()}), {when(proof.signed_at)}</p>
        {(proof.place || proof.taken_by || proof.paper) && <p>{[proof.place, proof.paper ? 'signed on paper' : proof.taken_by && `taken by ${proof.taken_by}`].filter(Boolean).join(', ')}</p>}
        {proof.packages > 0 && <p>{proof.packages - proof.missing} of {proof.packages} packages ticked as delivered</p>}{proof.remarks && <p className="mt-1 whitespace-pre-line">{proof.remarks}</p>}</Note>
        : <p className="text-muted">The receiver signs on the crew page. The proof is locked after signing.</p>}
      <div className="mt-4 flex flex-wrap items-center gap-2"><Select aria-label="What the photos show" className="mt-0! w-auto!" value={stage} onChange={e => setStage(e.target.value)}><option value="packing">Packing</option><option value="loading">Loading</option><option value="transit">On the way</option>{!proof && <option value="delivery">Delivery</option>}</Select>
        <PhotoButton busy={busy} onPick={files => router.post(`/jobs/${record.id}/photos`, { stage, photos: files }, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) })}><Camera size={16} aria-hidden /> </PhotoButton></div>
      {photos.length ? <ul className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">{(all ? photos : photos.slice(0, 8)).map((p: any) => <li key={p.id}><a href={`/job-photos/${p.id}`} target="_blank" rel="noopener"><img src={`/job-photos/${p.id}`} loading="lazy" alt={`${plain(p.stage)} photo from ${SOURCE[p.source].toLowerCase()}`} className="aspect-square w-full rounded-lg bg-soft object-cover" /></a>
        <span className="flex items-start justify-between gap-1 text-sm text-muted"><span>{plain(p.stage)}, {when(p.created_at)}</span>{!p.delivery_proof_id && (user.manage || p.source === 'staff') && <button className="btn-icon size-8!" aria-label="Remove photo" onClick={() => setGone(p.id)}><Trash2 size={15} /></button>}</span></li>)}</ul> : <Empty title="No photos yet" />}
      {!all && photos.length > 8 && <button className="btn mt-3" onClick={() => setAll(true)}>Show all {photos.length} photos</button>}
      {paper && <Paper id={record.id} relations={data.relations} onClose={() => setPaper(false)} />}
      {gone && <Confirm title="Remove this photo?" text="It cannot be brought back." action="Remove photo" onClose={() => setGone(null)} onYes={() => router.delete(`/job-photos/${gone}`, { preserveScroll: true, onFinish: () => setGone(null) })} />}
    </Card>
  )
}
