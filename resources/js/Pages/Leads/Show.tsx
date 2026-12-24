import { Head, Link, router } from '@inertiajs/react'
import { FileUp, Pencil, Phone, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { compact, cx, date, inputTime, minutes, MODES, money, plain, shade, shortDate, telLink, useShared, waLink, when, type Lead } from '../../lib'
import { CallForm, Due, LostReason, PaymentForm, TaskForm, userName } from '../../parts/forms'
import LeadForm from '../../parts/LeadForm'
import { PAY_LABEL, PAY_TONE, QUOTE_TONE } from '../../parts/tones'
import { leadSlots, Panels } from '../../slots'
import { Area, Badge, Card, Check, Confirm, Empty, Input, Note, Page, Select, Stars, Tabs } from '../../ui'

const TABS = ['activity', 'details', 'quotes', 'billing', 'tasks', 'files']
const extraTabs = [...new Map(leadSlots.filter(x => x.tab && !TABS.includes(x.tab[0])).map(x => x.tab!))]

export default function Show(p: any) {
  const lead: Lead = p.lead
  const { lookups, user } = useShared()
  const [tab, setTab] = useState(() => { const t = new URLSearchParams(location.search).get('tab'); return t && [...TABS, ...extraTabs.map(x => x[0])].includes(t) ? t : 'activity' })
  const [open, setOpen] = useState<'edit' | 'call' | 'task' | 'pay' | 'delete' | null>(null)
  const [task, setTask] = useState<any>(null)
  const [lost, setLost] = useState<number | null>(null)
  const [note, setNote] = useState('')
  const [kind, setKind] = useState('')
  const opt = { preserveScroll: true, preserveState: true }
  const quick = (data: Record<string, any>) => router.post(`/leads/${lead.id}/quick`, data, { ...opt, onError: e => alert(Object.values(e)[0]) })
  const stage = lookups.stages.find(s => s.id === lead.stage_id)!
  const move = (id: number) => (lookups.stages.find(s => s.id === id)!.kind === 'lost' ? setLost(id) : router.post(`/leads/${lead.id}/stage`, { stage_id: id }, opt))
  const row = (label: string, value: React.ReactNode) => <div><dt className="text-sm text-muted">{label}</dt><dd className="break-words">{value || <span className="text-muted">Not known</span>}</dd></div>
  const place = (end: 'pickup' | 'drop') => {
    const floor = lead[`${end}_floor`]
    return (
      <div><h3 className="font-semibold">{end === 'pickup' ? 'Pickup' : 'Drop'}</h3>
        <p>{[lead[`${end}_address`], lead[`${end}_city`], lead[`${end}_state`] && lookups.states[lead[`${end}_state`]!], lead[`${end}_pincode`]].filter(Boolean).join(', ') || <span className="text-muted">Address not known</span>}</p>
        <p className="text-sm text-muted">{[floor != null && (floor === 0 ? 'Ground floor' : `Floor ${floor}`), lead[`${end}_lift`] != null && (lead[`${end}_lift`] ? 'has lift' : 'no lift'), lead[`${end}_truck_access`] != null && (lead[`${end}_truck_access`] ? 'truck can reach' : 'truck cannot reach')].filter(Boolean).join(', ')}</p></div>
    )
  }
  const acts = p.activities.filter((a: any) => !kind || a.type === kind)

  return (
    <Page back={{ href: '/leads', label: 'Leads' }} title={lead.name} note={<span className="flex flex-wrap items-center gap-x-2.5 gap-y-1">#{lead.number}<a className="link num" href={telLink(lead.phone)}>{lead.phone}</a>{lead.do_not_call && <Badge tone="bad">Do not call</Badge>}{lead.tags?.map(t => <Badge key={t}>{t}</Badge>)}</span>}
      actions={<><button className="btn-primary" onClick={() => setOpen('call')}><Phone size={16} aria-hidden /> Call</button><a className="btn" href={waLink(lead.phone)} target="_blank" rel="noopener">WhatsApp</a><button className="btn" onClick={() => setOpen('edit')}><Pencil size={16} aria-hidden /> Edit</button>
        {user.manage && <button className="btn-icon" aria-label="Delete lead" title="Delete lead" onClick={() => setOpen('delete')}><Trash2 size={18} /></button>}</>}>
      <Head title={lead.name} />
      <div className="mb-4 flex gap-1 overflow-x-auto pb-1" role="group" aria-label="Stage">
        {lookups.stages.map(s => <button key={s.id} aria-pressed={s.id === stage.id} onClick={() => s.id !== stage.id && move(s.id)} className={cx('min-h-10 flex-1 rounded-lg border px-3 text-sm font-semibold whitespace-nowrap', s.id === stage.id ? 'text-white' : 'border-line bg-surface hover:bg-soft')} style={s.id === stage.id ? { background: `color-mix(in srgb, ${s.color} ${shade(s.color)}%, black)`, borderColor: s.color } : undefined}>{s.name}</button>)}
      </div>
      {stage.kind === 'lost' && lead.lost_reason && <Note tone="bad" className="mb-4">Lost: {lead.lost_reason.name}</Note>}
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="min-w-0 space-y-4">
          <Tabs label="Sections" value={tab} onChange={setTab} items={[['activity', 'Activity'], ['details', 'Details'], ['quotes', `Survey and quotes ${p.quotations.length || ''}`], ['billing', 'Job and billing'], ['tasks', `Tasks ${p.tasks.filter((t: any) => t.status === 'pending').length || ''}`], ['files', `Files ${p.files.length || ''}`], ...extraTabs.filter(([k]) => leadSlots.some(x => x.tab?.[0] === k && p.extras[x.name] != null)) as [string, string][]]} />
          {tab === 'activity' && <>
            <Card><form onSubmit={e => { e.preventDefault(); if (note.trim()) router.post(`/leads/${lead.id}/note`, { body: note }, { ...opt, onSuccess: () => setNote('') }) }}><Area aria-label="Note" placeholder="Write a note" rows={2} value={note} onChange={e => setNote(e.target.value)} className="mt-0!" /><div className="mt-2 flex justify-end"><button className="btn-primary" disabled={!note.trim()}>Add note</button></div></form></Card>
            <Card title="Timeline" actions={<Select aria-label="Show" className="mt-0! w-auto!" value={kind} onChange={e => setKind(e.target.value)}><option value="">Everything</option>{[...new Set<string>(p.activities.map((a: any) => a.type))].map(t => <option key={t} value={t}>{plain(t)}</option>)}</Select>} flush>
              <ol className="divide-y divide-line">{acts.map((a: any) => <li key={a.id} className="px-4 py-2.5"><p className="break-words whitespace-pre-line">{a.body}</p><p className="text-sm text-muted">{plain(a.type)}, {a.user?.name ?? 'Packo'}, {when(a.created_at)}</p></li>)}</ol>
            </Card></>}
          {tab === 'details' && <Card><div className="grid gap-5 sm:grid-cols-2">{place('pickup')}{place('drop')}</div>
            <dl className="mt-5 grid gap-4 border-t border-line pt-5 sm:grid-cols-3">{row('Move type', plain(lead.move_type))}{row('Size', lead.home_size)}{row('Move date', [date(lead.move_date), date(lead.move_date_to)].filter(Boolean).join(' to '))}{row('Email', lead.email)}{row('Other phone', lead.alt_phone)}{row('Company', lead.company_name)}
              {lookups.fields.map(f => <div key={f.id}>{row(f.label, f.type === 'yesno' ? (lead.custom?.[f.id] == null ? '' : +lead.custom[f.id] ? 'Yes' : 'No') : f.type === 'date' ? date(lead.custom?.[f.id]) : lead.custom?.[f.id])}</div>)}</dl>
            {lead.requirements && <p className="mt-5 border-t border-line pt-5 whitespace-pre-line">{lead.requirements}</p>}</Card>}
          {tab === 'quotes' && <>
            <Card title="Surveys" actions={<button className="btn" onClick={() => router.post(`/leads/${lead.id}/surveys`, { mode: 'visit', surveyor_id: lookups.users.find(u => u.id === lead.owner_id && u.active)?.id ?? null })}><Plus size={16} aria-hidden /> New survey</button>} flush>
              {p.surveys.length ? <ul className="divide-y divide-line">{p.surveys.map((s: any) => <li key={s.id}><Link href={`/surveys/${s.id}`} className="flex justify-between gap-3 px-4 py-3 hover:bg-soft"><span><span className="font-medium">{{ visit: 'Home visit', video: 'Video call', photos: 'From photos' }[s.mode as string]}</span><span className="block text-sm text-muted">{s.scheduled_at ? when(s.scheduled_at) : 'No time set'}{s.surveyor && `, ${s.surveyor.name}`}</span></span><span className="text-right"><Badge tone={s.status === 'done' ? 'good' : 'plain'}>{plain(s.status)}</Badge><span className="num mt-1 block text-sm text-muted">{s.total_cft} CFT, {s.items_count} lines</span></span></Link></li>)}</ul> : <Empty title="No survey yet">List the items to work out the volume and price.</Empty>}
            </Card>
            <Card title="Quotations" actions={<Link className="btn" href={`/leads/${lead.id}/quotations/new`}><Plus size={16} aria-hidden /> New quotation</Link>} flush>
              {p.quotations.length ? <ul className="divide-y divide-line">{p.quotations.map((q: any) => { const st = q.expired ? 'expired' : q.status; return <li key={q.id}><Link href={`/quotations/${q.id}`} className="flex justify-between gap-3 px-4 py-3 hover:bg-soft"><span><span className="font-medium">{q.label}</span><span className="block text-sm text-muted">{date(q.issue_date)}{q.viewed_at && `, opened ${when(q.viewed_at)}`}</span></span><span className="text-right"><span className="num font-semibold">{money(q.total_paise)}</span><span className="mt-1 block"><Badge tone={QUOTE_TONE[st]}>{plain(st)}</Badge></span></span></Link></li> })}</ul> : <Empty title="No quotation yet" />}
            </Card></>}
          {tab === 'billing' && <>
            <Card title="Jobs" actions={!p.jobs.some((j: any) => j.status !== 'cancelled') && <button className="btn" onClick={() => router.post(`/leads/${lead.id}/jobs`)}>Book without a quotation</button>} flush>
              {p.jobs.length ? <ul className="divide-y divide-line">{p.jobs.map((j: any) => <li key={j.id}><Link href={`/jobs/${j.id}`} className="flex justify-between gap-3 px-4 py-3 hover:bg-soft"><span className="font-medium">{j.number}<span className="block text-sm font-normal text-muted">{j.loading_date ? `Loading ${date(j.loading_date)}` : 'No loading date'}</span></span><Badge tone="info">{plain(j.status)}</Badge></Link></li>)}</ul> : <Empty title="Not booked yet">A job starts by itself when the quotation is accepted.</Empty>}
            </Card>
            <Card title="Invoices" actions={<button className="btn" onClick={() => router.post(`/leads/${lead.id}/invoices`)}><Plus size={16} aria-hidden /> New invoice</button>} flush>
              {p.invoices.length ? <ul className="divide-y divide-line">{p.invoices.map((i: any) => <li key={i.id}><Link href={`/invoices/${i.id}`} className="flex justify-between gap-3 px-4 py-3 hover:bg-soft"><span className="font-medium">{i.number ?? 'Draft'}{i.type === 'credit_note' && ' (credit note)'}<span className="block text-sm font-normal text-muted">{date(i.issue_date)}</span></span><span className="text-right"><span className="num font-semibold">{money(i.total_paise)}</span><span className="mt-1 block"><Badge tone={PAY_TONE[i.pay_status]}>{PAY_LABEL[i.pay_status]}</Badge></span></span></Link></li>)}</ul> : <Empty title="No invoice yet" />}
            </Card>
            <Card title="Payments" actions={<button className="btn" onClick={() => setOpen('pay')}><Plus size={16} aria-hidden /> {user.manage && p.unallocated > 0 ? 'Record advance or refund' : 'Record advance'}</button>} flush>
              {p.unallocated > 0 && <p className="px-4 pb-2 text-muted">{money(p.unallocated)} is not matched to an invoice yet.</p>}
              {p.payments.length ? <ul className="divide-y divide-line">{p.payments.map((x: any) => <li key={x.id} className="flex justify-between gap-3 px-4 py-3"><span><a className="link" href={`/payments/${x.id}/pdf`} target="_blank" rel="noopener">{x.number}</a><span className="block text-sm text-muted">{date(x.received_on)}, {MODES[x.mode]}</span></span><span className="text-right"><span className={cx('num font-semibold', x.voided_at && 'line-through')}>{x.kind === 'refund' && '-'}{money(x.amount_paise)}</span>{x.voided_at ? <span className="block"><Badge tone="bad">Cancelled</Badge></span> : x.kind === 'refund' && <span className="block text-sm text-muted">Refund</span>}</span></li>)}</ul> : <Empty title="No money received yet" />}
            </Card></>}
          {tab === 'tasks' && <Card title="Tasks" actions={<button className="btn" onClick={() => setOpen('task')}><Plus size={16} aria-hidden /> New task</button>} flush>
            {p.tasks.length ? <ul className="divide-y divide-line">{p.tasks.map((t: any) => <li key={t.id} className="flex items-start gap-3 px-4 py-3"><input type="checkbox" className="mt-1 size-4.5 accent-brand" aria-label={`Done: ${t.title}`} checked={t.status === 'done'} onChange={e => router.put(`/tasks/${t.id}`, { status: e.target.checked ? 'done' : 'pending' }, opt)} /><button className="flex-1 text-left" onClick={() => setTask(t)}><span className={cx('font-medium', t.status !== 'pending' && 'text-muted line-through')}>{t.title}</span> {t.status === 'pending' && <Due at={t.due_at} />}<span className="block text-sm text-muted">{when(t.due_at)}, {t.assignee?.name}</span></button></li>)}</ul> : <Empty title="No tasks for this lead" />}
          </Card>}
          {tab === 'files' && <Card title="Photos and documents" actions={<label className="btn cursor-pointer"><FileUp size={16} aria-hidden /> Add files<input type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" className="sr-only" onChange={e => { if (e.target.files?.length) router.post(`/leads/${lead.id}/files`, { files: [...e.target.files] }, { ...opt, forceFormData: true, onError: er => alert(Object.values(er)[0]) }); e.target.value = '' }} /></label>}>
            {p.files.length ? <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4">{p.files.map((f: any) => <li key={f.id} className="rounded-lg border border-line p-1.5"><a href={`/files/${f.id}`} target="_blank" rel="noopener" className="block">{f.mime.startsWith('image/') ? <img src={`/files/${f.id}`} alt={f.name} loading="lazy" className="aspect-square w-full rounded-md object-cover" /> : <span className="grid aspect-square place-items-center rounded-md bg-soft font-semibold">PDF</span>}<span className="mt-1 block truncate text-sm">{f.name}</span></a><button className="text-sm text-bad" onClick={() => confirm(`Remove ${f.name}?`) && router.delete(`/files/${f.id}`, opt)}>Remove</button></li>)}</ul> : <Empty title="No files yet">Add photos of the household items, or a PDF. Up to 15 MB each.</Empty>}
          </Card>}
          <Panels slots={leadSlots.filter(x => x.tab?.[0] === tab)} extras={p.extras} record={lead} />
        </div>
        <aside className="space-y-4">
          <Card title="Next follow-up"><Input type="datetime-local" aria-label="Next follow-up" className="mt-0!" key={lead.next_follow_up_at} defaultValue={inputTime(lead.next_follow_up_at)} onBlur={e => !e.target.validity.badInput && e.target.value !== inputTime(lead.next_follow_up_at) && quick({ next_follow_up_at: e.target.value || null })} />{lead.next_follow_up_at && <p className="mt-2">{when(lead.next_follow_up_at)} <Due at={lead.next_follow_up_at} /></p>}</Card>
          <Card title="Lead"><dl className="space-y-3">
            <div><dt className="text-sm text-muted">Owner</dt><dd>{user.manage ? <Select aria-label="Owner" value={lead.owner_id ?? ''} onChange={e => router.post(`/leads/${lead.id}/owner`, { owner_id: e.target.value || null }, opt)}><option value="">No owner</option>{lookups.users.filter(u => u.active || u.id === lead.owner_id).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select> : userName(lookups.users, lead.owner_id)}</dd></div>
            {row('Move', [lead.pickup_city, lead.drop_city].filter(Boolean).join(' to '))}{row('Date and size', [shortDate(lead.move_date), lead.home_size].filter(Boolean).join(', '))}{row('Value', lead.value_paise ? compact(lead.value_paise) : '')}{row('Source', lookups.sources.find(s => s.id === lead.source_id)?.name)}
            <div><dt className="text-sm text-muted">Rating</dt><dd className="-ml-1"><Stars value={lead.rating} onChange={n => quick({ rating: n })} /></dd></div>
          </dl><Check label="Do not call" checked={lead.do_not_call} onChange={e => quick({ do_not_call: e.target.checked })} className="mt-2" /></Card>
          <Card title={`Lead score: ${p.score.value} of 100`}><ul className="space-y-1.5 text-sm">{p.score.parts.map((x: any) => <li key={x.label} className={cx('flex justify-between gap-2', !x.met && 'text-muted')}><span>{x.label}</span><span className="num">{x.met ? `+${x.points}` : '0'}</span></li>)}</ul></Card>
          {p.calls.length > 0 && <Card title="Calls" flush><ul className="divide-y divide-line">{p.calls.slice(0, 6).map((c: any) => <li key={c.id} className="px-4 py-2 text-sm">{plain(c.outcome)}{c.result && `, ${plain(c.result).toLowerCase()}`}{c.duration_sec > 0 && `, ${minutes(c.duration_sec)}`}<span className="block text-muted">{c.user?.name}, {when(c.started_at)}</span></li>)}</ul></Card>}
          <Panels slots={leadSlots.filter(x => !x.tab)} extras={p.extras} record={lead} />
        </aside>
      </div>
      {open === 'edit' && <LeadForm lead={lead} onClose={() => setOpen(null)} />}
      {open === 'call' && <CallForm lead={lead} onClose={() => setOpen(null)} />}
      {open === 'task' && <TaskForm leadId={lead.id} onClose={() => setOpen(null)} />}
      {task && <TaskForm task={task} onClose={() => setTask(null)} />}
      {open === 'pay' && <PaymentForm leadId={lead.id} unallocated={p.unallocated} onClose={() => setOpen(null)} />}
      {open === 'delete' && <Confirm title="Delete this lead?" text="The lead and its history disappear from every list." action="Delete lead" onClose={() => setOpen(null)} onYes={() => { setOpen(null); router.delete(`/leads/${lead.id}`) }} />}
      {lost && <LostReason onClose={() => setLost(null)} onPick={id => { router.post(`/leads/${lead.id}/stage`, { stage_id: lost, lost_reason_id: id }, opt); setLost(null) }} />}
    </Page>
  )
}
