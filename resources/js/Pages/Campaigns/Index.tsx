import { Head, Link, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { date, useShared, when, type Paged } from '../../lib'
import { cost, Sections, STATUS, total, type Campaign } from '../../parts/campaigns'
import { Badge, Card, Empty, Field, Input, Modal, Note, Page, Pager, Table } from '../../ui'

type Prices = Partial<Record<'marketing' | 'utility' | 'service', number>>

/** Prices are kept in paise for 1,000 messages and shown in rupees for one. */
function PriceForm({ prices, onClose }: { prices: Prices; onClose: () => void }) {
  const show = (v?: number) => (v == null ? '' : String(v / 100000))
  const f = useForm({ marketing: show(prices.marketing), utility: show(prices.utility), service: show(prices.service) })
  const field = (k: 'marketing' | 'utility' | 'service', label: string, hint: string) => <Field label={label} hint={hint} error={f.errors[k]}><Input inputMode="decimal" value={f.data[k]} onChange={e => f.setData(k, e.target.value.replace(/[^\d.]/g, ''))} /></Field>
  return (
    <Modal title="Prices for one message" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post('/campaigns/prices', { preserveScroll: true, onSuccess: onClose })}>Save prices</button></>}>
      <div className="space-y-4"><p className="text-muted">Copy the rates for India from Meta's price list. Packo uses them to work out what campaigns cost. Meta's bill is the one that counts.</p>
        {field('marketing', 'Offer, in rupees', 'Meta calls this group marketing.')}{field('utility', 'Service update, in rupees', 'Meta calls this group utility.')}{field('service', 'Free text reply, in rupees', 'Meta calls this group service. Leave empty if Meta does not charge you for it.')}</div>
    </Modal>
  )
}

export default function Campaigns({ campaigns, prices, connected }: { campaigns: Paged<Campaign>; prices: Prices; connected: boolean }) {
  const { user } = useShared()
  const [open, setOpen] = useState(false)
  return (
    <Page title="Campaigns" note="Send one approved WhatsApp template to many leads" actions={<>{user.admin && <button className="btn" onClick={() => setOpen(true)}>Prices</button>}<Link className="btn-primary" href="/campaigns/new"><Plus size={17} aria-hidden /> New campaign</Link></>}>
      <Head title="Campaigns" />
      <Sections at="campaigns" />
      {!connected && <Note tone="warn" className="mb-4">WhatsApp is not connected yet, so nothing can be sent. {user.admin ? <Link className="font-semibold underline" href="/connections">Connect it now</Link> : 'Ask an admin to connect it.'}</Note>}
      <Card flush>{campaigns.data.length ? <><Table head={<><th className="th">Campaign</th><th className="th">Status</th><th className="th text-right">People</th><th className="th text-right">Delivered</th><th className="th text-right">Read</th><th className="th text-right">Failed</th><th className="th text-right">Cost</th></>}>
        {campaigns.data.map(c => { const s = c.states, started = !!c.started_at; return (
          <tr key={c.id}><td className="td"><Link href={`/campaigns/${c.id}`} className="font-medium hover:underline">{c.name}</Link><span className="block text-sm text-muted">{c.template}, {c.status === 'scheduled' ? when(c.scheduled_at) : date(c.started_at ?? c.created_at)}</span></td>
            <td className="td"><Badge tone={STATUS[c.status][1]}>{STATUS[c.status][0]}</Badge></td><td className="td num text-right">{total(s)}</td><td className="td num text-right">{(s.delivered ?? 0) + (s.read ?? 0)}</td><td className="td num text-right">{s.read ?? 0}</td><td className="td num text-right">{s.failed ?? 0}</td>
            <td className="td num text-right whitespace-nowrap">{started ? cost(c.cost.actual) : <span className="text-muted">about {cost(c.cost.estimate)}</span>}</td></tr>) })}</Table><Pager of={campaigns} filters={{}} /></>
        : <Empty title="No campaigns yet">Get your approved templates first, then choose the leads who should get one.</Empty>}</Card>
      {open && <PriceForm prices={prices} onClose={() => setOpen(false)} />}
    </Page>
  )
}
