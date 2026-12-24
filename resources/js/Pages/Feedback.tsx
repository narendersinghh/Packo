import { Head, Link } from '@inertiajs/react'
import { date, type Paged } from '../lib'
import { Card, Empty, go, Page, Pager, Stars, Table, Tabs } from '../ui'

export default function Feedback({ rows, filters, summary }: { rows: Paged<any>; filters: Record<string, any>; summary: { count: number; average: number | null; unhappy: number } }) {
  return (
    <Page title="Feedback" note="Customers rate the move on their tracking page after delivery. A rating of 3 or less makes a task for the manager.">
      <Head title="Feedback" />
      <div className="mb-4 grid grid-cols-2 gap-3 max-sm:[&>:last-child]:col-span-2 sm:grid-cols-3">{[['Average rating', summary.average ? `${summary.average} of 5` : 'None yet'], ['Ratings', String(summary.count)], ['Rated 3 or less', String(summary.unhappy)]].map(([l, v]) => <div key={l} className="card p-4"><p className="text-sm text-muted">{l}</p><p className="num mt-1 text-2xl font-bold">{v}</p></div>)}</div>
      <div className="mb-3"><Tabs label="Show" value={filters.rating ?? ''} onChange={rating => go({ rating })} items={[['', 'All'], ['unhappy', '3 or less'], ['happy', '4 and 5']]} /></div>
      <Card flush>{rows.data.length ? <Table head={<><th className="th">Customer</th><th className="th">Rating</th><th className="th">Comment</th><th className="th">Date</th></>}>
        {rows.data.map(r => <tr key={r.id}><td className="td"><Link className="link" href={`/jobs/${r.move_id}`}>{r.lead?.name}</Link><span className="block text-sm whitespace-nowrap text-muted">{r.move?.number}</span></td><td className="td"><Stars value={r.rating} /></td><td className="td min-w-56">{r.comment || <span className="text-muted">No comment</span>}</td><td className="td whitespace-nowrap">{date(r.created_at)}</td></tr>)}
      </Table> : <Empty title="No feedback yet" />}<Pager of={rows} filters={filters} /></Card>
    </Page>
  )
}
