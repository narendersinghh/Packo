import { Head, Link } from '@inertiajs/react'
import { money, useShared, when, type Paged } from '../../lib'
import { AiPages, AiProblem } from '../../parts/ai'
import { userName } from '../../parts/forms'
import { Badge, Bars, Card, Empty, go, Input, Page, Pager, Table } from '../../ui'

/** Costs arrive in millionths of a rupee. */
const cost = (micros: number) => (micros > 0 && micros < 10000 ? 'under 1 paisa' : money(Math.round(micros / 10000)))
interface Row { label: string; n: number; cost: number }

export default function Usage(p: { filters: { month: string }; problem: string | null; model: string | null; rate: number | null; limit: number | null; spent: number; features: Row[]; people: { id: number | null; n: number; cost: number }[]; calls: Paged<any> }) {
  const { lookups } = useShared()
  const share = p.limit ? Math.min(100, (p.spent / p.limit) * 100) : 0
  const bars = (rows: Row[]) => rows.map(r => ({ label: r.label, value: r.cost, note: `(${r.n.toLocaleString('en-IN')})` }))
  return (
    <Page title="AI" note="What AI cost this company. Anthropic's own bill is the final figure." actions={<Input type="month" aria-label="Month" className="mt-0! w-auto!" value={p.filters.month} onChange={e => e.target.value && go({ month: e.target.value })} />}>
      <Head title="AI usage and cost" />
      <AiPages at="/ai/usage" />
      <AiProblem text={p.problem} className="mb-4" />
      <div className="mb-4 grid items-start gap-4 lg:grid-cols-3">
        <Card title="Spent in this month"><p className="num text-2xl font-bold">{cost(p.spent)}</p>
          {p.limit ? <><div className="mt-3 h-2 rounded-full bg-soft"><div className={share >= 80 ? 'h-2 rounded-full bg-bad' : 'h-2 rounded-full bg-brand'} style={{ width: `${share}%` }} /></div><p className="mt-2 text-sm text-muted">Limit {cost(p.limit)} a month</p></> : <p className="mt-2 text-sm text-muted">No limit is set yet</p>}
          {p.model && <p className="mt-1 text-sm text-muted">{p.model}, at ₹{p.rate} for one dollar</p>}</Card>
        <Card title="By feature">{p.features.length ? <Bars rows={bars(p.features)} format={cost} /> : <p className="text-muted">No use in this month</p>}</Card>
        <Card title="By person">{p.people.length ? <Bars rows={bars(p.people.map(x => ({ ...x, label: x.id ? userName(lookups.users, x.id) : 'Automatic' })))} format={cost} /> : <p className="text-muted">No use in this month</p>}</Card>
      </div>
      <Card title="Requests" flush>{p.calls.data.length ? <Table head={<><th className="th">When</th><th className="th">Feature</th><th className="th">Person</th><th className="th text-right!">Tokens in</th><th className="th text-right!">Tokens out</th><th className="th text-right!">Cost</th></>}>
        {p.calls.data.map(c => <tr key={c.id}><td className="td whitespace-nowrap">{when(c.created_at)}</td><td className="td">{c.lead_id ? <Link className="link" href={`/leads/${c.lead_id}`}>{c.feature}</Link> : c.feature}{c.status !== 'done' && <span className="ml-2"><Badge tone={c.status === 'failed' ? 'bad' : 'plain'}>{c.status === 'failed' ? 'Failed' : 'Not finished'}</Badge></span>}{c.error && <span className="block text-sm text-muted">{c.error}</span>}</td>
          <td className="td">{c.user ?? 'Automatic'}</td><td className="td num text-right">{(c.input_tokens + c.cache_read_tokens + c.cache_write_tokens).toLocaleString('en-IN')}</td><td className="td num text-right">{c.output_tokens.toLocaleString('en-IN')}</td><td className="td num text-right whitespace-nowrap">{cost(c.cost_micros)}</td></tr>)}
      </Table> : <Empty title="No requests in this month" />}<Pager of={p.calls} filters={p.filters} /></Card>
    </Page>
  )
}
