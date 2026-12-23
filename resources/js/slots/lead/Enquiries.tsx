import { when } from '../../lib'
import { Card } from '../../ui'

export const order = 20

/** Where the lead came from, newest enquiry first. */
export default function Enquiries({ data }: { data: { via: Record<string, string>; rows: any[] } }) {
  return (
    <Card title={data.rows.length > 1 ? `Enquiries (${data.rows.length})` : 'Enquiry'} flush>
      <ul className="divide-y divide-line">{data.rows.map(r => <li key={r.id} className="px-4 py-2 text-sm"><p><span className="font-medium">{data.via[r.via]}</span><span className="text-muted">, {when(r.created_at)}</span></p>
        {([['Campaign', r.campaign ?? r.campaign_id], ['Ad', r.ad ?? r.ad_id], ['Form', r.form ?? r.form_id], ['Page', r.landing_page]] as const).map(([k, v]) => v && <p key={k} className="break-words"><span className="text-muted">{k}:</span> {v}</p>)}</li>)}</ul>
    </Card>
  )
}
