import { Head, router } from '@inertiajs/react'
import { useState } from 'react'
import { useShared, when } from '../lib'
import { Card, Check, Confirm, Note, Page } from '../ui'

export default function CalendarFeed({ feed }: { feed: { team: boolean; created_at: string; last_read_at: string | null } | null }) {
  const { user } = useShared()
  const [team, setTeam] = useState(feed?.team ?? false)
  const [ask, setAsk] = useState<'new' | 'off' | null>(null)
  const make = () => { setAsk(null); router.post('/calendar-feed', { team }, { preserveScroll: true }) }
  return (
    <Page title="Phone calendar" back={{ href: '/calendar', label: 'Calendar' }} note="See your Packo tasks, surveys and jobs in Google Calendar or on your phone.">
      <Head title="Phone calendar" />
      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title="Your private address">
          <p>{feed ? <>Your address was made {when(feed.created_at)}. {feed.last_read_at ? `A calendar last read it ${when(feed.last_read_at)}.` : 'No calendar has read it yet.'}</> : 'You do not have an address yet.'}</p>
          {user.manage && <Check className="mt-2" label="Include surveys and jobs of the whole team" checked={team} onChange={e => setTeam(e.target.checked)} />}
          <div className="mt-3 flex flex-wrap gap-2"><button className="btn-primary" onClick={() => (feed ? setAsk('new') : make())}>{feed ? 'Make a new address' : 'Make my address'}</button>{feed && <button className="btn" onClick={() => setAsk('off')}>Switch off</button>}</div>
          <Note tone="warn" className="mt-4">Anyone who has the address can see your calendar, so do not share it. It shows customer names and addresses, but no phone numbers and no prices.</Note>
        </Card>
        <Card title="How to add it"><dl className="space-y-3">
          <div><dt className="font-medium">Google Calendar, also for Android</dt><dd className="text-muted">On a computer, open Google Calendar. Next to Other calendars press +, choose From URL and paste the address.</dd></div>
          <div><dt className="font-medium">iPhone</dt><dd className="text-muted">Open Settings, Apps, Calendar, Calendar Accounts, Add Account, Other, then Add Subscribed Calendar. Paste the address.</dd></div>
          <div><dt className="font-medium">When changes show</dt><dd className="text-muted">Your calendar decides how often it looks. Google can take up to a day. For today's work, use Packo itself.</dd></div>
        </dl></Card>
      </div>
      {ask === 'new' && <Confirm bad={false} title="Make a new address?" text="The old address stops working. Add the new one to your calendar again." action="Make new address" onClose={() => setAsk(null)} onYes={make} />}
      {ask === 'off' && <Confirm title="Switch off your calendar address?" text="Calendars that use it stop getting changes." action="Switch off" onClose={() => setAsk(null)} onYes={() => { setAsk(null); router.delete('/calendar-feed', { preserveScroll: true }) }} />}
    </Page>
  )
}
