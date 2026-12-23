import { Head, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { when } from '../lib'
import { Badge, Card, Confirm, Field, Input, Note, Page } from '../ui'

export default function Security({ twoFactor, confirmed, required, setup, recovery, sessions }: any) {
  const pw = useForm({ current_password: '', password: '', password_confirmation: '' })
  const [code, setCode] = useState('')
  const [error, setError] = useState('')
  const [off, setOff] = useState(false)
  const o = { preserveScroll: true, onError: (e: any) => setError(String(Object.values(e)[0] ?? 'That did not work.')), onSuccess: () => setError('') }
  const agent = (a: string) => `${/Firefox/.test(a) ? 'Firefox' : /Edg/.test(a) ? 'Edge' : /Chrome/.test(a) ? 'Chrome' : /Safari/.test(a) ? 'Safari' : 'Browser'} on ${/Android/.test(a) ? 'Android' : /iPhone|iPad/.test(a) ? 'iPhone or iPad' : /Windows/.test(a) ? 'Windows' : /Mac/.test(a) ? 'Mac' : 'Linux'}`
  const gate = <button className="btn-primary" onClick={() => { window.location.href = '/user/confirm-password' }}>Type my password to continue</button>
  return (
    <Page title="Security and password">
      <Head title="Security" />
      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title={<span className="flex items-center gap-2">Two-step login <Badge tone={twoFactor === 'on' ? 'good' : 'warn'}>{twoFactor === 'on' ? 'On' : 'Off'}</Badge></span>}>
          {required && twoFactor !== 'on' && <Note tone="warn" className="mb-3">Your role can see all customers, so two-step login is required before you can use Packo.</Note>}
          {error && <Note tone="bad" className="mb-3">{error}</Note>}
          <p className="mb-4">After your password, you type a 6-digit code from an app such as Google Authenticator. A stolen password alone is then not enough.</p>
          {!confirmed ? gate : <>
            {twoFactor === 'off' && <button className="btn-primary" onClick={() => router.post('/user/two-factor-authentication', {}, o)}>Set it up</button>}
            {setup && <div className="space-y-4"><p>1. Scan this with your authenticator app.</p><img src={setup.qr} alt="Code to scan with your authenticator app" className="w-48 rounded-lg bg-white p-2" /><p className="text-sm text-muted">Cannot scan? Type this key: <span className="font-mono break-all text-ink">{setup.key}</span></p>
              <form className="flex items-end gap-2" onSubmit={e => { e.preventDefault(); router.post('/user/confirmed-two-factor-authentication', { code }, { ...o, errorBag: 'confirmTwoFactorAuthentication', onSuccess: () => { setError(''); router.get('/security?codes=1') } }) }}><Field label="2. Type the 6-digit code"><Input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={e => setCode(e.target.value)} /></Field><button className="btn-primary">Turn on</button></form></div>}
            {twoFactor === 'on' && <div className="flex flex-wrap gap-2"><button className="btn" onClick={() => router.get('/security?codes=1', {}, { preserveScroll: true })}>Show recovery codes</button>{!required && <button className="btn" onClick={() => setOff(true)}>Turn off</button>}</div>}
            {recovery && <div className="mt-4"><p className="font-semibold">Recovery codes</p><p className="text-muted">Keep these somewhere safe, away from your phone. Each works once if you lose it.</p><ul className="mt-2 grid gap-1 rounded-lg bg-soft p-3 font-mono text-sm sm:grid-cols-2">{recovery.map((c: string) => <li key={c}>{c}</li>)}</ul></div>}
          </>}
        </Card>
        <Card title="Change password"><form className="space-y-3" onSubmit={e => { e.preventDefault(); pw.put('/user/password', { preserveScroll: true, errorBag: 'updatePassword', onSuccess: () => pw.reset() }) }}>
          <Field label="Current password" error={pw.errors.current_password}><Input type="password" autoComplete="current-password" value={pw.data.current_password} onChange={e => pw.setData('current_password', e.target.value)} /></Field><Field label="New password" hint="At least 12 characters, with letters and numbers" error={pw.errors.password}><Input type="password" autoComplete="new-password" value={pw.data.password} onChange={e => pw.setData('password', e.target.value)} /></Field><Field label="Type it again"><Input type="password" autoComplete="new-password" value={pw.data.password_confirmation} onChange={e => pw.setData('password_confirmation', e.target.value)} /></Field>
          <div className="flex items-center gap-3"><button className="btn-primary" disabled={pw.processing}>Change password</button>{pw.recentlySuccessful && <span role="status" className="text-good">Changed</span>}</div></form></Card>
        {sessions.length > 0 && <Card title="Where you are signed in" className="lg:col-span-2" actions={sessions.length > 1 && <button className="btn" onClick={() => (confirmed ? router.delete('/security/sessions', { preserveScroll: true }) : (window.location.href = '/user/confirm-password'))}>Sign out other devices</button>} flush><ul className="divide-y divide-line">{sessions.map((s: any, i: number) => <li key={i} className="flex justify-between gap-3 px-4 py-2.5"><span>{agent(s.agent ?? '')} {s.current && <Badge tone="good">This device</Badge>}<span className="block text-sm text-muted">{s.ip}</span></span><span className="text-sm text-muted">{when(s.at)}</span></li>)}</ul></Card>}
      </div>
      {off && <Confirm title="Turn off two-step login?" text="Your account is then protected by the password only." action="Turn off" onClose={() => setOff(false)} onYes={() => { setOff(false); router.delete('/user/two-factor-authentication', o) }} />}
    </Page>
  )
}
