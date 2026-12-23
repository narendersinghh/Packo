import { router, useForm } from '@inertiajs/react'
import { shortDate, when } from '../../lib'
import { Badge, Card, Field, Input } from '../../ui'

export const tab: [string, string] = ['delivery', 'Delivery']
export const order = 11
const STATE: Record<string, ['good' | 'warn' | 'plain', string]> = { ok: ['good', 'Open'], early: ['warn', 'Not open yet'], ended: ['plain', 'Ended'] }

export default function CrewLinks({ record, data }: { record: any; data: { over: boolean; links: any[] } }) {
  const f = useForm({ person: data.links.length ? '' : record.driver_name ?? '' })
  if (data.over && !data.links.length) return null
  return (
    <Card title="Crew link">
      <p className="text-muted">A phone page for the driver or supervisor: status, packages, photos, damage and the delivery signature. It opens with a PIN and only on the days of this job.</p>
      {data.links.length > 0 && <ul className="mt-3 divide-y divide-line">{data.links.map(l => <li key={l.id} className="flex items-center justify-between gap-2 py-2.5"><span className="min-w-0"><span className="flex flex-wrap gap-2 font-medium">{l.person} <Badge tone={STATE[l.state][0]}>{STATE[l.state][1]}</Badge></span><span className="block text-sm text-muted">{shortDate(l.from)} to {shortDate(l.to)}{l.opened_at ? `, last opened ${when(l.opened_at)}` : ', not opened yet'}</span></span>
        {l.state !== 'ended' && <button className="btn" aria-label={`Switch off the link of ${l.person}`} onClick={() => router.post(`/crew-links/${l.id}/off`, {}, { preserveScroll: true })}>Switch off</button>}</li>)}</ul>}
      {!data.over && <form className="mt-3" onSubmit={e => { e.preventDefault(); f.post(`/jobs/${record.id}/crew-link`, { preserveScroll: true, onSuccess: () => f.setData('person', '') }) }}>
        <Field label="Who gets it" error={f.errors.person}><Input maxLength={80} placeholder="Driver or supervisor" value={f.data.person} onChange={e => f.setData('person', e.target.value)} /></Field><button className="btn-primary mt-2 w-full" disabled={f.processing}>Make link and PIN</button></form>}
    </Card>
  )
}
