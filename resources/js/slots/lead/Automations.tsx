import { router } from '@inertiajs/react'
import { useShared, when } from '../../lib'
import RunLog, { RUN_WORDS } from '../../parts/RunLog'
import { Card } from '../../ui'

export const order = 80

export default function Automations({ data }: { data: any[] }) {
  const { user } = useShared()
  return (
    <Card title="Automations" flush>
      <ul className="divide-y divide-line">{data.map(r => { const open = ['waiting', 'running'].includes(r.status); return <li key={r.id} className="px-4 py-2.5"><details>
        <summary className="text-sm"><span className="font-medium">{r.automation?.name}</span><span className="block text-muted">{RUN_WORDS[r.status]}{r.status === 'waiting' && r.next_at && ` until ${when(r.next_at)}`}{r.note && `: ${r.note}`}</span></summary><div className="mt-2"><RunLog steps={r.log} /></div></details>
        {open && user.manage && <button className="btn mt-2" onClick={() => router.post(`/automations/runs/${r.id}/stop`, {}, { preserveScroll: true })}>Stop for this lead</button>}</li> })}</ul>
    </Card>
  )
}
