import { Head } from '@inertiajs/react'
import { minutes, money, PERIODS, useShared } from '../../lib'
import { userName } from '../../parts/forms'
import { Bars, Card, Empty, go, Page, Select, Table } from '../../ui'

const pct = (a: number, b: number) => (b ? `${Math.round((a / b) * 100)}%` : '')
const Stat = ({ label, value, note }: { label: string; value: string | number; note?: string }) => <div className="card p-4"><p className="text-sm text-muted">{label}</p><p className="num mt-1 text-2xl font-bold">{value}</p>{note && <p className="text-sm text-muted">{note}</p>}</div>
const SENDERS: Record<string, string> = { person: 'Your team', bot: 'Bot', ai: 'AI', campaign: 'Campaigns', automation: 'Automations', system: 'Packo, such as quotations' }

export default function Report({ period, people, totals: t }: { period: string; people: any[]; totals: any }) {
  const { lookups } = useShared()
  return (
    <Page title="WhatsApp report" back={{ href: '/inbox', label: 'Inbox' }} actions={<Select aria-label="Period" className="mt-0! w-auto!" value={period} onChange={e => go({ period: e.target.value })}>{PERIODS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>}>
      <Head title="WhatsApp report" />
      <div className="space-y-4">
        {t && <div className="grid grid-cols-2 gap-3 lg:grid-cols-5"><Stat label="Received" value={t.received} note={`from ${t.chats} customers`} /><Stat label="Sent" value={t.sent} /><Stat label="Read" value={pct(t.read, t.sent) || 0} note={`${pct(t.delivered, t.sent) || '0%'} delivered`} /><Stat label="Not delivered" value={t.failed} />
          <Stat label="Cost at Meta" value={t.cost == null ? 'No price' : money(t.cost)} note={t.cost == null ? 'Enter prices under Campaigns' : 'before tax'} /></div>}
        <Card title="By person" flush>{people.length ? <Table head={<><th className="th">Person</th><th className="th text-right">Messages</th><th className="th text-right">Customers</th><th className="th text-right">Replies</th><th className="th text-right">Average time to reply</th><th className="th text-right">Within 15 minutes</th></>}>
          {people.map(p => <tr key={p.user_id ?? 0}><td className="td font-medium">{userName(lookups.users, p.user_id)}</td><td className="td num text-right">{p.messages}</td><td className="td num text-right">{p.chats}</td><td className="td num text-right">{p.replies}</td><td className="td num text-right whitespace-nowrap">{p.wait == null ? '' : minutes(p.wait)}</td><td className="td num text-right">{pct(p.fast, p.replies)}</td></tr>)}</Table> : <Empty title="No messages in this period" />}
          <p className="px-4 py-3 text-sm text-muted">Time to reply runs from the customer's first unanswered message to the first reply by a person, day and night. Questions that the bot or AI answered do not count.</p></Card>
        {t && t.sent > 0 && <Card title="Who sent the messages"><Bars rows={Object.entries(t.senders as Record<string, number>).map(([k, v]) => ({ label: SENDERS[k] ?? k, value: v })).sort((a, b) => b.value - a.value)} /></Card>}
      </div>
    </Page>
  )
}
