import { Head, router, useForm } from '@inertiajs/react'
import { ArrowDown, ArrowUp, Plus, RotateCcw, Send, Trash2, X } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { cx, useShared, xsrf } from '../../lib'
import { NeedsWhatsApp } from '../../parts/ai'
import { Area, Badge, Card, Confirm, Field, Input, Note, Page, Select } from '../../ui'

type Type = 'message' | 'question' | 'branch' | 'tag' | 'assign' | 'person' | 'wait' | 'end'
interface Step { id: string; type: Type; text?: string | null; next?: string | null; buttons?: { label: string; next: string | null }[]; field?: string | null; test?: string; value?: string | null; yes?: string | null; no?: string | null; tag?: string | null; user?: number | null; minutes?: number | null }
interface Problem { step: string | null; text: string }
interface Flow { id: number; name: string; starts: string; keywords: string[]; active: boolean; steps: Step[] }

const TYPES: Record<Type, [string, string]> = {
  message: ['Message', 'Sends a text'], question: ['Question', 'Waits for an answer'], branch: ['Condition', 'Goes one of two ways'], tag: ['Tag', 'Adds a tag to the lead'],
  assign: ['Assign', 'Gives the lead to someone'], person: ['Hand to a person', 'Stops the bot and adds a task'], wait: ['Wait', 'Continues later'], end: ['End', 'Stops the bot'],
}
const TESTS = [['filled', 'is filled in'], ['empty', 'is empty'], ['is', 'is exactly'], ['contains', 'contains']]
const about = (s: Step) => (s.type === 'tag' ? s.tag : s.type === 'wait' ? `${s.minutes ?? 0} minutes` : s.text) || ''
const send = (url: string, data: object) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: JSON.stringify(data) })

/** A real try of the flow as it is on the screen, saved or not. It runs on the server with the live rules, but sends nothing. */
function TestChat({ steps }: { steps: Step[] }) {
  type Line = { me?: boolean; text?: string; note?: string; buttons?: string[] }
  const [lines, setLines] = useState<Line[]>([])
  const [state, setState] = useState<any>(null)
  const [known, setKnown] = useState<any>({})
  const [text, setText] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const box = useRef<HTMLDivElement>(null)
  useEffect(() => { box.current?.scrollTo({ top: box.current.scrollHeight }) }, [lines])
  const over = state?.waiting === 'over'
  const run = async (answer: string | null, fresh = false) => {
    setBusy(true); setError('')
    try {
      const r = await send('/bots/test', { steps, state: fresh ? null : state, known: fresh ? {} : known, answer })
      const b = await r.json()
      if (!r.ok) setError(r.status === 422 ? 'Correct the marked steps first, then test again.' : 'The test did not run. Try again.')
      else { setLines(l => [...(fresh ? [] : l), ...(answer != null ? [{ me: true, text: answer }] : []), ...b.out]); setState(b.state); setKnown(b.known); setText('') }
    } catch { setError('There is no connection to the server.') }
    setBusy(false)
  }
  const last = lines[lines.length - 1]
  return (
    <Card title="Test chat" actions={<button type="button" className="btn" disabled={busy} onClick={() => run(null, true)}><RotateCcw size={16} aria-hidden /> {lines.length ? 'Start again' : 'Start the test'}</button>}>
      <p className="mb-3 text-sm text-muted">Try the flow as a customer. Nothing is sent or saved, and waiting times are skipped.</p>
      {error && <Note tone="bad" className="mb-3">{error}</Note>}
      {lines.length > 0 && <div ref={box} aria-live="polite" className="max-h-96 space-y-2 overflow-y-auto rounded-lg bg-soft p-3">{lines.map((l, i) => l.note ? <p key={i} className="text-center text-sm text-muted">{l.note}</p>
        : <div key={i} className={cx('w-fit max-w-[85%] rounded-lg px-3 py-2 break-words whitespace-pre-line', l.me ? 'ml-auto bg-brand-soft' : 'bg-surface')}>{l.text}</div>)}
        {!over && last?.buttons && last.buttons.length > 0 && <div className="flex flex-wrap gap-2">{last.buttons.map(b => <button key={b} type="button" className="btn" disabled={busy} onClick={() => run(b)}>{b}</button>)}</div>}</div>}
      {state && !over && <form className="mt-3 flex gap-2" onSubmit={e => { e.preventDefault(); if (text.trim()) run(text.trim()) }}><Input aria-label="Answer as the customer" placeholder="Answer as the customer" className="mt-0!" maxLength={1000} value={text} onChange={e => setText(e.target.value)} /><button className="btn-primary" aria-label="Send answer" disabled={busy || !text.trim()}><Send size={16} /></button></form>}
    </Card>
  )
}

export default function Edit({ bot, problems: first, fields, whatsapp, running }: { bot: Flow; problems: Problem[]; fields: Record<string, string>; whatsapp: boolean; running: number }) {
  const { lookups } = useShared()
  const f = useForm({ name: bot.name, starts: bot.starts, keywords: bot.keywords ?? [], steps: bot.steps })
  const errors = f.errors as Record<string, string>
  const [words, setWords] = useState((bot.keywords ?? []).join(', '))
  const [problems, setProblems] = useState(first)
  const [removing, setRemoving] = useState(false)
  const [jump, setJump] = useState<string | null>(null)
  const steps = f.data.steps
  const set = (list: Step[]) => f.setData('steps', list)
  const change = (id: string, patch: Partial<Step>) => set(steps.map(s => (s.id === id ? { ...s, ...patch } : s)))

  // Check for dead ends and circles shortly after each change.
  useEffect(() => {
    const t = setTimeout(() => send('/bots/check', { steps }).then(r => (r.ok ? r.json() : null)).then(p => p && setProblems(p)).catch(() => {}), 500)
    return () => clearTimeout(t)
  }, [steps])
  useEffect(() => { if (jump) { document.getElementById(jump)?.scrollIntoView({ block: 'center' }); document.getElementById(jump)?.focus(); setJump(null) } }, [jump])
  // Do not lose work by leaving the page.
  const dirty = f.isDirty && !f.processing
  useEffect(() => {
    if (!dirty) return
    const stay = (e: BeforeUnloadEvent) => e.preventDefault()
    addEventListener('beforeunload', stay)
    const off = router.on('before', e => { if (e.detail.visit.method === 'get' && !confirm('Leave without saving this flow?')) e.preventDefault() })
    return () => { removeEventListener('beforeunload', stay); off() }
  }, [dirty])

  const fresh = (type: Type, list = steps): Step => ({ id: `s${Math.max(0, ...list.map(s => +s.id.slice(1))) + 1}`, type, next: null, ...(type === 'question' && { buttons: [] }), ...(type === 'branch' && { field: 'answer', test: 'filled' }), ...(type === 'wait' && { minutes: 60 }) })
  /** Put a new step below the current one and link to it in one go. */
  const link = (from: Step, value: string, apply: (id: string | null) => Partial<Step>) => {
    if (!value.startsWith('new:')) return change(from.id, apply(value || null))
    const s = fresh(value.slice(4) as Type)
    const at = steps.findIndex(x => x.id === from.id)
    const list = steps.map(x => (x.id === from.id ? { ...x, ...apply(s.id) } : x))
    list.splice(at + 1, 0, s)
    set(list); setJump(s.id)
  }
  const remove = (id: string) => {
    const cut = (v?: string | null) => (v === id ? null : v)
    set(steps.filter(s => s.id !== id).map(s => ({ ...s, next: cut(s.next), yes: cut(s.yes), no: cut(s.no), ...(s.buttons && { buttons: s.buttons.map(b => ({ ...b, next: cut(b.next) ?? null })) }) })))
  }
  const swap = (i: number, by: number) => { const l = [...steps]; [l[i], l[i + by]] = [l[i + by], l[i]]; set(l) }
  const number = (id?: string | null) => steps.findIndex(s => s.id === id) + 1
  const next = (s: Step, label: string, value: string | null | undefined, apply: (id: string | null) => Partial<Step>) => (
    <div className="flex items-end gap-2"><Field label={label} className="min-w-0 flex-1"><Select value={value && number(value) ? value : ''} onChange={e => link(s, e.target.value, apply)}>
      <option value="">Choose the next step</option>
      <optgroup label="Go to">{steps.map((x, i) => <option key={x.id} value={x.id}>{`${i + 1}. ${TYPES[x.type][0]}${about(x) ? `: ${about(x).slice(0, 40)}` : ''}`}</option>)}</optgroup>
      <optgroup label="Add a new step">{Object.entries(TYPES).map(([k, [l]]) => <option key={k} value={`new:${k}`}>New: {l}</option>)}</optgroup></Select></Field>
      {!!value && number(value) > 0 && <button type="button" className="btn" onClick={() => setJump(value)}>Go to {number(value)}</button>}</div>
  )

  const body = (s: Step, i: number) => {
    const err = (k: string) => errors[`steps.${i}.${k}`]
    const text = (label: string, hint?: string) => <Field label={label} error={err('text')} hint={hint}><Area rows={3} maxLength={1000} value={s.text ?? ''} onChange={e => change(s.id, { text: e.target.value })} /></Field>
    const straight = next(s, 'Then', s.next, id => ({ next: id }))
    switch (s.type) {
      case 'message': return <>{text('Message', '{name} and {company} are filled in by themselves.')}{straight}</>
      case 'question': {
        const b = s.buttons ?? []
        const setB = (list: typeof b) => change(s.id, { buttons: list })
        return <>{text('Question')}
          <Field label="Save the answer on the lead" error={err('field')} hint="What a person typed on the lead is never changed."><Select value={s.field ?? ''} onChange={e => change(s.id, { field: e.target.value || null })}><option value="">Do not save</option>{Object.entries(fields).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
          <div><p className="label">Buttons</p><p className="text-sm text-muted">{b.length ? 'The customer taps one, or writes its word or number.' : 'Without buttons the customer writes the answer.'}</p>
            {b.map((x, n) => <div key={n} className="mt-2 space-y-2 rounded-lg border border-line p-3">
              <div className="flex items-end gap-2"><Field label={`Button ${n + 1}`} className="min-w-0 flex-1" error={err(`buttons.${n}.label`)}><Input maxLength={20} value={x.label} onChange={e => setB(b.map((y, m) => (m === n ? { ...y, label: e.target.value } : y)))} /></Field><button type="button" className="btn-icon" aria-label={`Remove button ${n + 1}`} onClick={() => setB(b.filter((_, m) => m !== n))}><X size={18} /></button></div>
              {next(s, 'Then', x.next, id => ({ buttons: b.map((y, m) => (m === n ? { ...y, next: id } : y)) }))}</div>)}
            {err('buttons') && <p role="alert" className="mt-1 text-sm text-bad">{err('buttons')}</p>}
            {b.length < 3 && <button type="button" className="btn mt-2" onClick={() => setB([...b, { label: '', next: null }])}><Plus size={16} aria-hidden /> Add a button</button>}</div>
          {!b.length && straight}</>
      }
      case 'branch': return <><div className="grid gap-3 sm:grid-cols-2"><Field label="If"><Select value={s.field ?? 'answer'} onChange={e => change(s.id, { field: e.target.value })}><option value="answer">the last answer</option>{Object.entries(fields).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
        <Field label="Test"><Select value={s.test ?? 'filled'} onChange={e => change(s.id, { test: e.target.value })}>{TESTS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field></div>
        {['is', 'contains'].includes(s.test ?? '') && <Field label="Value" hint="Capital letters do not matter. Dates are written like 2027-01-15; yes and no for lifts."><Input maxLength={100} value={s.value ?? ''} onChange={e => change(s.id, { value: e.target.value })} /></Field>}
        {next(s, 'When it is true', s.yes, id => ({ yes: id }))}{next(s, 'When it is not', s.no, id => ({ no: id }))}</>
      case 'tag': return <><Field label="Tag" error={err('tag')}><Input maxLength={30} value={s.tag ?? ''} onChange={e => change(s.id, { tag: e.target.value })} /></Field>{straight}</>
      case 'assign': return <><Field label="Give the lead to" error={err('user')}><Select value={s.user ?? ''} onChange={e => change(s.id, { user: +e.target.value || null })}><option value="">The next person in turn, if nobody has it yet</option>{lookups.users.filter(u => u.active || u.id === s.user).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>{straight}</>
      case 'wait': return <><Field label="Minutes to wait" error={err('minutes')} hint="At most 1,200, because WhatsApp closes the chat 24 hours after the customer's last message."><Input type="number" min={1} max={1200} value={s.minutes ?? ''} onChange={e => change(s.id, { minutes: +e.target.value || null })} /></Field>{straight}</>
      case 'person': return text('Last message (can be empty)', 'The owner of the lead gets a task to reply.')
      default: return text('Last message (can be empty)')
    }
  }

  const save = () => f.put(`/bots/${bot.id}`, { preserveScroll: true, onSuccess: () => f.setDefaults() })
  return (
    <Page back={{ href: '/bots', label: 'Bot flows' }} title={bot.name} note={<Badge tone={bot.active ? 'good' : 'plain'}>{bot.active ? 'On' : 'Off'}</Badge>}
      actions={<><button className="btn-primary" disabled={f.processing} onClick={save}>Save flow</button>
        <button className="btn" disabled={dirty || (!bot.active && problems.length > 0)} title={dirty ? 'Save first' : undefined} onClick={() => router.post(`/bots/${bot.id}/active`, { active: !bot.active }, { preserveScroll: true })}>{bot.active ? 'Switch off' : 'Switch on'}</button>
        <button className="btn-icon" aria-label="Delete flow" title="Delete flow" onClick={() => setRemoving(true)}><Trash2 size={18} /></button></>}>
      <Head title={bot.name} />
      <NeedsWhatsApp connected={whatsapp} />
      {running > 0 && <Note className="mb-4">{running} {running === 1 ? 'chat is' : 'chats are'} in this flow now. They finish with the steps they started with.</Note>}
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_22rem]">
        <div className="min-w-0 space-y-4">
          <Card title="Start"><div className="grid gap-3 sm:grid-cols-2"><Field label="Name" error={errors.name}><Input maxLength={80} value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field>
            <Field label="Starts when"><Select value={f.data.starts} onChange={e => f.setData('starts', e.target.value)}><option value="new_chat">a new customer writes</option><option value="keyword">a customer writes a certain word</option></Select></Field>
            {f.data.starts === 'keyword' && <Field label="Words, separated by commas" className="sm:col-span-2" error={errors.keywords ?? errors['keywords.0']} hint="The message must be exactly one of these. It does not start while a person is in the conversation."><Input value={words} onChange={e => { setWords(e.target.value); f.setData('keywords', e.target.value.split(',').map(w => w.trim()).filter(Boolean)) }} /></Field>}</div></Card>
          {Object.keys(errors).length > 0 && <Note tone="bad">Some steps are not complete. They are marked below.</Note>}
          <ol className="space-y-4">{steps.map((s, i) => {
            const mine = problems.filter(p => p.step === s.id)
            return <li key={s.id} id={s.id} tabIndex={-1} className={cx('card p-4', mine.length > 0 && 'border-bad!')}>
              <div className="mb-3 flex flex-wrap items-center gap-2"><span className="grid size-8 place-items-center rounded-full bg-brand font-bold text-brand-ink">{i + 1}</span>
                <Select aria-label={`Kind of step ${i + 1}`} className="mt-0! w-auto! font-semibold!" value={s.type} onChange={e => { const type = e.target.value as Type; change(s.id, { ...fresh(type), id: s.id, text: s.text, next: s.next }) }}>{Object.entries(TYPES).map(([k, [l]]) => <option key={k} value={k}>{l}</option>)}</Select>
                <span className="text-sm text-muted">{i === 0 ? 'The flow starts here' : TYPES[s.type][1]}</span>
                <span className="ml-auto flex"><button type="button" className="btn-icon" aria-label={`Move step ${i + 1} up`} disabled={i === 0} onClick={() => swap(i, -1)}><ArrowUp size={18} /></button><button type="button" className="btn-icon" aria-label={`Move step ${i + 1} down`} disabled={i === steps.length - 1} onClick={() => swap(i, 1)}><ArrowDown size={18} /></button>
                  <button type="button" className="btn-icon" aria-label={`Remove step ${i + 1}`} disabled={steps.length === 1} onClick={() => remove(s.id)}><Trash2 size={18} /></button></span></div>
              <div className="space-y-3">{body(s, i)}</div>
              {mine.map(p => <p key={p.text} className="mt-3 text-sm text-bad">{p.text}</p>)}</li>
          })}</ol>
          <button type="button" className="btn w-full" disabled={steps.length >= 60} onClick={() => { const s = fresh('message'); set([...steps, s]); setJump(s.id) }}><Plus size={16} aria-hidden /> Add a step</button>
        </div>
        <aside className="min-w-0 space-y-4 lg:sticky lg:top-20">
          <Card title="Check">{problems.length ? <><p className="mb-2">Correct this before you switch the flow on:</p><ul className="space-y-1">{problems.map(p => <li key={p.text}><button type="button" className="text-left text-bad underline-offset-2 hover:underline" onClick={() => p.step && setJump(p.step)}>{p.text}</button></li>)}</ul></> : <p className="text-good">Every path leads to an end or to a person.</p>}</Card>
          <TestChat steps={steps} />
        </aside>
      </div>
      {removing && <Confirm title="Delete this flow?" text="The flow is removed. Chats that are in it now finish first." action="Delete flow" onClose={() => setRemoving(false)} onYes={() => { setRemoving(false); router.delete(`/bots/${bot.id}`) }} />}
    </Page>
  )
}
