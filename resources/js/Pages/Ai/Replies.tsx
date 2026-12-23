import { Head } from '@inertiajs/react'
import { type Paged } from '../../lib'
import { SuggestedCard, type Suggested } from '../../parts/ai'
import { Card, Empty, Page, Pager } from '../../ui'

export default function Replies({ turns }: { turns: Paged<Suggested> }) {
  return (
    <Page title="Suggested replies" back={{ href: '/inbox', label: 'Inbox' }} note="Answers the AI agent wrote for WhatsApp customers. Nothing is sent until you press Send.">
      <Head title="Suggested replies" />
      {turns.data.length ? <><div className="grid items-start gap-4 lg:grid-cols-2">{turns.data.map(t => <SuggestedCard key={t.id} turn={t} />)}</div><Pager of={turns} filters={{}} /></>
        : <Card><Empty title="No replies are waiting">When a customer writes on WhatsApp and the AI agent is on, its suggestion appears here and on the lead.</Empty></Card>}
    </Page>
  )
}
