import { Head, router } from '@inertiajs/react'
import { useState } from 'react'
import { date, when, xsrf } from '../../lib'
import { Badge, Card, Confirm, Empty, Modal, Note, Page } from '../../ui'

export default function Phones({ mine, team, consent }: { mine: any[]; team: any[] | null; consent: { version: number; texts: Record<string, string[]> } }) {
  const [code, setCode] = useState<any>(null)
  const [error, setError] = useState('')
  const [gone, setGone] = useState<any>(null)
  const [text, setText] = useState<number | null>(null)
  const make = () => {
    setError('')
    fetch('/calls/phones/code', { method: 'POST', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() } }).then(r => (r.ok ? r.json() : Promise.reject(r))).then(setCode)
      .catch(r => setError(r?.status === 429 ? 'Too many codes. Wait a minute.' : 'The code could not be made. Try again.'))
  }
  const close = () => { setCode(null); router.reload() }
  const list = (phones: any[], who: boolean) => <ul className="divide-y divide-line">{phones.map(p => (
    <li key={p.id} className="flex flex-wrap items-start justify-between gap-2 px-4 py-3"><div className="min-w-0"><p className="font-medium break-words">{who && `${p.person}: `}{p.name} {p.paused_at && <Badge tone="warn">Paused</Badge>}</p>
      <p className="text-sm text-muted">{p.calls} calls sent. Last seen {when(p.last_seen_at) || 'never'}.</p><p className="text-sm text-muted">Agreed on {date(p.consent_at)} to <button className="link" onClick={() => setText(p.consent_version)}>text {p.consent_version}</button>{p.app_version && `, app ${p.app_version}`}</p></div>
      <button className="btn" onClick={() => setGone(p)}>Remove</button></li>))}</ul>
  return (
    <Page title="Phone app" back={{ href: '/calls', label: 'Next call' }} note="Packo Calls reports your work calls by itself, so you do not type times and lengths.">
      <Head title="Phone app" />
      <div className="mx-auto max-w-2xl space-y-4">
        <Card title="Your phones" flush actions={<button className="btn-primary" onClick={make}>Pair a phone</button>}>{error && <Note tone="bad" className="mx-4 mb-3">{error}</Note>}{mine.length ? list(mine, false) : <Empty title="No phone is paired">The app is for Android. It is a choice: without it, or on an iPhone, tap the result after each call.</Empty>}</Card>
        <Card title="What you agree to"><ul className="list-disc space-y-1.5 pl-5">{consent.texts[consent.version].map(t => <li key={t}>{t}</li>)}</ul></Card>
        {team && <Card title="Phones of the team" flush>{team.length ? list(team, true) : <Empty title="Nobody else has paired a phone" />}</Card>}
      </div>
      {code && <Modal title="Pair a phone" onClose={close} footer={<button className="btn-primary" onClick={close}>Done</button>}>
        <ol className="list-decimal space-y-2 pl-5"><li>Install Packo Calls on the phone. Your admin has the file.</li><li>Open the app and type this address and code. You can also scan the picture with the phone's camera.</li></ol>
        <dl className="mt-4 rounded-lg bg-soft p-3"><dt className="text-sm text-muted">Address</dt><dd className="font-mono break-all">{code.server}</dd><dt className="mt-2 text-sm text-muted">Code</dt><dd className="font-mono text-3xl font-bold tracking-wider">{code.code}</dd></dl>
        <img src={code.qr} alt="Picture to scan with the phone's camera" className="mx-auto mt-4 w-56 rounded-lg bg-white p-2" />
        <p className="mt-3"><a className="link" href={code.link}>On this phone already? Open the app</a></p>
        <p className="mt-3 text-sm text-muted">The code works once, for {code.minutes} minutes. Do not send it to anybody.</p>
      </Modal>}
      {text !== null && <Modal title={`Text ${text}`} onClose={() => setText(null)}><ul className="list-disc space-y-1.5 pl-5">{(consent.texts[text] ?? []).map(t => <li key={t}>{t}</li>)}</ul></Modal>}
      {gone && <Confirm title={`Remove ${gone.name}?`} text="The phone can no longer send calls. Calls that were already sent stay in Packo." action="Remove phone" onClose={() => setGone(null)} onYes={() => router.delete(`/calls/phones/${gone.id}`, { preserveScroll: true, onSuccess: () => setGone(null) })} />}
    </Page>
  )
}
