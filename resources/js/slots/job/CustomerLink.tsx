import { router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { date, today, when } from '../../lib'
import { Badge, Card, Check, Confirm, Field, Input, Note, Stars } from '../../ui'

export const tab: [string, string] = ['delivery', 'Delivery']
export const order = 10

export default function CustomerLink({ record, data }: { record: any; data: any }) {
  const f = useForm({ expires_on: data.expires_on < today() ? today() : data.expires_on, shares: data.shares as string[], active: true })
  const [ask, setAsk] = useState<'new' | 'off' | null>(null)
  const url = `/jobs/${record.id}/track-link`
  const make = () => { setAsk(null); f.post(url, { preserveScroll: true, onSuccess: () => f.setDefaults() }) }
  const live = data.on && !data.expired
  return (
    <Card title="Customer tracking link" actions={<Badge tone={live ? 'good' : 'plain'}>{live ? 'On' : data.expired && data.on ? 'Expired' : 'Off'}</Badge>}>
      <p className="text-muted">The customer sees the progress, dates, documents and amount due. Driver and vehicle show only while the truck is on the way.</p>
      {data.opened_at && <p className="mt-2 text-sm text-muted">Last opened {when(data.opened_at)}</p>}
      <Field label="Works until" className="mt-3" error={f.errors.expires_on}><Input type="date" min={today()} value={f.data.expires_on} onChange={e => f.setData('expires_on', e.target.value)} /></Field>
      <fieldset className="mt-3"><legend className="text-sm font-medium">Documents the customer may open</legend>{Object.entries(data.choices as Record<string, string>).map(([k, l]) => <Check key={k} label={l} checked={f.data.shares.includes(k)} onChange={e => f.setData('shares', e.target.checked ? [...f.data.shares, k] : f.data.shares.filter(s => s !== k))} />)}</fieldset>
      <div className="mt-3 grid gap-2">
        {data.on && f.isDirty && <button className="btn-primary" disabled={f.processing} onClick={() => f.put(url, { preserveScroll: true, onSuccess: () => f.setDefaults() })}>Save changes</button>}
        <button className={live ? 'btn' : 'btn-primary'} disabled={f.processing} onClick={() => (live ? setAsk('new') : make())}>{live ? 'Make a new link' : 'Make link'}</button>
        {data.on && <button className="btn" onClick={() => setAsk('off')}>Switch off</button>}
      </div>
      {data.feedback && <Note tone={data.feedback.rating >= 4 ? 'good' : 'warn'} className="mt-4"><p className="font-semibold">Customer feedback, {date(data.feedback.created_at)}</p><Stars value={data.feedback.rating} />{data.feedback.comment && <p className="whitespace-pre-line">{data.feedback.comment}</p>}</Note>}
      {ask === 'new' && <Confirm bad={false} title="Make a new link?" text="The link the customer has now stops working." action="Make a new link" onClose={() => setAsk(null)} onYes={make} />}
      {ask === 'off' && <Confirm title="Switch off the link?" text="The customer can no longer open the page. You can make a new link later." action="Switch off" onClose={() => setAsk(null)} onYes={() => { setAsk(null); router.put(url, { active: false }, { preserveScroll: true }) }} />}
    </Card>
  )
}
