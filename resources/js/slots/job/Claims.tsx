import { Link, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { date, money } from '../../lib'
import { CLAIM, ClaimFields, emptyItem, SOURCE } from '../../parts/claims'
import { Badge, Card, Empty, Modal } from '../../ui'

export const tab: [string, string] = ['delivery', 'Delivery']
export const order = 70

function NewClaim({ id, onClose }: { id: number; onClose: () => void }) {
  const f = useForm({ items: [emptyItem()], details: '' })
  return <Modal wide title="New damage claim" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(`/jobs/${id}/claims`)}>Save claim</button></>}><ClaimFields f={f} /></Modal>
}

export default function Claims({ record, data }: { record: any; data: { claims: any[] } }) {
  const [open, setOpen] = useState(false)
  return (
    <Card title="Damage claims" flush actions={<button className="btn" onClick={() => setOpen(true)}><Plus size={16} aria-hidden /> New claim</button>}>
      {data.claims.length ? <ul className="divide-y divide-line">{data.claims.map(c => <li key={c.id}><Link href={`/claims/${c.id}`} className="flex flex-wrap items-start justify-between gap-2 px-4 py-2.5 hover:bg-soft"><span className="min-w-0"><span className="link">{c.number}</span> <Badge tone={CLAIM[c.status][1]}>{CLAIM[c.status][0]}</Badge><span className="block text-sm text-muted">{SOURCE[c.source]}, {date(c.created_at)}: {c.items.map((i: any) => i.name).join(', ')}</span></span>
        <span className="num text-right">{c.settled_paise ? <><strong>{money(c.settled_paise)}</strong> agreed</> : c.claimed_paise ? `${money(c.claimed_paise)} asked` : ''}</span></Link></li>)}</ul> : <Empty title="No damage or shortage reported" />}
      {open && <NewClaim id={record.id} onClose={() => setOpen(false)} />}
    </Card>
  )
}
