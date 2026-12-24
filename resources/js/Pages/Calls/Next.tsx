import { Head, Link, router } from '@inertiajs/react'
import { BarChart3, ListChecks, Phone, Smartphone } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { compact, date, inputTime, minutes, money, plain, plus, shortDate, telLink, useShared, waLink, when, xsrf } from '../../lib'
import { StageBadge } from '../../parts/forms'
import { Area, Badge, Card, Empty, Field, go, Input, Note, Page } from '../../ui'

const KINDS: Record<string, [string, string]> = {
  missed: ['Missed calls', 'They called us and nobody answered.'],
  callback: ['Call-backs due', 'You promised to call back.'],
  new: ['New leads', 'A new lead. Nobody has called yet.'],
  follow_up: ['Follow-ups due', 'The follow-up time has come.'],
  list: ['Call lists', 'On a call list for you.'],
  quotation: ['Quotations with no answer', 'They have a quotation and have not answered.'],
}
const outcome = (c: any) => [c.outcome === 'connected' ? 'Spoke' : plain(c.outcome), c.result && plain(c.result).toLowerCase(), c.duration_sec > 0 && minutes(c.duration_sec)].filter(Boolean).join(', ')

function Lead({ card, filters }: { card: any; filters: Record<string, any> }) {
  const { lookups } = useShared()
  const { lead } = card
  const [step, setStep] = useState<'' | 'call_back' | 'not_interested' | 'do_not_call'>('')
  const [notes, setNotes] = useState('')
  const [min, setMin] = useState('')
  const [at, setAt] = useState(plus(1))
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [dialed, setDialed] = useState(false)
  const top = useRef<HTMLHeadingElement>(null)
  useEffect(() => top.current?.focus(), [])

  const post = (path: string, data: Record<string, any> = {}) => router.post(`/calls/${lead.id}/${path}`, { ...filters, ...data }, {
    preserveScroll: false, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onError: e => setError(String(Object.values(e)[0])),
  })
  const save = (result: string, more: Record<string, any> = {}) => post('result', { result, notes: notes || null, duration_sec: Math.round((parseFloat(min) || 0) * 60), ...more })
  /** Ask first whether the customer may still be called. With a poor connection the call goes ahead. */
  const dial = async (phone: string) => {
    setError('')
    try {
      const r = await fetch(`/calls/${lead.id}/dial`, { method: 'POST', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, signal: AbortSignal.timeout(3000) })
      if (r.status === 409) { setError((await r.json()).message); return }
    } catch { /* no connection */ }
    setDialed(true)
    window.location.href = telLink(phone)
  }
  const fact = (label: string, value: React.ReactNode) => value ? <div><dt className="text-sm text-muted">{label}</dt><dd className="break-words">{value}</dd></div> : null
  const big = 'min-h-13! w-full text-base!'

  return (
    <div className="space-y-4">
      <Card>
        <p className="text-muted">{card.kind === 'list' && card.list ? `Call list: ${card.list.name}` : KINDS[card.kind]?.[1]}{card.attempts > 0 && ` Tried ${card.attempts} ${card.attempts === 1 ? 'time' : 'times'}.`}</p>
        <h2 ref={top} tabIndex={-1} className="mt-1 text-2xl font-bold break-words outline-none">{lead.name}</h2>
        <p className="mb-4 text-lg">{[lead.pickup_city, lead.drop_city].filter(Boolean).join(' to ')}</p>
        {error && <Note tone="bad" className="mb-3">{error}</Note>}
        <button className={`btn-primary ${big}`} onClick={() => dial(lead.phone)}><Phone size={20} aria-hidden /> Call <span className="num">{lead.phone}</span></button>
        <div className="mt-2 grid grid-cols-2 gap-2">
          <a className="btn" href={waLink(lead.phone)} target="_blank" rel="noopener">WhatsApp</a>
          {lead.alt_phone ? <button className="btn" onClick={() => dial(lead.alt_phone)}>Call other number</button> : card.open ? <Link className="btn" href={`/leads/${lead.id}`}>Open the lead</Link> : null}
          {lead.alt_phone && card.open && <Link className="btn col-span-2" href={`/leads/${lead.id}`}>Open the lead</Link>}
        </div>
      </Card>

      {card.list?.note && <Note><p className="font-semibold">What to say</p><p className="whitespace-pre-line">{card.list.note}</p></Note>}
      {card.task && <Note tone="warn"><p className="font-semibold">{card.task.title}</p><p className="whitespace-pre-line">{[when(card.task.due_at), card.task.notes].filter(Boolean).join('\n')}</p></Note>}

      <Card title={dialed ? 'What happened?' : 'After the call'}>
        {/* First, because a result below saves at once. */}
        <Field label="Notes" className="mb-3"><Area rows={2} maxLength={2000} value={notes} onChange={e => setNotes(e.target.value)} /></Field>
        <Field label="Minutes" hint="Leave empty when the phone app reports your calls" className="mb-4"><Input inputMode="decimal" className="w-28!" value={min} onChange={e => setMin(e.target.value.replace(/[^\d.]/g, ''))} /></Field>
        {!step && <div className="grid grid-cols-2 gap-2">
          <button className={`btn-primary ${big}`} disabled={busy} onClick={() => save('interested')}>Interested</button>
          <button className={`btn-primary ${big}`} disabled={busy} onClick={() => setStep('call_back')}>Call back at</button>
          <button className={`btn ${big}`} disabled={busy} onClick={() => save('no_answer')}>No answer</button>
          <button className={`btn ${big}`} disabled={busy} onClick={() => save('busy')}>Busy</button>
          <button className={`btn ${big}`} disabled={busy} onClick={() => save('switched_off')}>Switched off</button>
          <button className={`btn ${big}`} disabled={busy} onClick={() => setStep('not_interested')}>Not interested</button>
          <button className={`btn ${big}`} disabled={busy} onClick={() => save('wrong_number')}>Wrong number</button>
          <button className={`btn-bad ${big}`} disabled={busy} onClick={() => setStep('do_not_call')}>Do not call</button>
        </div>}
        {step === 'call_back' && <div>
          <div className="grid grid-cols-2 gap-2">{([['In 1 hour', inputTime(new Date(Date.now() + 36e5))], ['In 3 hours', inputTime(new Date(Date.now() + 108e5))], ['Tomorrow 11 am', plus(1)], ['Tomorrow 6 pm', plus(1, '18:00')]] as const).map(([l, v]) => <button key={l} className={`btn ${big}`} disabled={busy} onClick={() => save('call_back', { at: v })}>{l}</button>)}</div>
          <Field label="Another time" className="mt-3"><Input type="datetime-local" value={at} min={inputTime(new Date())} onChange={e => setAt(e.target.value)} /></Field>
          <div className="mt-3 flex gap-2"><button className="btn flex-1" onClick={() => setStep('')}>Back</button><button className="btn-primary flex-1" disabled={busy || !at} onClick={() => save('call_back', { at })}>Save this time</button></div>
        </div>}
        {step === 'not_interested' && <div><p className="mb-2">Mark the lead as lost?</p>
          <div className="grid gap-2 sm:grid-cols-2">{lookups.lostReasons.map(r => <button key={r.id} className="btn min-h-12! justify-start!" disabled={busy} onClick={() => save('not_interested', { lost_reason_id: r.id })}>{r.name}</button>)}</div>
          <div className="mt-3 flex flex-wrap gap-2"><button className="btn flex-1" onClick={() => setStep('')}>Back</button><button className="btn-primary flex-1" disabled={busy} onClick={() => save('not_interested')}>No, keep it open</button></div>
        </div>}
        {step === 'do_not_call' && <div><p>Nobody will get this customer in the queue or on a list again.</p>
          <div className="mt-3 flex gap-2"><button className="btn flex-1" onClick={() => setStep('')}>Back</button><button className="btn-bad flex-1" disabled={busy} onClick={() => save('do_not_call')}>Do not call again</button></div></div>}
        <p className="mt-3 text-sm text-muted">Interested sets a follow-up for tomorrow at 11 am. After no answer, the lead comes back later.</p>
        <div className="mt-3 flex gap-2 border-t border-line pt-3"><button className="btn flex-1" disabled={busy} onClick={() => post('skip')}>Skip for now</button><button className="btn flex-1" disabled={busy} onClick={() => router.post('/calls/stop')}>Stop calling</button></div>
      </Card>

      <Card title="About the move"><dl className="grid grid-cols-2 gap-3">
        {fact('Move', [plain(lead.move_type), lead.home_size].filter(Boolean).join(', '))}{fact('Move date', [date(lead.move_date), date(lead.move_date_to)].filter(Boolean).join(' to '))}
        {fact('Stage', <StageBadge id={lead.stage_id} />)}{fact('Source', lookups.sources.find(s => s.id === lead.source_id)?.name)}{fact('Value', lead.value_paise ? compact(lead.value_paise) : '')}{fact('Owner', lead.owner)}{fact('Lead since', shortDate(lead.created_at))}{fact('Follow-up', when(lead.next_follow_up_at))}
        {card.quotation && <div className="col-span-2">{fact('Quotation', <>{card.quotation.label}, <span className="num">{money(card.quotation.total_paise)}</span>, {plain(card.quotation.status).toLowerCase()} {shortDate(card.quotation.sent_at)}. {card.quotation.viewed_at ? `Opened ${when(card.quotation.viewed_at)}.` : 'Not opened yet.'} Valid until {shortDate(card.quotation.valid_until)}.</>)}</div>}
        {lead.requirements && <div className="col-span-2">{fact('What they need', <span className="whitespace-pre-line">{lead.requirements}</span>)}</div>}
      </dl></Card>

      <Card title="Last contact" flush>{card.calls.length || card.note ? <ul className="divide-y divide-line">
        {card.note && <li className="px-4 py-2.5"><p className="break-words whitespace-pre-line">{card.note.body}</p><p className="text-sm text-muted">Note, {card.note.by ?? 'Packo'}, {when(card.note.at)}</p></li>}
        {card.calls.map((c: any) => <li key={c.id} className="px-4 py-2.5"><p>{c.direction === 'incoming' && c.outcome !== 'missed' ? 'They called: ' : ''}{outcome(c)}</p>{c.notes && <p className="break-words whitespace-pre-line">{c.notes}</p>}<p className="text-sm text-muted">{c.user?.name}, {when(c.started_at)}</p></li>)}
      </ul> : <Empty title="No contact yet" />}</Card>
    </div>
  )
}

export default function Next({ filters, counts, current, lists, today }: { filters: Record<string, any>; counts: Record<string, number>; current: any; lists: any[]; today: Record<string, string> }) {
  const { user } = useShared()
  const [busy, setBusy] = useState(false)
  const start = (f: Record<string, any>) => router.post('/calls/next', f, { onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: () => go(f, '/calls') })
  const total = Object.values(counts).reduce((a, b) => a + b, 0)
  const hour = Number(inputTime(new Date()).slice(11, 13))
  return (
    <Page title="Next call" note={`Today: ${today.made} made, ${today.spoke} spoke, ${today.interested} interested`} actions={!current && <>
      <Link className="btn" href="/reports/calls"><BarChart3 size={16} aria-hidden /> Call report</Link>{user.manage && <Link className="btn" href="/calls/lists"><ListChecks size={16} aria-hidden /> Call lists</Link>}<Link className="btn" href="/calls/phones"><Smartphone size={16} aria-hidden /> Phone app</Link></>}>
      <Head title="Next call" />
      <div className="mx-auto max-w-xl space-y-4">
        {(hour < 9 || hour >= 21) && total > 0 && <Note tone="warn">It is early or late for a call. Many people do not like calls before 9 am or after 9 pm.</Note>}
        {current ? <Lead key={current.lead.id} card={current} filters={filters} /> : <>
          <button className="btn-primary min-h-14! w-full text-lg!" disabled={busy || !total} onClick={() => start({})}><Phone size={20} aria-hidden /> {total ? 'Start calling' : 'Nothing to call now'}</button>
          <Card title="Waiting for you" flush><ul className="divide-y divide-line">{Object.entries(KINDS).map(([k, [label]]) => (
            <li key={k} className="flex min-h-13 items-center justify-between gap-3 px-4 py-2"><span className={counts[k] ? '' : 'text-muted'}>{label}</span>
              <span className="flex items-center gap-3"><span className="num font-semibold">{counts[k] > 99 ? '99+' : counts[k]}</span><button className="btn" disabled={busy || !counts[k]} aria-label={`Call only: ${label}`} onClick={() => start({ only: k })}>Call these</button></span></li>))}</ul></Card>
          {lists.length > 0 && <Card title="Your call lists" flush><ul className="divide-y divide-line">{lists.map(l => (
            <li key={l.id} className="flex items-center justify-between gap-3 px-4 py-3"><span className="min-w-0"><span className="block truncate font-medium">{l.name}</span><span className="text-sm text-muted">{l.left} of {l.total} left, due {shortDate(l.due_on)}</span> {l.due_on < inputTime(new Date()).slice(0, 10) && <Badge tone="bad">Late</Badge>}</span>
              <button className="btn" disabled={busy} aria-label={`Call list: ${l.name}`} onClick={() => start({ list: l.id })}>Call these</button></li>))}</ul></Card>}
          <p className="text-sm text-muted">A lead can count in more than one line. It comes up once. Customers who asked not to be called never come up.</p>
        </>}
      </div>
    </Page>
  )
}
