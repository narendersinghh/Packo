import { Head, useForm } from '@inertiajs/react'
import { useShared } from '../lib'
import { Area, Card, Field, Input, Page, Select } from '../ui'

export default function MovingSettings({ settings }: { settings: Record<string, any> }) {
  const { lookups } = useShared()
  const f = useForm({ fov_percent: settings.fov_percent, insurance_percent: settings.insurance_percent, risk_terms: settings.risk_terms ?? '', claim_days: settings.claim_days, review_url: settings.review_url ?? '', manager_id: settings.manager_id ?? '' })
  const bind = (k: keyof typeof f.data) => ({ value: f.data[k], onChange: (e: any) => f.setData(k, e.target.value) })
  return (
    <Page title="Risk, claims and reviews" back={{ href: '/settings', label: 'Settings' }} note="For the risk charge, damage claims and customer feedback.">
      <Head title="Risk, claims and reviews" />
      <form className="max-w-3xl space-y-4" onSubmit={e => { e.preventDefault(); f.transform(d => ({ ...d, manager_id: d.manager_id || null })); f.put('/moving-settings', { preserveScroll: true, onSuccess: () => f.setDefaults() }) }}>
        <Card title="Transit risk"><div className="grid gap-4 sm:grid-cols-2">
          <Field label="Your own risk charge, FOV (% of declared value)" error={f.errors.fov_percent} hint="You carry the risk yourself. This is not insurance."><Input inputMode="decimal" {...bind('fov_percent')} /></Field>
          <Field label="Insurance charge (% of declared value)" error={f.errors.insurance_percent} hint="For a real policy from an insurance company."><Input inputMode="decimal" {...bind('insurance_percent')} /></Field>
          <Field label="Conditions shown on the declaration" className="sm:col-span-2" error={f.errors.risk_terms}><Area rows={5} {...bind('risk_terms')} /></Field></div></Card>
        <Card title="Claims and feedback"><div className="grid gap-4 sm:grid-cols-2">
          <Field label="Days after delivery to report damage" error={f.errors.claim_days} hint="The report form on the tracking page closes after this."><Input inputMode="numeric" {...bind('claim_days')} /></Field>
          <Field label="Who gets claims and bad ratings" error={f.errors.manager_id}><Select {...bind('manager_id')}><option value="">First active manager</option>{lookups.users.filter(u => u.active && u.role !== 'sales').map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>
          <Field label="Google review link" className="sm:col-span-2" error={f.errors.review_url} hint="From your Google Business Profile, under Ask for reviews. Every customer sees it after giving feedback, because Google does not allow asking only happy customers."><Input type="url" placeholder="https://g.page/r/…" {...bind('review_url')} /></Field></div></Card>
        <div className="flex justify-end"><button className="btn-primary" disabled={!f.isDirty || f.processing}>Save settings</button></div>
      </form>
    </Page>
  )
}
