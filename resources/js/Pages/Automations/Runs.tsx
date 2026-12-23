import { Head, Link, router } from '@inertiajs/react'
import { when, type Named, type Paged } from '../../lib'
import RunLog, { RUN_WORDS, type RunStep } from '../../parts/RunLog'
import { Badge, Card, Empty, go, Page, Pager, Select, type Tone } from '../../ui'

interface Run { id: number; status: string; note: string | null; next_at: string | null; created_at: string; automation: Named | null; lead: { id: number; number: number; name: string } | null; log: RunStep[]; steps: string[] }
const TONES: Record<string, Tone> = { waiting: 'info', running: 'info', done: 'good', stopped: 'plain' }

export default function Runs({ runs, filters, automations }: { runs: Paged<Run>; filters: Record<string, any>; automations: Named[] }) {
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="What the automations did" back={{ href: '/automations', label: 'Automations' }}>
      <Head title="What the automations did" />
      <div className="mb-3 flex flex-wrap gap-2">
        <Select aria-label="Automation" className="mt-0! w-auto! max-w-full" value={filters.automation ?? ''} onChange={e => set({ automation: e.target.value })}><option value="">All automations</option>{automations.map(a => <option key={a.id} value={a.id}>{a.name}</option>)}</Select>
        <Select aria-label="State" className="mt-0! w-auto!" value={filters.status ?? ''} onChange={e => set({ status: e.target.value })}><option value="">Any state</option><option value="waiting">Busy or waiting</option><option value="done">Finished</option><option value="stopped">Stopped</option></Select>
      </div>
      <Card flush>{runs.data.length ? <ul className="divide-y divide-line">{runs.data.map(r => <li key={r.id} className="flex flex-wrap items-start justify-between gap-3 px-4 py-3">
        <div className="min-w-0 flex-1 basis-64"><p><span className="font-medium">{r.automation?.name}</span> for {r.lead ? <Link className="link" href={`/leads/${r.lead.id}`}>{r.lead.name}</Link> : 'a deleted lead'}</p>
          <p className="mb-1.5 text-sm text-muted">Started {when(r.created_at)}{r.status === 'waiting' && r.next_at && `, goes on ${when(r.next_at)}`}{r.note && `. ${r.note}`}</p><RunLog steps={r.log} /></div>
        <div className="flex items-center gap-2"><Badge tone={TONES[r.status]}>{RUN_WORDS[r.status]}</Badge>{['waiting', 'running'].includes(r.status) && <button className="btn" onClick={() => router.post(`/automations/runs/${r.id}/stop`, {}, { preserveScroll: true })}>Stop</button>}</div>
      </li>)}</ul> : <Empty title={filters.automation || filters.status ? 'Nothing matches' : 'Nothing has run yet'}>Every run appears here with each step.</Empty>}<Pager of={runs} filters={filters} /></Card>
    </Page>
  )
}
