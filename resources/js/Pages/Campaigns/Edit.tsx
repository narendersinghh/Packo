import { Head, Link, useForm } from '@inertiajs/react'
import { HOME_SIZES, useShared } from '../../lib'
import { fillText, type Template } from '../../parts/Chat'
import { Card, Field, Input, Note, Page, Select } from '../../ui'

interface Filters { stages: number[]; sources: number[]; owners: number[]; sizes: string[]; created_from: string; created_to: string; move_from: string; move_to: string; city: string; tag: string; quiet_days: number | string }

export default function Edit({ campaign, templates, speeds }: { campaign: { id: number; name: string; template_id: number; filters: Partial<Filters>; per_minute: number } | null; templates: Template[]; speeds: number[] }) {
  const { lookups } = useShared()
  const saved = campaign?.filters ?? {}
  const f = useForm<{ name: string; template_id: number | ''; per_minute: number; filters: Filters }>({ name: campaign?.name ?? '', template_id: campaign?.template_id ?? '', per_minute: campaign?.per_minute ?? 20,
    filters: { stages: saved.stages ?? (campaign ? [] : lookups.stages.filter(s => s.kind === 'open').map(s => s.id)), sources: saved.sources ?? [], owners: saved.owners ?? [], sizes: saved.sizes ?? [], created_from: saved.created_from ?? '', created_to: saved.created_to ?? '', move_from: saved.move_from ?? '', move_to: saved.move_to ?? '', city: saved.city ?? '', tag: saved.tag ?? '', quiet_days: saved.quiet_days ?? 7 } })
  const errors = f.errors as Record<string, string>
  const set = (p: Partial<Filters>) => f.setData('filters', { ...f.data.filters, ...p })
  const t = templates.find(x => x.id === +f.data.template_id)
  const marks = (key: 'stages' | 'sources' | 'owners' | 'sizes', label: string, items: [number | string, string][]) => {
    const on = f.data.filters[key] as (number | string)[]
    return (
      <fieldset><legend className="text-sm font-medium">{label} <span className="font-normal text-muted">{on.length ? `(${on.length} chosen)` : '(any)'}</span></legend>
        <div className="mt-1.5 flex flex-wrap gap-2">{items.map(([v, l]) => <button key={v} type="button" aria-pressed={on.includes(v)} onClick={() => set({ [key]: on.includes(v) ? on.filter(x => x !== v) : [...on, v] })} className={on.includes(v) ? 'btn-primary' : 'btn'}>{l}</button>)}</div></fieldset>
    )
  }
  const day = (key: 'created_from' | 'created_to' | 'move_from' | 'move_to', label: string) => <Field label={label} error={errors[`filters.${key}`]}><Input type="date" value={f.data.filters[key]} onChange={e => set({ [key]: e.target.value })} /></Field>
  const save = () => (campaign ? f.put(`/campaigns/${campaign.id}`) : f.post('/campaigns'))
  return (
    <Page title={campaign ? 'Change campaign' : 'New campaign'} back={{ href: campaign ? `/campaigns/${campaign.id}` : '/campaigns', label: campaign ? campaign.name : 'Campaigns' }}>
      <Head title={campaign ? 'Change campaign' : 'New campaign'} />
      <form onSubmit={e => { e.preventDefault(); save() }} className="grid items-start gap-4 lg:grid-cols-[1fr_22rem]">
        <div className="min-w-0 space-y-4">
          <Card title="Message"><div className="grid gap-3 sm:grid-cols-2">
            <Field label="Name of the campaign" hint="Only your team sees this." error={errors.name}><Input value={f.data.name} maxLength={100} onChange={e => f.setData('name', e.target.value)} /></Field>
            <Field label="Approved template" error={errors.template_id}><Select value={f.data.template_id} onChange={e => f.setData('template_id', e.target.value ? +e.target.value : '')}><option value="">Choose</option>{templates.map(x => <option key={x.id} value={x.id} disabled={!!x.problem}>{x.alias ?? x.name} ({x.language}){x.problem ? ', not ready' : ''}</option>)}</Select></Field>
            <Field label="Speed" hint="Slower is safer for a new number." error={errors.per_minute}><Select value={f.data.per_minute} onChange={e => f.setData('per_minute', +e.target.value)}>{speeds.map(s => <option key={s} value={s}>{s} messages a minute</option>)}</Select></Field>
          </div>
            {!templates.length && <Note tone="warn" className="mt-3">There is no approved template yet. <Link href="/campaigns/templates" className="font-semibold underline">Get your templates from Meta</Link></Note>}</Card>
          <Card title="Which leads"><div className="space-y-5">
            {marks('stages', 'Stage', lookups.stages.map(s => [s.id, s.name]))}
            {marks('sources', 'Source', lookups.sources.map(s => [s.id, s.name]))}
            {marks('owners', 'Lead owner', lookups.users.filter(u => u.active).map(u => [u.id, u.name]))}
            {marks('sizes', 'Home size', HOME_SIZES.map(s => [s, s]))}
            <div className="grid gap-3 sm:grid-cols-2">{day('created_from', 'Lead added from')}{day('created_to', 'Lead added until')}{day('move_from', 'Move date from')}{day('move_to', 'Move date until')}
              <Field label="City" hint="Pickup or drop city, written as on the lead."><Input value={f.data.filters.city} onChange={e => set({ city: e.target.value })} /></Field><Field label="Tag"><Input value={f.data.filters.tag} onChange={e => set({ tag: e.target.value })} /></Field>
              <Field label="Leave out people who got a campaign in the last days" hint="0 leaves nobody out for this reason." error={errors['filters.quiet_days']}><Input type="number" min={0} max={365} value={f.data.filters.quiet_days} onChange={e => set({ quiet_days: e.target.value })} /></Field></div>
            {errors.filters && <Note tone="bad">{errors.filters}</Note>}
          </div></Card>
        </div>
        <aside className="space-y-4 lg:sticky lg:top-20">
          <Card title="The customer sees">{t ? <><div className="rounded-xl bg-accent-soft px-3 py-2"><p className="break-words whitespace-pre-line">{fillText(t, Object.fromEntries(t.slots.map(s => [s.key, s.example ?? ''])))}</p></div><p className="mt-2 text-sm text-muted">Shown with example details. Each customer gets their own.</p>
            {t.slots.some(s => !t.map[s.key]?.field && !t.map[s.key]?.fallback) && <Note tone="warn" className="mt-3">Not every variable has a lead field yet. <Link className="font-semibold underline" href="/campaigns/templates">Set them first</Link>, or everyone is left out.</Note>}</> : <p className="text-muted">Choose a template to see it here.</p>}</Card>
          <Card><p className="text-muted">Nothing is sent yet. Next you see everyone who gets the message, and who is left out and why.</p><button className="btn-primary mt-3 w-full" disabled={f.processing}>{f.processing ? 'Making the list' : 'Show the list'}</button></Card>
        </aside>
      </form>
    </Page>
  )
}
