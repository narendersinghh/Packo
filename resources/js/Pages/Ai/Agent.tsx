import { Head, Link, useForm } from '@inertiajs/react'
import { useShared } from '../../lib'
import { AiPages, AiProblem, NeedsWhatsApp } from '../../parts/ai'
import { Area, Badge, Card, Check, Field, Input, Note, Page, Select } from '../../ui'

const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
interface Agent { active: boolean; mode: string; hours: string; days: number[]; opens: string; closes: string; max_replies: number; facts: string; handover_text: string }

export default function AgentPage({ agent, standard, problem, whatsapp, waiting, flow }: { agent: Agent; standard: { handover: string; introduction: string }; problem: string | null; whatsapp: boolean; waiting: number; flow: { id: number; name: string } | null }) {
  const { user } = useShared()
  const f = useForm({ ...agent, days: agent.days ?? [] })
  const locked = !user.admin
  return (
    <Page title="AI" note="The WhatsApp agent asks new customers about their move and saves the answers on the lead. It never gives a price and never books." actions={waiting > 0 && <Link className="btn" href="/replies">{waiting} {waiting === 1 ? 'reply is' : 'replies are'} waiting</Link>}>
      <Head title="WhatsApp AI agent" />
      <AiPages at="/ai" />
      <NeedsWhatsApp connected={whatsapp} />
      <AiProblem text={problem} className="mb-4" />
      {agent.active && flow && <Note className="mb-4">The bot flow <Link className="font-semibold underline" href={`/bots/${flow.id}`}>{flow.name}</Link> answers new customers first. The agent answers only in chats where someone presses "Let the AI answer".</Note>}
      {locked && <Note className="mb-4">Only an admin can change these settings.</Note>}
      <form onSubmit={e => { e.preventDefault(); f.post('/ai/agent', { preserveScroll: true }) }}>
        <fieldset disabled={locked} className="grid min-w-0 items-start gap-4 lg:grid-cols-2">
          <div className="min-w-0 space-y-4">
            <Card title="How it works" actions={<Badge tone={agent.active ? 'good' : 'plain'}>{agent.active ? 'On' : 'Off'}</Badge>}>
              <div className="space-y-4">
                <Check label="Agent switched on" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />
                <Field label="Who sends the answers" hint={f.data.mode === 'auto' ? 'Customers get the answers at once. Try it with suggestions first.' : 'Each answer waits under Suggested replies until a person sends it.'}>
                  <Select value={f.data.mode} onChange={e => f.setData('mode', e.target.value)}><option value="suggest">A person approves each message</option><option value="auto">The agent sends by itself</option></Select></Field>
                <Field label="When it answers"><Select value={f.data.hours} onChange={e => f.setData('hours', e.target.value)}><option value="always">Always</option><option value="open">Only in office hours</option><option value="closed">Only outside office hours</option></Select></Field>
                {f.data.hours !== 'always' && <><div className="grid grid-cols-2 gap-3"><Field label="Office opens" error={f.errors.opens}><Input type="time" value={f.data.opens} onChange={e => f.setData('opens', e.target.value)} /></Field><Field label="Office closes" error={f.errors.closes}><Input type="time" value={f.data.closes} onChange={e => f.setData('closes', e.target.value)} /></Field></div>
                  <div role="group" aria-label="Office days" className="flex flex-wrap gap-x-4">{DAYS.map((d, i) => <Check key={d} label={d} checked={f.data.days.includes(i + 1)} onChange={e => f.setData('days', e.target.checked ? [...f.data.days, i + 1].sort() : f.data.days.filter(x => x !== i + 1))} />)}</div></>}
                <Field label="Most answers in one chat" error={f.errors.max_replies} hint="After this many, a person takes over."><Input type="number" min={1} max={50} value={f.data.max_replies} onChange={e => f.setData('max_replies', +e.target.value)} /></Field>
                <Field label="What customers read when a person takes over" error={f.errors.handover_text} hint="Used when the agent sends by itself. Do not mention a price or a time."><Area rows={2} maxLength={300} placeholder={standard.handover} value={f.data.handover_text} onChange={e => f.setData('handover_text', e.target.value)} /></Field>
              </div>
            </Card>
            <Card title="Fixed rules">
              <ul className="list-disc space-y-1.5 pl-5">
                <li>The first answer begins with: "{standard.introduction}"</li>
                <li>A question about a price or a discount, a complaint, or a wish to talk to someone always goes to a person, with a task.</li>
                <li>Packo checks every answer. If it could be read as a price or a booking, it is not sent and a person takes over.</li>
                <li>It answers in English, Hindi and Hinglish. Other languages go to a person.</li>
                <li>It never changes something a person typed on the lead.</li>
                <li>It stops as soon as a person writes in the chat.</li>
              </ul>
            </Card>
          </div>
          <Card title="Company facts">
            <Field label="What the agent may tell customers" error={f.errors.facts} hint="It answers questions only from this text. Do not write prices here; the agent is not allowed to use them.">
              <Area rows={20} maxLength={12000} value={f.data.facts} onChange={e => f.setData('facts', e.target.value)} placeholder={'Cities we serve:\nOffice address and hours:\nWhat we pack with:\nVehicles we can carry:\nThings we do not carry:\nHow a survey works:\nWhat happens if something is damaged:'} /></Field>
          </Card>
        </fieldset>
        {!locked && <div className="mt-4"><button className="btn-primary" disabled={f.processing}>Save settings</button></div>}
      </form>
    </Page>
  )
}
