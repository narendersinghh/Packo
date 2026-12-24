import { Link, router, useForm } from '@inertiajs/react'
import { cx, date, plain, useShared, when } from '../lib'
import { Area, Card, Field, Note } from '../ui'

/** Says why AI cannot be used, with a way to fix it for the admin. */
export function AiProblem({ text, className }: { text: string | null; className?: string }) {
  const { user } = useShared()
  if (!text) return null
  return <Note tone="warn" className={className}>{text}{user.admin && <> <Link className="font-semibold underline" href="/connections">Open Connections</Link></>}</Note>
}
export function NeedsWhatsApp({ connected }: { connected: boolean }) {
  const { user } = useShared()
  return connected ? null : <Note tone="warn" className="mb-4">WhatsApp is not connected yet, so nothing runs in real chats. {user.admin && <Link className="font-semibold underline" href="/connections">Open Connections</Link>}</Note>
}

export function AiPages({ at }: { at: string }) {
  return <nav aria-label="AI pages" className="mb-4 flex max-w-full gap-1 overflow-x-auto rounded-lg bg-soft p-1 sm:w-fit">{[['/ai', 'WhatsApp agent'], ['/ai/log', 'Agent log'], ['/ai/usage', 'Usage and cost']].map(([href, label]) =>
    <Link key={href} href={href} aria-current={at === href ? 'page' : undefined} className={cx('flex min-h-9 items-center rounded-md px-3 text-sm font-semibold whitespace-nowrap', at === href ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}>{label}</Link>)}</nav>
}

export const savedText = (saved: Record<string, any> | null) => Object.entries(saved ?? {}).map(([k, v]) => `${plain(k)}: ${v === true ? 'yes' : v === false ? 'no' : k === 'move_date' ? date(v) : v}`).join(', ')

export interface Suggested { id: number; who: string; lead_id: number | null; message: string; reply: string; saved: Record<string, any> | null; open: boolean; created_at: string }
/** One suggested WhatsApp answer: read it, change it, then send it or put it aside. Under an open chat it is small, as the customer's message is already on the screen. */
export function SuggestedCard({ turn, title, small }: { turn: Suggested; title?: string; small?: boolean }) {
  const f = useForm({ body: turn.reply })
  const o = { preserveScroll: true }
  const rest = <>
      {turn.saved && <p className="mt-2 text-sm text-muted">Saved on the lead: {savedText(turn.saved)}</p>}
      {!turn.open && <Note tone="warn" className="mt-3">More than 24 hours have passed since the customer wrote, so WhatsApp does not allow this reply.</Note>}
      <div className="mt-3 flex flex-wrap gap-2"><button className="btn-primary" disabled={f.processing || !turn.open || !f.data.body.trim()} onClick={() => f.post(`/replies/${turn.id}/send`, o)}>Send on WhatsApp</button>
        <button className="btn" disabled={f.processing} onClick={() => router.post(`/replies/${turn.id}/dismiss`, {}, o)}>Do not send</button></div>
  </>
  const field = <Field label="Suggested reply" error={f.errors.body}><Area rows={small ? 3 : 4} value={f.data.body} maxLength={3000} onChange={e => f.setData('body', e.target.value)} /></Field>
  if (small) return <div>{field}{rest}</div>
  return (
    <Card title={title ?? (turn.lead_id ? <Link className="link" href={`/leads/${turn.lead_id}`}>{turn.who}</Link> : turn.who)} actions={<span className="text-sm text-muted">{when(turn.created_at)}</span>}>
      <p className="text-sm text-muted">Customer wrote</p>
      <p className="mb-3 break-words whitespace-pre-line">{turn.message}</p>
      {field}
      {rest}
    </Card>
  )
}
