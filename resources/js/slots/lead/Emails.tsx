import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { plain, useShared, when } from '../../lib'
import { Area, Badge, Card, Check, Empty, Field, Input, Note, Select, type Tone } from '../../ui'

export const tab: [string, string] = ['email', 'Email']

const TONE: Record<string, Tone> = { queued: 'info', sending: 'info', sent: 'good', failed: 'bad', dropped: 'plain' }
const LABEL: Record<string, string> = { queued: 'Waiting to go out', dropped: 'Not sent' }
const code = () => (crypto.randomUUID ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c => (+c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (+c / 4)))).toString(16)))

function Compose({ lead, d }: { lead: any; d: any }) {
  const f = useForm({ subject: '', body: '', attach: [] as string[], once: code() })
  const fill = (t: string) => t.replace(/\{([a-z_]+)\}/g, (all, k) => (k in d.values ? String(d.values[k]) : all))
  const template = (id: string) => { const t = d.templates.find((x: any) => x.id === +id); if (t) f.setData(v => ({ ...v, subject: fill(t.subject), body: fill(t.body) })) }
  const send = () => f.post(`/leads/${lead.id}/emails`, { preserveScroll: true, preserveState: true, onSuccess: page => { if (!(page.props as any).flash?.error) f.setData({ subject: '', body: '', attach: [], once: code() }) } })
  if (!d.to) return <Card title="Write an email"><p className="text-muted">This lead has no email address yet. Press Edit at the top to add one.</p></Card>
  return (
    <Card title="Write an email" actions={d.templates.length > 0 && <Select aria-label="Start from a template" className="mt-0! w-auto!" value="" onChange={e => template(e.target.value)}><option value="">Use a template</option>{d.templates.map((t: any) => <option key={t.id} value={t.id}>{t.name}</option>)}</Select>}>
      <form className="space-y-3" onSubmit={e => { e.preventDefault(); send() }}>
        <p className="break-words">To: <span className="font-medium">{d.to}</span></p>
        <Field label="Subject" error={f.errors.subject}><Input maxLength={200} value={f.data.subject} onChange={e => f.setData('subject', e.target.value)} /></Field>
        <Field label="Message" error={f.errors.body}><Area rows={9} value={f.data.body} onChange={e => f.setData('body', e.target.value)} /></Field>
        {d.files.length > 0 && <fieldset><legend className="text-sm font-medium">Attach as PDF</legend><div className="mt-1 grid gap-x-4 sm:grid-cols-2">{d.files.map(([k, l]: [string, string]) => <Check key={k} label={l} checked={f.data.attach.includes(k)} onChange={e => f.setData('attach', e.target.checked ? [...f.data.attach, k] : f.data.attach.filter(x => x !== k))} />)}</div></fieldset>}
        <div className="flex justify-end"><button className="btn-primary" disabled={f.processing || !f.data.subject.trim() || !f.data.body.trim()}>Send email</button></div>
      </form>
    </Card>
  )
}

export default function Emails({ record: lead, data: d }: { record: any; data: any }) {
  const { user } = useShared()
  const [open, setOpen] = useState<number | null>(null)
  return (
    <>
      {d.connected ? <Compose lead={lead} d={d} /> : <Note>Email is not connected. {user.admin ? <Link className="font-semibold underline" href="/connections">Connect your mailbox</Link> : 'Ask your admin to connect it.'}</Note>}
      <Card title="Sent emails" flush>{d.emails.length ? <ul className="divide-y divide-line">{d.emails.map((e: any) => (
        <li key={e.id} className="px-4 py-3">
          <div className="flex justify-between gap-3"><button className="min-w-0 text-left" aria-expanded={open === e.id} onClick={() => setOpen(open === e.id ? null : e.id)}><span className="link break-words">{e.subject}</span><span className="block text-sm break-words text-muted">{e.to}, {when(e.sent_at ?? e.created_at)}, {e.by ?? 'Packo'}</span></button><Badge tone={TONE[e.status]}>{LABEL[e.status] ?? plain(e.status)}</Badge></div>
          {e.error && <p className="mt-1 text-sm text-bad">{e.error}</p>}
          {open === e.id && <div className="mt-2 rounded-lg bg-soft p-3"><p className="break-words whitespace-pre-line">{e.body}</p>{e.files.length > 0 && <p className="mt-2 text-sm text-muted">With {e.files.join(', ')}</p>}</div>}
          {e.status === 'failed' && d.connected && <button className="btn mt-2" onClick={() => router.post(`/emails/${e.id}/again`, {}, { preserveScroll: true, preserveState: true })}>Send again</button>}
        </li>))}</ul> : <Empty title="No emails yet">Replies from the customer arrive in your normal mailbox, not here.</Empty>}</Card>
    </>
  )
}
