import { Head, Link, router, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { NeedsWhatsApp } from '../../parts/ai'
import { Badge, Card, Check, Empty, Field, Input, Modal, Page } from '../../ui'

interface Row { id: number; name: string; starts: string; keywords: string[] | null; active: boolean; runs_count: number; running: number; to_person: number; unanswered: number; steps: number; problems: number }

export default function Bots({ bots, whatsapp }: { bots: Row[]; whatsapp: boolean }) {
  const [open, setOpen] = useState(false)
  const f = useForm({ name: '', example: true })
  return (
    <Page title="Bot flows" note="Fixed questions that WhatsApp customers answer by themselves. No AI is used." actions={<button className="btn-primary" onClick={() => setOpen(true)}><Plus size={16} aria-hidden /> New flow</button>}>
      <Head title="Bot flows" />
      <NeedsWhatsApp connected={whatsapp} />
      {bots.length ? <div className="grid gap-4 md:grid-cols-2">{bots.map(b => <Card key={b.id} title={<Link className="link" href={`/bots/${b.id}`}>{b.name}</Link>} actions={<Badge tone={b.active ? 'good' : 'plain'}>{b.active ? 'On' : 'Off'}</Badge>}>
        <p>{b.starts === 'new_chat' ? 'Starts when a new customer writes' : `Starts with the words: ${b.keywords?.join(', ') || 'none yet'}`}</p>
        <p className="text-sm text-muted">{b.steps} steps. Used {b.runs_count.toLocaleString('en-IN')} times: {b.running} running now, {b.to_person} given to a person, {b.unanswered} not answered.</p>
        {b.problems > 0 && <p className="mt-1 text-sm text-bad">{b.problems} {b.problems === 1 ? 'thing' : 'things'} to correct before it can be switched on</p>}
        <div className="mt-3 flex flex-wrap gap-2"><Link className="btn" href={`/bots/${b.id}`}>Edit</Link><button className="btn" disabled={!b.active && b.problems > 0} onClick={() => router.post(`/bots/${b.id}/active`, { active: !b.active }, { preserveScroll: true })}>{b.active ? 'Switch off' : 'Switch on'}</button></div>
      </Card>)}</div> : <Card><Empty title="No flows yet">A flow greets the customer, asks for the cities, date and home size, saves the answers on the lead and then calls a person.</Empty></Card>}
      {open && <Modal title="New flow" onClose={() => setOpen(false)} footer={<><button className="btn" onClick={() => setOpen(false)}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post('/bots')}>Create flow</button></>}>
        <form className="space-y-3" onSubmit={e => { e.preventDefault(); f.post('/bots') }}><Field label="Name" error={f.errors.name}><Input data-focus value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field>
          <Check label="Start from the ready-made questions for a house move" checked={f.data.example} onChange={e => f.setData('example', e.target.checked)} /></form>
      </Modal>}
    </Page>
  )
}
