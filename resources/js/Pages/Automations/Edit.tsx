import { Head, router, useForm } from '@inertiajs/react'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { HOME_SIZES, plain, useShared } from '../../lib'
import { fillText, type Template } from '../../parts/Chat'
import { Area, Card, Check, Confirm, Field, Input, Money, Note, Page, Select } from '../../ui'

type Step = { do: string; [key: string]: any }
type Condition = { field: string; op: string; value: any }
interface Automation { id?: number; name: string; trigger: string; settings: Record<string, any>; conditions: Condition[]; steps: Step[]; stops: string[]; repeats: boolean; active: boolean }
interface Props { automation: (Omit<Automation, 'settings'> & { id: number; settings: Record<string, any> | null }) | null; triggers: Record<string, string>; timed: string[]; words: Record<string, string>; jobStatuses: string[]; whatsapp: boolean; email: boolean; templates: (Pick<Template, 'text' | 'slots'> & { name: string; ready: boolean })[] }

const STEPS: Record<string, [label: string, start: () => Step]> = {
  task: ['Make a task', () => ({ do: 'task', title: '', type: 'Call', priority: 'high', hours: 1, user: 'owner' })],
  tell: ['Tell a team member', () => ({ do: 'tell', title: '', user: '' })],
  whatsapp: ['Send a WhatsApp template', () => ({ do: 'whatsapp', template: '', values: ['{name}'] })],
  email: ['Send an email', () => ({ do: 'email', subject: '', body: '' })],
  wait: ['Wait', () => ({ do: 'wait', amount: 1, unit: 'days' })],
  assign: ['Give the lead to someone', () => ({ do: 'assign', user: 'next' })],
  stage: ['Move the lead to a stage', () => ({ do: 'stage', stage_id: '', lost_reason_id: '' })],
  tag: ['Add a tag', () => ({ do: 'tag', tag: '' })],
}
const YES_NO: [string, string][] = [['yes', 'Yes'], ['no', 'No']]
const MOVES: [string, string][] = [['home', 'Home'], ['office', 'Office'], ['vehicle', 'Vehicle'], ['storage', 'Storage'], ['other', 'Other']]
const CONDITIONS: Record<string, string> = { source_id: 'Source', stage_id: 'Stage', owner_id: 'Owner', move_type: 'Kind of move', home_size: 'Home size', pickup_city: 'Pickup city', drop_city: 'Drop city', tag: 'Tag', value_paise: 'Value', rating: 'Rating', booked: 'Is booked', email: 'Has an email address', move_date: 'Has a moving date', owner: 'Has an owner' }
const YES = ['booked', 'email', 'move_date', 'owner']
const NUMBERS = ['value_paise', 'rating']

export default function Edit({ automation, triggers, timed, words, jobStatuses, whatsapp, email, templates }: Props) {
  const { lookups } = useShared()
  const [deleting, setDeleting] = useState(false)
  const { id, ...saved } = automation ?? { id: undefined, name: '', trigger: 'lead_created', settings: {}, conditions: [], steps: [STEPS.task[1]()], stops: ['booked', 'lost'], repeats: false, active: false }
  const f = useForm<Omit<Automation, 'id'>>({ ...saved, settings: saved.settings && !Array.isArray(saved.settings) ? saved.settings : {} })
  const d = f.data
  const errors = f.errors as Record<string, string>
  const people = lookups.users.filter(u => u.active)
  const setting = (k: string, v: any) => f.setData('settings', { ...d.settings, [k]: v })
  const step = (i: number, p: Record<string, any>) => f.setData('steps', d.steps.map((s, n) => (n === i ? { ...s, ...p } : s)))
  const move = (i: number, by: number) => { const next = [...d.steps]; const [x] = next.splice(i, 1); next.splice(i + by, 0, x); f.setData('steps', next) }
  const condition = (i: number, p: Partial<Condition>) => f.setData('conditions', d.conditions.map((c, n) => (n === i ? { ...c, ...p } : c)))
  const pick = (field: string): Partial<Condition> => ({ field, op: NUMBERS.includes(field) ? 'at_least' : 'is', value: YES.includes(field) ? 'yes' : field === 'value_paise' ? 0 : '' })
  const choices = (field: string): [string | number, string][] | null => YES.includes(field) ? YES_NO : field === 'source_id' ? lookups.sources.map(s => [s.id, s.name]) : field === 'stage_id' ? lookups.stages.map(s => [s.id, s.name]) : field === 'owner_id' ? people.map(u => [u.id, u.name]) : field === 'move_type' ? MOVES : field === 'home_size' ? HOME_SIZES.map(s => [s, s]) : null
  const save = () => { id ? f.put(`/automations/${id}`, { preserveScroll: true }) : f.post('/automations', { preserveScroll: true }) }

  const text = (i: number, k: string, label: string, hint?: ReactNode, area?: boolean, more: Record<string, any> = {}) => <Field label={label} hint={hint} className="sm:col-span-2" error={errors[`steps.${i}.${k}`]}>{area ? <Area rows={6} value={d.steps[i][k]} onChange={e => step(i, { [k]: e.target.value })} /> : <Input {...more} value={d.steps[i][k]} onChange={e => step(i, { [k]: e.target.value })} />}</Field>
  const person = (i: number, label: string, first: [string, string][]) => <Field label={label} error={errors[`steps.${i}.user`]}><Select value={d.steps[i].user} onChange={e => step(i, { user: e.target.value })}><option value="" disabled>Choose</option>{first.map(([v, l]) => <option key={v} value={v}>{l}</option>)}{people.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>
  const number = (i: number, k: string, label: string) => <Field label={label} error={errors[`steps.${i}.${k}`]}><Input type="number" min={0} value={d.steps[i][k]} onChange={e => step(i, { [k]: e.target.value })} /></Field>
  const parts = (s: Step, i: number): ReactNode => {
    switch (s.do) {
      case 'wait': return <>{number(i, 'amount', 'How long')}<Field label="Unit" hint="After hours or days, Packo goes on between 9 am and 8 pm."><Select value={s.unit} onChange={e => step(i, { unit: e.target.value })}><option value="minutes">Minutes</option><option value="hours">Hours</option><option value="days">Days</option></Select></Field></>
      case 'task': return <>{text(i, 'title', 'Task')}{person(i, 'For', [['owner', 'Owner of the lead']])}{number(i, 'hours', 'Due after how many hours')}
        <Field label="Type"><Select value={s.type} onChange={e => step(i, { type: e.target.value })}>{[...new Set([...lookups.taskTypes, s.type])].map(t => <option key={t}>{t}</option>)}</Select></Field>
        <Field label="Priority"><Select value={s.priority} onChange={e => step(i, { priority: e.target.value })}>{['low', 'medium', 'high', 'urgent'].map(p => <option key={p} value={p}>{plain(p)}</option>)}</Select></Field></>
      case 'tell': return <>{text(i, 'title', 'What to say', 'It appears in their tasks at once.')}{person(i, 'Who', [['owner', 'Owner of the lead']])}</>
      case 'whatsapp': {
        const t = templates.find(x => x.name === s.template), gaps = t?.slots.filter(x => x.part === 'body') ?? []
        return <>{!whatsapp && <Note tone="warn" className="sm:col-span-2">WhatsApp is not connected yet. Until then this step is left out.</Note>}
          <Field label="Template" className="sm:col-span-2" error={errors[`steps.${i}.template`]}><Select value={s.template} onChange={e => step(i, { template: e.target.value })}><option value="" disabled>Choose</option>{s.template && !t && <option value={s.template}>{s.template} (cannot be sent now)</option>}{templates.map(x => <option key={x.name} value={x.name}>{x.name}</option>)}</Select></Field>
          {t && <p className="rounded-xl bg-accent-soft px-3 py-2 break-words whitespace-pre-line sm:col-span-2">{fillText(t)}</p>}
          {(!t || gaps.length > 0) && <Field className="sm:col-span-2" label="What goes in the gaps of the template, one on each line" hint={t && `${gaps.length === 1 ? '1 gap' : `${gaps.length} gaps, in this order`}: ${gaps.map(x => x.example ? `${x.says}, for example ${x.example}` : x.says).join('; ')}.${t.ready ? ' Leave this empty to fill them in as set up on the Templates page.' : ''}`} error={Object.entries(errors).find(([k]) => k.startsWith(`steps.${i}.values`))?.[1]}><Area value={(s.values ?? []).join('\n')} onChange={e => step(i, { values: e.target.value === '' ? [] : e.target.value.split('\n') })} /></Field>}</>
      }
      case 'email': return <>{!email && <Note tone="warn" className="sm:col-span-2">Email is not connected yet. Until then this step is left out.</Note>}{text(i, 'subject', 'Subject')}{text(i, 'body', 'Message', undefined, true)}</>
      case 'assign': return person(i, 'Who', [['next', 'The next person in turn']])
      case 'stage': return <><Field label="Stage" error={errors[`steps.${i}.stage_id`]}><Select value={s.stage_id} onChange={e => step(i, { stage_id: e.target.value })}><option value="" disabled>Choose</option>{lookups.stages.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></Field>
        {lookups.stages.find(x => x.id === Number(s.stage_id))?.kind === 'lost' && <Field label="Why lost" error={errors[`steps.${i}.lost_reason_id`]}><Select value={s.lost_reason_id ?? ''} onChange={e => step(i, { lost_reason_id: e.target.value })}><option value="" disabled>Choose</option>{lookups.lostReasons.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></Field>}</>
      default: return text(i, 'tag', 'Tag')
    }
  }

  return (
    <Page title={id ? d.name || 'Automation' : 'New automation'} back={{ href: '/automations', label: 'Automations' }} actions={<>{id && <button className="btn" onClick={() => setDeleting(true)}><Trash2 size={16} aria-hidden /> Delete</button>}<button className="btn-primary" disabled={f.processing} onClick={save}>Save</button></>}>
      <Head title={id ? 'Edit automation' : 'New automation'} />
      <div className="mx-auto max-w-3xl space-y-4">
        {Object.keys(errors).length > 0 && <Note tone="bad"><span role="alert">{errors.steps ?? 'Something is missing. Look for the red text below.'}</span></Note>}
        <Card><div className="grid gap-3 sm:grid-cols-2"><Field label="Name" className="sm:col-span-2" error={errors.name}><Input value={d.name} onChange={e => f.setData('name', e.target.value)} placeholder="For example: Follow up after a quotation" /></Field></div>
          <Check className="mt-2" label="Switched on" checked={d.active} onChange={e => f.setData('active', e.target.checked)} /><p className="text-sm text-muted">It works only for things that happen after you switch it on.</p></Card>

        <Card title="When"><div className="grid gap-3 sm:grid-cols-2">
          <Field label="This happens" error={errors.trigger}><Select value={d.trigger} onChange={e => f.setData('trigger', e.target.value)}>{Object.entries(triggers).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
          {d.trigger === 'stage_changed' && <Field label="Which stage" error={errors['settings.stage_id']}><Select value={d.settings.stage_id ?? ''} onChange={e => setting('stage_id', e.target.value)}><option value="">Any stage</option>{lookups.stages.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field>}
          {d.trigger === 'job_status' && <Field label="Which status"><Select value={d.settings.status ?? ''} onChange={e => setting('status', e.target.value)}><option value="">Any status</option>{jobStatuses.map(s => <option key={s} value={s}>{plain(s)}</option>)}</Select></Field>}
          {d.trigger === 'feedback' && <Field label="Which rating"><Select value={d.settings.rating ?? ''} onChange={e => setting('rating', e.target.value)}><option value="">Any rating</option>{[1, 2, 3, 4].map(n => <option key={n} value={n}>{n === 1 ? 'Only 1 of 5' : `${n} of 5 or lower`}</option>)}</Select></Field>}
          {['move_date', 'no_activity'].includes(d.trigger) && <Field label="How many days" error={errors['settings.days']}><Input type="number" min={1} value={d.settings.days ?? ''} onChange={e => setting('days', e.target.value)} /></Field>}
          {d.trigger === 'follow_up_missed' && <Field label="How many hours late" error={errors['settings.hours']}><Input type="number" min={0} value={d.settings.hours ?? ''} onChange={e => setting('hours', e.target.value)} /></Field>}
          <Field label="For the same lead"><Select value={d.repeats ? '1' : '0'} onChange={e => f.setData('repeats', e.target.value === '1')}><option value="0">Only the first time</option><option value="1">Every time it happens</option></Select></Field>
        </div>{timed.includes(d.trigger) && <p className="mt-2 text-sm text-muted">Packo looks for this every 10 minutes between 9 am and 8 pm.</p>}</Card>

        <Card title="Only if" actions={<button type="button" className="btn" disabled={d.conditions.length >= 10} onClick={() => f.setData('conditions', [...d.conditions, pick('source_id') as Condition])}><Plus size={16} aria-hidden /> Add a condition</button>}>
          {d.conditions.length ? <ul className="space-y-3">{d.conditions.map((c, i) => { const list = choices(c.field); return <li key={i}><div className="flex flex-wrap items-center gap-2">
            <Select aria-label="Lead detail" className="mt-0! w-auto! flex-1 basis-36" value={c.field} onChange={e => condition(i, pick(e.target.value))}>{Object.entries(CONDITIONS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
            {!YES.includes(c.field) && <Select aria-label="Comparison" className="mt-0! w-auto!" value={c.op} onChange={e => condition(i, { op: e.target.value })}>{NUMBERS.includes(c.field) ? <><option value="at_least">is at least</option><option value="at_most">is at most</option></> : <><option value="is">is</option><option value="is_not">is not</option></>}</Select>}
            {list ? <Select aria-label="Value" className="mt-0! w-auto! flex-1 basis-36" value={c.value} onChange={e => condition(i, { value: e.target.value })}><option value="" disabled>Choose</option>{list.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</Select>
              : c.field === 'value_paise' ? <Money aria-label="Value in rupees" className="mt-0! w-32!" value={Number(c.value) || 0} onChange={v => condition(i, { value: v })} /> : <Input aria-label="Value" className="mt-0! w-auto! flex-1 basis-36" type={c.field === 'rating' ? 'number' : 'text'} value={c.value} onChange={e => condition(i, { value: e.target.value })} />}
            <button type="button" className="btn-icon" aria-label="Remove this condition" onClick={() => f.setData('conditions', d.conditions.filter((_, n) => n !== i))}><Trash2 size={18} /></button></div>
            {errors[`conditions.${i}.value`] && <p role="alert" className="mt-1 text-sm text-bad">{errors[`conditions.${i}.value`]}</p>}</li> })}</ul> : <p className="text-muted">No conditions: it works for every lead.</p>}
          {d.conditions.length > 1 && <p className="mt-2 text-sm text-muted">All of them must be true.</p>}
        </Card>

        <Card title="Then, in this order">
          <ol className="space-y-3">{d.steps.map((s, i) => <li key={i} className="rounded-lg border border-line p-3">
            <div className="mb-2 flex items-center justify-between gap-2"><h3 className="font-semibold">{i + 1}. {STEPS[s.do]?.[0]}</h3><span className="flex shrink-0"><button type="button" className="btn-icon" aria-label={`Move step ${i + 1} up`} disabled={!i} onClick={() => move(i, -1)}><ArrowUp size={18} /></button><button type="button" className="btn-icon" aria-label={`Move step ${i + 1} down`} disabled={i === d.steps.length - 1} onClick={() => move(i, 1)}><ArrowDown size={18} /></button>
              <button type="button" className="btn-icon" aria-label={`Remove step ${i + 1}`} onClick={() => f.setData('steps', d.steps.filter((_, n) => n !== i))}><Trash2 size={18} /></button></span></div>
            <div className="grid gap-3 sm:grid-cols-2">{parts(s, i)}</div></li>)}</ol>
          <Select aria-label="Add a step" className={d.steps.length ? 'mt-3' : 'mt-0!'} value="" onChange={e => e.target.value && f.setData('steps', [...d.steps, STEPS[e.target.value][1]()])}><option value="">Add a step</option>{Object.entries(STEPS).map(([k, [l]]) => <option key={k} value={k}>{l}</option>)}</Select>
          <p className="mt-3 text-sm text-muted">In tasks and messages you can write {Object.entries(words).map(([k, l], i) => <span key={k}>{i > 0 && ', '}<code className="rounded bg-soft px-1">{`{${k}}`}</code> ({l.toLowerCase()})</span>)}.</p>
        </Card>

        <Card title="Stop early when"><div>{([['booked', 'the lead is booked'], ['lost', 'the lead is lost'], ['replied', 'the customer writes on WhatsApp']] as const).map(([k, l]) => <Check key={k} label={l} checked={d.stops.includes(k)} onChange={e => f.setData('stops', e.target.checked ? [...d.stops, k] : d.stops.filter(x => x !== k))} />)}</div><p className="text-sm text-muted">Steps that are still to come are then left out. Deleting the lead or switching this off always stops it.</p></Card>
        <div className="flex justify-end"><button className="btn-primary" disabled={f.processing} onClick={save}>Save</button></div>
      </div>
      {deleting && <Confirm title="Delete this automation?" text="It stops at once, and the list of what it did is deleted too. Tasks and messages it made stay." action="Delete automation" onClose={() => setDeleting(false)} onYes={() => router.delete(`/automations/${id}`)} />}
    </Page>
  )
}
