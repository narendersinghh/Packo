import { Head, Link, router } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { when } from '../../lib'
import { Card, Check, Empty, Page } from '../../ui'

interface Item { id: number; name: string; trigger: string; steps: { do: string }[]; active: boolean; total: number; open: number; last: string | null }

export default function Automations({ automations, triggers, examples }: { automations: Item[]; triggers: Record<string, string>; examples: { key: string; name: string; about: string }[] }) {
  return (
    <Page title="Automations" note="Work that Packo does by itself when something happens to a lead." actions={<><Link className="btn" href="/email-templates">Email templates</Link><Link className="btn" href="/automations/runs">What they did</Link><Link className="btn-primary" href="/automations/new"><Plus size={18} aria-hidden /> New automation</Link></>}>
      <Head title="Automations" />
      <Card flush>{automations.length ? <ul className="divide-y divide-line">{automations.map(a => <li key={a.id} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3">
        <div className="min-w-0 flex-1 basis-60"><Link className="link" href={`/automations/${a.id}`}>{a.name}</Link><p className="text-sm text-muted">{triggers[a.trigger]}, {a.steps.length === 1 ? '1 step' : `${a.steps.length} steps`}</p></div>
        <Link href={`/automations/runs?automation=${a.id}`} className="text-sm text-muted hover:underline">{a.total ? `Ran ${a.total.toLocaleString('en-IN')} times${a.open ? `, ${a.open} busy now` : ''}${a.last ? `, last ${when(a.last)}` : ''}` : 'Has not run yet'}</Link>
        <Check label="On" aria-label={`${a.name} is on`} checked={a.active} onChange={e => router.post(`/automations/${a.id}/active`, { active: e.target.checked }, { preserveScroll: true })} />
      </li>)}</ul> : <Empty title="No automations yet">Start with one of the examples below, or make your own.</Empty>}</Card>
      <h2 className="mt-8 mb-1 text-lg font-bold">Ready-made examples</h2>
      <p className="mb-3 text-muted">Choosing one adds a copy that is switched off, so you can read and change it first.</p>
      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">{examples.map(e => <Card key={e.key} title={e.name} className="flex flex-col"><p className="text-muted">{e.about}</p><button className="btn mt-3" onClick={() => router.post(`/automations/examples/${e.key}`)}>Use this example</button></Card>)}</div>
    </Page>
  )
}
