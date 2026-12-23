import { Head, Link } from '@inertiajs/react'
import { when, type Paged } from '../../lib'
import { AiPages, savedText } from '../../parts/ai'
import { Badge, Card, Empty, go, Page, Pager, Select, type Tone } from '../../ui'

const STATUS: Record<string, [string, Tone]> = { sent: ['Sent', 'good'], waiting: ['Waiting for approval', 'warn'], handed: ['Given to a person', 'info'], dismissed: ['Not sent', 'plain'], replaced: ['Replaced', 'plain'], failed: ['Failed', 'bad'], working: ['Working', 'plain'], sending: ['Sending', 'plain'] }

export default function Log({ turns, filters }: { turns: Paged<any>; filters: { status?: string } }) {
  return (
    <Page title="AI" note="Every customer message the WhatsApp agent handled, and what it did.">
      <Head title="Agent log" />
      <AiPages at="/ai/log" />
      <div className="mb-3"><Select aria-label="Show" className="mt-0! w-auto!" value={filters.status ?? ''} onChange={e => go({ status: e.target.value })}><option value="">Everything</option>{['sent', 'waiting', 'handed', 'dismissed', 'failed'].map(s => <option key={s} value={s}>{STATUS[s][0]}</option>)}</Select></div>
      <Card flush>{turns.data.length ? <ul className="divide-y divide-line">{turns.data.map(t => <li key={t.id} className="space-y-1.5 px-4 py-3">
        <p className="flex flex-wrap items-center gap-2">{t.lead_id ? <Link className="link" href={`/leads/${t.lead_id}`}>{t.who}</Link> : <span className="font-medium">{t.who}</span>}<Badge tone={STATUS[t.status]?.[1]}>{STATUS[t.status]?.[0] ?? t.status}</Badge><span className="text-sm text-muted">{when(t.created_at)}{t.by && `, decided by ${t.by}`}</span></p>
        <p className="break-words whitespace-pre-line"><span className="text-muted">Customer: </span>{t.message}</p>
        {t.reply && <p className="break-words whitespace-pre-line"><span className="text-muted">Agent: </span>{t.reply}</p>}
        {t.saved && <p className="text-sm">Saved: {savedText(t.saved)}</p>}
        {t.reason && <p className="text-sm">The customer {t.reason}.</p>}
        {t.note && <p className="text-sm text-warn">{t.note}</p>}
        {t.stopped_reply && <p className="text-sm break-words text-muted">The stopped answer was: {t.stopped_reply}</p>}
      </li>)}</ul> : <Empty title="Nothing here yet" />}<Pager of={turns} filters={filters} /></Card>
    </Page>
  )
}
