import { router } from '@inertiajs/react'
import { AlertTriangle, Check, CheckCheck, Clock, FileText, MapPin, MessageSquareText, Paperclip, Send, Trash2, X } from 'lucide-react'
import { Fragment, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { cx, date, time, today, inputTime, useShared, when, xsrf } from '../lib'
import type { Suggested } from './ai'
import { Area, Confirm, Field, Input, Modal, Note, Select } from '../ui'

export interface Message {
  id: number; direction: 'in' | 'out'; sender: string; type: string; body: string | null; template: string | null; status: string; error: string | null; created_at: string; by: string | null
  media: { url: string; mime: string; name: string | null } | null; media_note: string | null; buttons: string[] | null; reaction: string | null; removed: boolean; edited: boolean; location: [number, number] | null; unsure: boolean
}
export interface Chat {
  id: number; phone: string | null; name: string; mode: 'person' | 'bot' | 'ai'; ai_ready: boolean; suggested: Suggested | null; unread: number; last_in_at: string | null; opted_out_at: string | null; marketing_stopped_at: string | null; assignee_id: number | null
  lead: { id: number; number: number; name: string; open: boolean } | null; blocked: string | null; messages: Message[]; more: boolean
}
export interface Reply { id: number; title: string; body: string }
export interface Slot { key: string; name: string; part: string; label: string; example: string | null }
export interface Template {
  id: number; name: string; alias: string | null; language: string; category: string; status: string; reason: string | null; text: string; buttons: string[]; slots: Slot[]
  map: Record<string, { field?: string | null; fallback?: string | null }>; problem: string | null; header: string | null; header_name: string | null; values?: Record<string, string>
}

const opt = { preserveScroll: true, preserveState: true }

/** Asks the server for one small number every few seconds, and loads the page data again only when it has changed. Stops while the tab is hidden. */
export function usePulse(pulse: number, only: string[]) {
  const last = useRef(pulse)
  last.current = pulse
  useEffect(() => {
    let timer: ReturnType<typeof setInterval> | undefined, over = false
    const ask = async () => {
      try {
        const r = await fetch('/inbox/pulse', { headers: { Accept: 'application/json' } })
        if (r.status === 401 || r.status === 403) { over = true; clearInterval(timer); return }
        if (r.ok && !over && (await r.json()).pulse !== last.current) router.reload({ only })
      } catch { /* No connection now; the next try may work. */ }
    }
    const turn = () => { clearInterval(timer); if (!document.hidden && !over) { ask(); timer = setInterval(ask, 6000) } }
    turn()
    document.addEventListener('visibilitychange', turn)
    return () => { over = true; clearInterval(timer); document.removeEventListener('visibilitychange', turn) }
  }, [])
}

/** The template with its variables filled in. Empty ones show their name. */
export const fillText = (t: Pick<Template, 'text' | 'slots'>, values: Record<string, string> = {}) => t.text.replace(/\{\{(\w+)\}\}/g, (all, key) => values[key] || (t.slots.find(s => s.key === key)?.label ? `[${t.slots.find(s => s.key === key)!.label}]` : all))

const LINK = /(https?:\/\/[^\s<]+[^\s<.,)!?])/
const Linked = ({ text }: { text: string }) => <>{text.split(LINK).map((x, i) => (i % 2 ? <a key={i} href={x} target="_blank" rel="noopener noreferrer" className="underline break-all">{x}</a> : <Fragment key={i}>{x}</Fragment>))}</>

const TICKS: Record<string, [string, ReactNode]> = {
  queued: ['Waiting to be sent', <Clock size={14} />], sending: ['Being sent', <Clock size={14} />], sent: ['Sent', <Check size={15} />], delivered: ['Delivered', <CheckCheck size={15} />],
  read: ['Read', <CheckCheck size={15} className="text-info" />], failed: ['Not sent', <AlertTriangle size={14} className="text-bad" />],
}
const SENDER: Record<string, string> = { bot: 'Bot', ai: 'AI', campaign: 'Campaign', automation: 'Automation', system: 'Packo' }

function Bubble({ m }: { m: Message }) {
  const out = m.direction === 'out'
  const [ask, setAsk] = useState(false)
  const again = () => { setAsk(false); router.post(`/inbox/messages/${m.id}/again`, {}, { ...opt, onError: e => alert(Object.values(e)[0]) }) }
  const kind = m.media?.mime.split('/')[0]
  return (
    <li className={cx('flex flex-col', out ? 'items-end' : 'items-start')}>
      <div className={cx('max-w-[85%] min-w-0 rounded-xl px-3 py-2 sm:max-w-[70%]', out ? 'bg-accent-soft' : 'border border-line bg-surface')}>
        {m.removed ? <p className="text-muted italic">The customer deleted this message.</p> : <>
          {m.media && (kind === 'image' ? <a href={m.media.url} target="_blank" rel="noopener"><img src={m.media.url} alt={m.media.name ?? 'Photo'} loading="lazy" className="mb-1 max-h-72 rounded-lg" /></a>
            : kind === 'audio' ? <audio controls preload="none" src={m.media.url} className="mb-1 w-64 max-w-full" aria-label="Voice message" />
              : kind === 'video' ? <video controls preload="metadata" src={m.media.url} className="mb-1 max-h-72 rounded-lg" aria-label="Video" />
                : <a href={m.media.url} className="link flex items-center gap-2 py-1"><FileText size={18} aria-hidden className="shrink-0" /><span className="min-w-0 break-all">{m.media.name ?? 'Document'}</span></a>)}
          {m.media_note && <p className="text-sm text-muted">{m.media_note}</p>}
          {m.location && <a href={`https://www.google.com/maps?q=${m.location[0]},${m.location[1]}`} target="_blank" rel="noopener noreferrer" className="link flex items-center gap-1.5"><MapPin size={16} aria-hidden /> Open the place on a map</a>}
          {m.body && <p className="break-words whitespace-pre-line"><Linked text={m.body} /></p>}
          {!!m.buttons?.length && <p className="mt-1.5 flex flex-wrap gap-1.5">{m.buttons.map(b => <span key={b} className="rounded-md border border-line bg-surface px-2 py-0.5 text-sm text-muted">{b}</span>)}</p>}
        </>}
        <p className="mt-0.5 flex flex-wrap items-center justify-end gap-x-1.5 text-xs text-muted">{m.reaction && <span className="mr-auto text-base" aria-label={`Reaction ${m.reaction}`}>{m.reaction}</span>}
          {out && <span>{m.by ?? SENDER[m.sender]}</span>}{m.edited && <span>changed</span>}<span className="num">{time(m.created_at)}</span>{out && TICKS[m.status] && <span title={TICKS[m.status][0]}><span aria-hidden>{TICKS[m.status][1]}</span><span className="sr-only">{TICKS[m.status][0]}</span></span>}</p>
      </div>
      {m.status === 'failed' && <p className="mt-1 max-w-[85%] text-right text-sm text-bad sm:max-w-[70%]">{m.error} <button className="font-semibold underline" onClick={() => (m.unsure ? setAsk(true) : again())}>Send again</button></p>}
      {ask && <Confirm bad={false} title="Send this message again?" text="WhatsApp did not confirm the first try, so the customer may already have it and could get it twice." action="Send again" onClose={() => setAsk(false)} onYes={again} />}
    </li>
  )
}

/** Choose an approved template, check the details and send it. Works for a chat or, before there is one, for a lead. */
export function TemplateForm({ chat, lead, onClose }: { chat?: number; lead?: number; onClose: () => void }) {
  const [list, setList] = useState<Template[] | null>(null)
  const [id, setId] = useState(0)
  const [values, setValues] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const pick = (t?: Template) => { setId(t?.id ?? 0); setValues({ ...t?.values }); setError('') }
  useEffect(() => {
    fetch(`/inbox/templates?${chat ? `chat=${chat}` : `lead=${lead}`}`, { headers: { Accept: 'application/json' } }).then(r => (r.ok ? r.json() : Promise.reject())).then((l: Template[]) => { setList(l); pick(l[0]) }).catch(() => { setList([]); setError('The templates could not be loaded. Close this and try again.') })
  }, [])
  const t = list?.find(x => x.id === id)
  const send = () => router.post(chat ? `/inbox/${chat}/template` : `/leads/${lead}/whatsapp`, { template_id: id, values }, { ...opt, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose, onError: e => setError(Object.values(e)[0]) })
  return (
    <Modal title="Send a template" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={!t || busy} onClick={send}>Send</button></>}>
      <div className="space-y-4">
        {error && <Note tone="bad">{error}</Note>}
        {!list ? <p className="text-muted">Loading</p> : !list.length ? !error && <Note tone="warn">There is no approved template yet. A manager can get them from Meta under Campaigns, Templates.</Note> : t && <>
          <Field label="Template"><Select value={id} onChange={e => pick(list.find(x => x.id === +e.target.value))}>{list.map(x => <option key={x.id} value={x.id}>{x.alias ?? x.name} ({x.language})</option>)}</Select></Field>
          {t.slots.map(s => <Field key={s.key} label={s.label} hint={!values[s.key] && s.example ? `For example: ${s.example}` : undefined}><Input value={values[s.key] ?? ''} onChange={e => setValues({ ...values, [s.key]: e.target.value })} /></Field>)}
          <div><p className="label">The customer sees</p><div className="mt-1 rounded-xl bg-accent-soft px-3 py-2">{t.header && <p className="mb-1 text-sm text-muted">{t.header_name}</p>}<p className="break-words whitespace-pre-line">{fillText(t, values)}</p>{t.buttons.length > 0 && <p className="mt-1.5 flex flex-wrap gap-1.5">{t.buttons.map(b => <span key={b} className="rounded-md border border-line bg-surface px-2 py-0.5 text-sm">{b}</span>)}</p>}</div></div>
          {t.category === 'MARKETING' && <p className="text-sm text-muted">This is an offer. Meta charges more for offers, and customers can stop them.</p>}
        </>}
      </div>
    </Modal>
  )
}

function Replies({ replies, onPick, onClose }: { replies: Reply[]; onPick: (text: string) => void; onClose: () => void }) {
  const { user } = useShared()
  const [edit, setEdit] = useState<{ id?: number; title: string; body: string } | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const save = () => router.post('/inbox/replies', { ...edit }, { ...opt, onSuccess: () => setEdit(null), onError: setErrors })
  return (
    <Modal title={edit ? (edit.id ? 'Change ready answer' : 'New ready answer') : 'Ready answers'} onClose={onClose} footer={edit ? <><button className="btn" onClick={() => setEdit(null)}>Back</button><button className="btn-primary" onClick={save}>Save answer</button></> : user.manage && <button className="btn" onClick={() => { setErrors({}); setEdit({ title: '', body: '' }) }}>New answer</button>}>
      {edit ? <div className="space-y-3"><Field label="Name" error={errors.title}><Input value={edit.title} maxLength={60} onChange={e => setEdit({ ...edit, title: e.target.value })} /></Field><Field label="Text" error={errors.body} hint="Write {name} where the customer's first name should be."><Area rows={5} value={edit.body} onChange={e => setEdit({ ...edit, body: e.target.value })} /></Field></div>
        : replies.length ? <ul className="-mx-2 divide-y divide-line">{replies.map(r => <li key={r.id} className="flex items-start gap-1"><button className="min-w-0 flex-1 rounded-lg px-2 py-2.5 text-left hover:bg-soft" onClick={() => onPick(r.body)}><span className="font-medium">{r.title}</span><span className="line-clamp-2 text-sm text-muted">{r.body}</span></button>
          {user.manage && <span className="flex shrink-0 py-1"><button className="btn !min-h-9 !px-2.5" onClick={() => { setErrors({}); setEdit(r) }}>Change</button><button className="btn-icon" aria-label={`Delete ${r.title}`} onClick={() => confirm(`Delete "${r.title}"?`) && router.delete(`/inbox/replies/${r.id}`, opt)}><Trash2 size={17} /></button></span>}</li>)}</ul>
          : <p className="text-muted">No ready answers yet. {user.manage ? 'Add texts that your team sends often.' : 'A manager can add texts that the team sends often.'}</p>}
    </Modal>
  )
}

/** Messages and the box to answer. Used in the inbox and on the lead page. Give it key={chat.id}. */
export function Conversation({ chat, replies, className }: { chat: Chat; replies: Reply[]; className?: string }) {
  const [older, setOlder] = useState<Message[]>([])
  const [more, setMore] = useState(chat.more)
  const [text, setText] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [open, setOpen] = useState<'template' | 'replies' | null>(null)
  const [, tick] = useState(0)
  const box = useRef<HTMLDivElement>(null)
  const area = useRef<HTMLTextAreaElement>(null)
  const stick = useRef(true)
  const messages = useMemo(() => { const now = new Set(chat.messages.map(m => m.id)); return [...older.filter(m => !now.has(m.id)), ...chat.messages] }, [older, chat.messages])
  const last = messages[messages.length - 1]?.id
  useLayoutEffect(() => { if (stick.current && box.current) box.current.scrollTop = box.current.scrollHeight }, [last])
  // A suggested reply or a taller text box takes space away; the newest message stays in view.
  useEffect(() => { const o = new ResizeObserver(() => { if (stick.current && box.current) box.current.scrollTop = box.current.scrollHeight }); o.observe(box.current!); return () => o.disconnect() }, [])
  // The 24 hours can end while the page is open.
  useEffect(() => { const t = setInterval(() => tick(n => n + 1), 30000); return () => clearInterval(t) }, [])
  useEffect(() => {
    const read = () => { if (chat.unread > 0 && !document.hidden) fetch(`/inbox/${chat.id}/read`, { method: 'POST', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() } }).catch(() => {}) }
    read()
    document.addEventListener('visibilitychange', read)
    return () => document.removeEventListener('visibilitychange', read)
  }, [chat.unread, last])

  const load = async () => {
    const el = box.current!, from = el.scrollHeight
    const r = await fetch(`/inbox/${chat.id}/older?before=${messages[0].id}`, { headers: { Accept: 'application/json' } }).catch(() => null)
    if (!r?.ok) { setError('Older messages could not be loaded. Try again.'); return }
    const d = await r.json()
    stick.current = false
    setOlder(o => [...d.messages, ...o]); setMore(d.more)
    requestAnimationFrame(() => { el.scrollTop += el.scrollHeight - from })
  }
  const until = chat.last_in_at ? new Date(chat.last_in_at).getTime() + 864e5 : 0
  const free = until > Date.now()
  const ready = !!(text.trim() || file) && !busy
  const send = () => {
    if (!ready) return
    stick.current = true
    router.post(`/inbox/${chat.id}/messages`, { body: text, file }, { ...opt, forceFormData: !!file, onStart: () => { setBusy(true); setError('') }, onFinish: () => setBusy(false), onSuccess: () => { setText(''); setFile(null) }, onError: e => setError(Object.values(e)[0]) })
  }
  const insert = (body: string) => { const first = chat.name.startsWith('+') || !chat.phone && chat.name === 'Hidden number' ? '' : chat.name.split(' ')[0]; setText(t => (t ? `${t} ` : '') + body.replaceAll('{name}', first)); setOpen(null); setTimeout(() => area.current?.focus(), 50) }
  let day = ''
  return (
    <div className={cx('flex min-h-0 flex-col', className)}>
      <div ref={box} tabIndex={0} role="log" aria-label={`Messages with ${chat.name}`} onLoadCapture={e => { if (stick.current) e.currentTarget.scrollTop = e.currentTarget.scrollHeight }} onScroll={e => { const el = e.currentTarget; stick.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80 }} className="relative min-h-0 flex-1 overflow-y-auto bg-page px-3 py-3 sm:px-4">
        {more && <p className="mb-3 text-center"><button className="btn" onClick={load}>Show older messages</button></p>}
        {!messages.length && <p className="py-10 text-center text-muted">No messages yet.</p>}
        <ol className="space-y-2">{messages.map(m => {
          const d = inputTime(m.created_at).slice(0, 10), fresh = d !== day
          day = d
          return <Fragment key={m.id}>{fresh && <li className="py-1 text-center text-sm text-muted">{d === today() ? 'Today' : date(d)}</li>}<Bubble m={m} /></Fragment>
        })}</ol>
      </div>
      <div className="shrink-0 border-t border-line bg-surface p-3">
        {error && <p role="alert" className="mb-2 text-sm text-bad">{error}</p>}
        {chat.blocked ? <Note tone="warn">{chat.blocked}</Note> : !free ? (
          <div className="flex flex-wrap items-center justify-between gap-2"><p className="min-w-0 flex-1 basis-56 text-sm text-muted">{chat.last_in_at ? 'The customer last wrote more than 24 hours ago.' : 'The customer has not written yet.'} WhatsApp allows only an approved template now.</p><button className="btn-primary" onClick={() => setOpen('template')}><MessageSquareText size={17} aria-hidden /> Send a template</button></div>
        ) : (
          <form onSubmit={e => { e.preventDefault(); send() }}>
            {file && <p className="mb-2 flex w-fit max-w-full items-center gap-2 rounded-lg bg-soft py-1 pr-1 pl-3 text-sm"><span className="truncate">{file.name}</span><button type="button" className="btn-icon !size-8" aria-label="Remove file" onClick={() => { setFile(null); setError('') }}><X size={16} /></button></p>}
            <div className="flex items-end gap-2">
              <textarea ref={area} aria-label="Message" placeholder={file ? 'Text with the file' : 'Write a message'} rows={Math.min(6, Math.max(1, text.split('\n').length, Math.ceil(text.length / 60)))} value={text} maxLength={4096} onChange={e => setText(e.target.value)}
                onPaste={e => { const f = e.clipboardData.files[0]; if (f) { e.preventDefault(); setFile(f) } }}
                onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing && matchMedia('(pointer: fine)').matches) { e.preventDefault(); send() } }} className="input mt-0! min-w-0 flex-1 resize-none" />
              <button className="btn-primary !px-3" disabled={!ready} aria-label="Send message"><Send size={18} aria-hidden /></button>
            </div>
            <div className="mt-1 flex flex-wrap items-center gap-x-1">
              <label className="btn-icon cursor-pointer focus-within:outline-2" title="Add a photo or file"><Paperclip size={18} aria-hidden /><span className="sr-only">Add a photo or file</span><input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp,video/mp4,video/3gpp,audio/*,application/pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt" onChange={e => { const f = e.target.files?.[0]; if (f && f.size > 15 * 1024 * 1024) setError('Choose a file of at most 15 MB.'); else if (f) { setError(''); setFile(f) } e.target.value = '' }} /></label>
              <button type="button" className="rounded-lg px-2 py-2 text-sm font-medium text-muted hover:bg-soft" onClick={() => setOpen('replies')}>Ready answers</button>
              <button type="button" className="rounded-lg px-2 py-2 text-sm font-medium text-muted hover:bg-soft" onClick={() => setOpen('template')}>Template</button>
              <span className="ml-auto text-sm text-muted">Free text until {when(new Date(until).toISOString())}</span>
            </div>
          </form>
        )}
      </div>
      {open === 'template' && <TemplateForm chat={chat.id} onClose={() => setOpen(null)} />}
      {open === 'replies' && <Replies replies={replies} onPick={insert} onClose={() => setOpen(null)} />}
    </div>
  )
}
