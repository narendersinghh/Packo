import { Head, Link, router } from '@inertiajs/react'
import { Check, Copy, RotateCcw, Send } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { cx, when, xsrf } from '../lib'
import { AiProblem } from '../parts/ai'
import { Area, Card, Field, Input, Note, Page } from '../ui'

interface Action { id: number; type: string; label: string; lead: string | null; lead_id: number; data: { text?: string; subject?: string; when?: string; stage?: string }; status: 'waiting' | 'done' | 'dismissed' }
interface Message { id: number; role: 'user' | 'assistant'; body: string; actions: Action[] }

async function post(url: string, data: object) {
  try {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: JSON.stringify(data) })
    const body = await r.json().catch(() => ({}))
    return { ok: r.ok, body, error: r.ok ? '' : r.status === 429 ? 'That was many questions in a short time. Wait a minute.' : r.status === 419 ? 'The page was open for too long. Reload it and try again.' : r.status === 422 ? (body.message as string) : 'Something went wrong. Try again.' }
  } catch {
    return { ok: false, body: {} as any, error: 'There is no connection to the server. Check your internet and try again.' }
  }
}

/** Bold words and links to Packo's own records. Everything else is shown as plain text, so an answer can never lead to another site. */
function Text({ text }: { text: string }) {
  const parts: ReactNode[] = []
  const pattern = /\*\*([^*\n]+)\*\*|\[([^\]\n]+)\]\((\/(?:leads|quotations|jobs|invoices)\/\d+)\)/g
  let at = 0
  for (const m of text.matchAll(pattern)) {
    parts.push(text.slice(at, m.index))
    parts.push(m[1] ? <strong key={m.index}>{m[1]}</strong> : <Link key={m.index} className="link" href={m[3]}>{m[2]}</Link>)
    at = m.index + m[0].length
  }
  return <p className="break-words whitespace-pre-line">{parts}{text.slice(at)}</p>
}

function Proposal({ a }: { a: Action }) {
  const [d, setD] = useState(a.data)
  const [status, setStatus] = useState(a.status)
  const [busy, setBusy] = useState(false)
  const [said, setSaid] = useState<{ ok: boolean; text: string } | null>(null)
  const [copied, setCopied] = useState(false)
  const run = async () => {
    setBusy(true)
    const r = await post(`/assistant/actions/${a.id}`, { ...(d.text != null && { text: d.text }), ...(d.subject != null && { subject: d.subject }) })
    setBusy(false)
    setSaid({ ok: r.ok, text: r.ok ? r.body.message : r.error })
    if (r.ok) setStatus('done')
  }
  const letter = a.type === 'whatsapp' || a.type === 'email'
  return (
    <div className="mt-3 rounded-lg border border-line p-3">
      <p className="mb-2 font-semibold">{a.label}: <Link className="link" href={`/leads/${a.lead_id}`}>{a.lead ?? 'lead'}</Link></p>
      {status === 'waiting' ? <div className="space-y-3">
        {d.subject != null && <Field label="Subject"><Input value={d.subject} onChange={e => setD({ ...d, subject: e.target.value })} /></Field>}
        {d.text != null && <Field label={letter ? 'Message' : a.type === 'task' ? 'Task' : 'Note'}><Area rows={letter ? 5 : 2} value={d.text} onChange={e => setD({ ...d, text: e.target.value })} /></Field>}
        {d.when && <p>{when(d.when.replace(' ', 'T') + (/[+Z]/.test(d.when) ? '' : '+05:30'))}</p>}{d.stage && <p>New stage: {d.stage}</p>}
        <div className="flex flex-wrap gap-2"><button className="btn-primary" disabled={busy || d.text === ''} onClick={run}>{busy ? 'Working...' : a.label}</button>
          {letter && <button className="btn" onClick={() => navigator.clipboard.writeText(d.text ?? '').then(() => setCopied(true))}><Copy size={16} aria-hidden /> {copied ? 'Copied' : 'Copy'}</button>}
          <button className="btn" disabled={busy} onClick={() => { setStatus('dismissed'); post(`/assistant/actions/${a.id}/dismiss`, {}) }}>No, thanks</button></div>
      </div> : <><p className={cx('break-words whitespace-pre-line', status === 'dismissed' && 'text-muted line-through')}>{d.text ?? d.stage ?? d.when}</p>{status === 'done' && !said && <p className="mt-1 flex items-center gap-1 text-sm text-good"><Check size={16} aria-hidden /> Done</p>}</>}
      {said && <p role="status" className={cx('mt-2 text-sm', said.ok ? 'text-good' : 'text-bad')}>{said.text}</p>}
    </div>
  )
}

const EXAMPLES = ['Which of my leads need a follow-up today?', 'How much do customers still owe us?', 'Which jobs load in the next 7 days?', 'Write a WhatsApp message to my newest lead asking for the move date']

export default function Assistant({ messages: first, problem }: { messages: Message[]; problem: string | null }) {
  const [messages, setMessages] = useState(first)
  const [text, setText] = useState('')
  const [asked, setAsked] = useState<string | null>(null)
  const [error, setError] = useState('')
  const end = useRef<HTMLDivElement>(null)
  useEffect(() => { if (messages.length || asked) end.current?.scrollIntoView({ block: 'end' }) }, [messages.length, asked])
  const ask = async (q: string) => {
    if (!q.trim() || asked) return
    setAsked(q); setText(''); setError('')
    const r = await post('/assistant', { question: q })
    setAsked(null)
    if (r.ok) setMessages(m => [...m, { id: -r.body.id, role: 'user', body: q, actions: [] }, r.body])
    else { setText(q); setError(r.error) }
  }
  const bubble = (key: number, q: string) => <div key={key} className="ml-auto w-fit max-w-[85%] rounded-xl bg-brand-soft px-4 py-2.5 break-words whitespace-pre-line">{q}</div>
  return (
    <Page title="Assistant" note="Ask about your leads, quotations, jobs and payments. It sees only what you can see." actions={messages.length > 0 && <button className="btn" disabled={!!asked} onClick={() => router.delete('/assistant', { onSuccess: () => setMessages([]) })}><RotateCcw size={16} aria-hidden /> Start again</button>}>
      <Head title="Assistant" />
      <div className="mx-auto max-w-3xl">
        <AiProblem text={problem} className="mb-4" />
        <div className="space-y-4" aria-live="polite">
          {!messages.length && !asked && !problem && <Card title="For example"><div className="grid gap-2">{EXAMPLES.map(x => <button key={x} className="btn justify-start! text-left whitespace-normal!" onClick={() => ask(x)}>{x}</button>)}</div></Card>}
          {messages.map(m => m.role === 'user' ? bubble(m.id, m.body) : <div key={m.id} className="card px-4 py-3"><Text text={m.body} />{m.actions.map(a => <Proposal key={a.id} a={a} />)}</div>)}
          {asked && <>{bubble(0, asked)}<p role="status" className="text-muted">Looking it up...</p></>}
        </div>
        {error && <Note tone="bad" className="mt-4">{error}</Note>}
        <div ref={end} />
        {!problem && <form className="sticky bottom-0 mt-4 flex items-end gap-2 bg-page py-3" onSubmit={e => { e.preventDefault(); ask(text) }}>
          <Area aria-label="Your question" placeholder="Write a question" rows={2} maxLength={4000} className="mt-0!" value={text} disabled={!!asked} onChange={e => setText(e.target.value)} onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) { e.preventDefault(); ask(text) } }} />
          <button className="btn-primary" disabled={!text.trim() || !!asked}><Send size={16} aria-hidden /> Ask</button>
        </form>}
        <p className="mt-1 text-sm text-muted">AI can make mistakes. Open the record before you act on an answer.</p>
      </div>
    </Page>
  )
}
