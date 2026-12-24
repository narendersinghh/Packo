import { Head, Link, router } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { cx, inputTime, minutes, when, type Paged } from '../../lib'
import { cost, NO_PRICE, STATES, STATUS, total, type Campaign } from '../../parts/campaigns'
import { fillText, type Template } from '../../parts/Chat'
import { Badge, Card, Confirm, Empty, Field, go, Input, Modal, Note, Page, Pager, Select, Table } from '../../ui'

interface Person { id: number; phone: string | null; lead: { id: number; number: number; name: string } | null; chat_id: number | null; state: string; reason: string | null; at: string | null }
const opt = { preserveScroll: true, preserveState: true }

export default function Show({ campaign: c, message, sample, recipients, reasons, answered, filters }: { campaign: Campaign; message: Template; sample: { name: string; text: string } | null; recipients: Paged<Person>; reasons: { reason: string; n: number }[]; answered: number; filters: { show: string | null } }) {
  const [open, setOpen] = useState<'send' | 'plan' | 'stop' | 'delete' | null>(null)
  const [at, setAt] = useState(inputTime(new Date(Date.now() + 36e5)))
  const [error, setError] = useState('')
  const s = c.states, people = total(s), waiting = s.waiting ?? 0
  const post = (path: string, data: Record<string, any> = {}) => router.post(`/campaigns/${c.id}/${path}`, data, { ...opt, onSuccess: () => setOpen(null), onError: e => setError(Object.values(e)[0]) })
  const going = ['running', 'scheduled'].includes(c.status) || !!(s.queued ?? 0)
  // Fresh numbers while it is sending, but only when someone is looking.
  useEffect(() => { if (!going) return; const t = setInterval(() => { if (!document.hidden) router.reload({ only: ['campaign', 'recipients', 'answered'] }) }, 15000); return () => clearInterval(t) }, [going])
  const start = (label: string) => <><button className="btn" disabled={!waiting} onClick={() => { setError(''); setOpen('plan') }}>Plan for later</button><button className="btn-primary" disabled={!waiting} onClick={() => { setError(''); setOpen('send') }}>{label}</button></>
  const stat = (label: string, value: React.ReactNode, show?: string) => <div className="card p-3 sm:p-4"><p className="text-sm text-muted">{label}</p><p className={cx('num mt-0.5', value === NO_PRICE ? 'text-muted' : 'text-xl font-bold')}>{show ? <button className="hover:underline" onClick={() => go({ show })}>{value}</button> : value}</p></div>
  return (
    <Page back={{ href: '/campaigns', label: 'Campaigns' }} title={c.name} note={<span className="flex flex-wrap items-center gap-2"><Badge tone={STATUS[c.status][1]}>{STATUS[c.status][0]}</Badge>{c.status === 'scheduled' ? `Starts ${when(c.scheduled_at)}` : c.started_at ? `Started ${when(c.started_at)}` : 'Nothing is sent yet'}{c.by && `, by ${c.by}`}</span>}
      actions={<>
        {c.status === 'draft' && <><button className="btn" onClick={() => setOpen('delete')}>Delete</button><Link className="btn" href={`/campaigns/${c.id}/edit`}>Change</Link>{start('Send now')}</>}
        {['running', 'scheduled'].includes(c.status) && <><button className="btn" onClick={() => setOpen('stop')}>End campaign</button><button className="btn-primary" onClick={() => post('pause')}>Pause</button></>}
        {c.status === 'paused' && <><button className="btn" onClick={() => setOpen('stop')}>End campaign</button>{start('Continue')}</>}
        {!!s.failed && c.status !== 'draft' && <button className="btn" onClick={() => post('retry')}>Try failed ones again</button>}
      </>}>
      <Head title={c.name} />
      {c.note && <Note tone="bad" className="mb-4">Packo paused this campaign: {c.note}</Note>}
      {error && !open && <Note tone="bad" className="mb-4">{error}</Note>}
      <div className={cx('mb-4 grid grid-cols-2 gap-3', c.started_at ? 'sm:grid-cols-3 xl:grid-cols-6' : 'sm:grid-cols-4')}>
        {stat('Get the message', people)}{c.started_at ? <>{stat('Delivered', (s.delivered ?? 0) + (s.read ?? 0))}{stat('Read', s.read ?? 0, 'read')}{stat('Answered', answered, 'answered')}{stat('Failed', s.failed ?? 0, 'failed')}{stat('Cost so far', cost(c.cost.actual))}</>
          : <>{stat('Left out', s.left_out ?? 0, 'left_out')}{stat('Estimated cost', cost(c.cost.estimate))}{stat('Time needed', people ? (people <= c.per_minute ? 'About a minute' : `About ${minutes(Math.ceil(people / c.per_minute) * 60)}`) : 'None')}</>}
      </div>
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <Card title="People" flush actions={<Select aria-label="Show" className="mt-0! w-auto!" value={filters.show ?? ''} onChange={e => go({ show: e.target.value })}><option value="">Everyone</option>{Object.entries(STATES).map(([k, [l]]) => <option key={k} value={k}>{l}{s[k] ? ` (${s[k]})` : ''}</option>)}{c.started_at && <option value="answered">Answered</option>}</Select>}>
          {recipients.data.length ? <Table head={<><th className="th">Lead</th><th className="th">Status</th><th className="th"><span className="sr-only">Actions</span></th></>}>{recipients.data.map(r => (
            <tr key={r.id}><td className="td">{r.lead ? <Link className="font-medium hover:underline" href={`/leads/${r.lead.id}`}>{r.lead.name}</Link> : 'Deleted lead'}<span className="num block text-sm text-muted">{r.phone ? `+${r.phone}` : 'No usable number'}</span></td>
              <td className="td"><Badge tone={STATES[r.state][1]}>{STATES[r.state][0]}</Badge>{r.reason && <span className="mt-0.5 block text-sm text-muted">{r.reason}</span>}{r.at && !r.reason && <span className="mt-0.5 block text-sm text-muted">{when(r.at)}</span>}</td>
              <td className="td text-right">{r.chat_id ? <Link className="btn" href={`/inbox/${r.chat_id}`}>Chat</Link> : ['draft', 'scheduled', 'paused'].includes(c.status) && (r.state === 'waiting' ? <button className="btn" onClick={() => post(`recipients/${r.id}`)}>Leave out</button> : r.reason === 'Left out by hand' && <button className="btn" onClick={() => post(`recipients/${r.id}`)}>Put back</button>)}</td></tr>))}</Table> : <Empty title="Nobody here" />}
          <Pager of={recipients} filters={filters} />
        </Card>
        <aside className="space-y-4">
          <Card title="Message"><p className="text-sm text-muted">{c.template}, {c.per_minute} a minute</p><div className="mt-2 rounded-xl bg-accent-soft px-3 py-2"><p className="break-words whitespace-pre-line">{sample?.text ?? fillText(message)}</p></div>{sample && <p className="mt-2 text-sm text-muted">This is what {sample.name} gets.</p>}</Card>
          {reasons.length > 0 && <Card title="Why people are left out"><ul className="space-y-2">{reasons.map(r => <li key={r.reason} className="flex justify-between gap-3"><span>{r.reason}</span><span className="num font-semibold">{r.n}</span></li>)}</ul></Card>}
          {c.started_at && c.cost.estimate != null && <Card><p className="text-sm text-muted">Estimated cost was {cost(c.cost.estimate)}. The cost so far counts only messages that Meta reports as charged, at the prices you entered, before tax.</p></Card>}
        </aside>
      </div>
      {open === 'send' && <Confirm bad={false} title={`Send to ${waiting} people?`} text={<>{error && <Note tone="bad" className="mb-3">{error}</Note>}<p>Packo sends about {c.per_minute} messages a minute. You can pause at any time, but messages that have left cannot be taken back.</p></>} action="Send now" onClose={() => setOpen(null)} onYes={() => post('start')} />}
      {open === 'plan' && <Modal title="Plan for later" onClose={() => setOpen(null)} footer={<><button className="btn" onClick={() => setOpen(null)}>Cancel</button><button className="btn-primary" onClick={() => post('start', { at })}>Plan campaign</button></>}><Field label="Start sending at" hint="Indian time. Choose an hour when people do not mind a message." error={error}><Input type="datetime-local" value={at} onChange={e => setAt(e.target.value)} /></Field></Modal>}
      {open === 'stop' && <Confirm title="End this campaign?" text={`${waiting} people who are still waiting will not get the message.`} action="End campaign" onClose={() => setOpen(null)} onYes={() => post('stop')} />}
      {open === 'delete' && <Confirm title="Delete this draft?" text="Nothing has been sent." action="Delete draft" onClose={() => setOpen(null)} onYes={() => router.delete(`/campaigns/${c.id}`)} />}
    </Page>
  )
}
