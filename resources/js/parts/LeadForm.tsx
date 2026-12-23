import { Link, useForm } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import { HOME_SIZES, inputTime, useShared, type Field as CustomField, type Lead } from '../lib'
import { Area, Field, Input, Modal, Money, Note, Select } from '../ui'

const tri = (v: boolean | null | undefined) => (v == null ? '' : v ? '1' : '0')

function Custom({ field, value, onChange }: { field: CustomField; value: any; onChange: (v: any) => void }) {
  const p = { value: value ?? '', onChange: (e: any) => onChange(e.target.value === '' ? null : e.target.value) }
  if (field.type === 'textarea') return <Area {...p} />
  if (field.type === 'dropdown') return <Select {...p}><option value="">Not set</option>{field.options?.map(o => <option key={o}>{o}</option>)}</Select>
  if (field.type === 'yesno') return <Select value={tri(value === '1' ? true : value === '0' ? false : value)} onChange={p.onChange}><option value="">Not set</option><option value="1">Yes</option><option value="0">No</option></Select>
  return <Input type={field.type === 'number' ? 'number' : field.type === 'date' ? 'date' : 'text'} step="any" {...p} />
}

export default function LeadForm({ lead, onClose }: { lead?: Lead; onClose: () => void }) {
  const { lookups, user } = useShared()
  const place = (end: 'pickup' | 'drop') => ({
    [`${end}_address`]: lead?.[`${end}_address`] ?? '', [`${end}_city`]: lead?.[`${end}_city`] ?? '', [`${end}_state`]: lead?.[`${end}_state`] ?? '', [`${end}_pincode`]: lead?.[`${end}_pincode`] ?? '',
    [`${end}_floor`]: lead?.[`${end}_floor`] ?? '', [`${end}_lift`]: tri(lead?.[`${end}_lift`]), [`${end}_truck_access`]: tri(lead?.[`${end}_truck_access`]),
  })
  const f = useForm<Record<string, any>>({
    name: lead?.name ?? '', phone: lead?.phone ?? '', alt_phone: lead?.alt_phone ?? '', email: lead?.email ?? '', company_name: lead?.company_name ?? '', source_id: lead?.source_id ?? '', owner_id: '',
    rating: lead?.rating ?? 0, value_paise: lead?.value_paise ?? 0, tags: (lead?.tags ?? []).join(', '), do_not_call: lead?.do_not_call ?? false, move_type: lead?.move_type ?? 'home', home_size: lead?.home_size ?? '',
    move_date: lead?.move_date ?? '', move_date_to: lead?.move_date_to ?? '', requirements: lead?.requirements ?? '', next_follow_up_at: inputTime(lead?.next_follow_up_at), custom: { ...(lead?.custom ?? {}) }, ...place('pickup'), ...place('drop'),
  })
  const { data: d, errors } = f
  const wrong = Object.entries(errors).find(([k]) => k !== 'action')?.[1]
  const [same, setSame] = useState<{ number: number; id: number | null; name: string | null } | null>(null)
  const bind = (k: string) => ({ value: d[k] ?? '', onChange: (e: any) => f.setData(k, e.target.value) })

  useEffect(() => {
    if (String(d.phone).replace(/\D/g, '').length < 10) { setSame(null); return }
    const c = new AbortController()
    const t = setTimeout(() => fetch(`/leads/duplicate?phone=${encodeURIComponent(d.phone)}&except=${lead?.id ?? ''}`, { headers: { Accept: 'application/json' }, signal: c.signal }).then(r => (r.ok ? r.json() : null)).then(r => setSame(r?.number ? r : null)).catch(() => {}), 300)
    return () => { clearTimeout(t); c.abort() }
  }, [d.phone])

  const save = (e?: React.FormEvent) => {
    e?.preventDefault()
    f.transform(x => ({ ...x, tags: String(x.tags).split(',').map((t: string) => t.trim()).filter(Boolean) }))
    lead ? f.put(`/leads/${lead.id}`, { preserveScroll: true, onSuccess: onClose }) : f.post('/leads', { onSuccess: onClose })
  }
  const end = (k: 'pickup' | 'drop', title: string) => (
    <fieldset className="grid gap-3 sm:grid-cols-6">
      <legend className="mb-2 font-semibold">{title}</legend>
      <Field label="Address" className="sm:col-span-6" error={errors[`${k}_address`]}><Input {...bind(`${k}_address`)} /></Field>
      <Field label="City" className="sm:col-span-2" error={errors[`${k}_city`]}><Input {...bind(`${k}_city`)} /></Field>
      <Field label="State" className="sm:col-span-2" error={errors[`${k}_state`]}><Select {...bind(`${k}_state`)}><option value="">Not set</option>{Object.entries(lookups.states).sort((a, b) => a[1].localeCompare(b[1])).map(([c, n]) => <option key={c} value={c}>{n}</option>)}</Select></Field>
      <Field label="PIN code" className="sm:col-span-2" error={errors[`${k}_pincode`]}><Input inputMode="numeric" maxLength={6} {...bind(`${k}_pincode`)} /></Field>
      <Field label="Floor" className="sm:col-span-2" error={errors[`${k}_floor`]}><Input type="number" placeholder="0 = ground" {...bind(`${k}_floor`)} /></Field>
      <Field label="Lift" className="sm:col-span-2"><Select {...bind(`${k}_lift`)}><option value="">Not known</option><option value="1">Yes</option><option value="0">No</option></Select></Field>
      <Field label="Truck can reach" className="sm:col-span-2"><Select {...bind(`${k}_truck_access`)}><option value="">Not known</option><option value="1">Yes</option><option value="0">No</option></Select></Field>
    </fieldset>
  )
  return (
    <Modal wide title={lead ? `Edit lead #${lead.number}` : 'New lead'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => save()}>{lead ? 'Save lead' : 'Add lead'}</button></>}>
      <form onSubmit={save} className="space-y-6">
        {/* Also here, because the box with the mistake can be far down or in a part that is closed. */}
        {wrong && <Note tone="bad"><span role="alert">{wrong}</span></Note>}
        <fieldset className="grid gap-3 sm:grid-cols-2">
          <Field label="Name" error={errors.name}><Input data-focus required {...bind('name')} /></Field>
          <Field label="Phone" error={errors.phone}><Input type="tel" required {...bind('phone')} /></Field>
          {same && <Note tone="warn" className="sm:col-span-2">Lead #{same.number}{same.name ? ` (${same.name})` : ''} already has this number. {same.id ? <Link className="font-semibold underline" href={`/leads/${same.id}`}>Open it</Link> : 'Ask your manager who is handling it.'}</Note>}
          <Field label="Source" error={errors.source_id}><Select {...bind('source_id')}><option value="">Not known</option>{lookups.sources.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field>
          <Field label="Email" error={errors.email}><Input type="email" {...bind('email')} /></Field>
          {!lead && user.manage && <Field label="Owner" error={errors.owner_id}><Select {...bind('owner_id')}><option value="">Next person in turn</option>{lookups.users.filter(u => u.active).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>}
          <Field label="Next follow-up" error={errors.next_follow_up_at}><Input type="datetime-local" {...bind('next_follow_up_at')} /></Field>
        </fieldset>
        <fieldset className="grid gap-3 sm:grid-cols-4">
          <legend className="mb-2 font-semibold">The move</legend>
          <Field label="Type"><Select {...bind('move_type')}><option value="home">Home</option><option value="office">Office</option><option value="vehicle">Vehicle only</option><option value="storage">Storage</option><option value="other">Other</option></Select></Field>
          <Field label="Size" error={errors.home_size}><Input list="sizes" {...bind('home_size')} /><datalist id="sizes">{HOME_SIZES.map(s => <option key={s} value={s} />)}</datalist></Field>
          <Field label="Date" error={errors.move_date}><Input type="date" {...bind('move_date')} /></Field>
          <Field label="Or up to" error={errors.move_date_to}><Input type="date" {...bind('move_date_to')} /></Field>
        </fieldset>
        {end('pickup', 'Pickup')}
        {end('drop', 'Drop')}
        <details open={!!lead}>
          <summary className="link">More details</summary>
          <div className="mt-3 grid gap-3 sm:grid-cols-2">
            <Field label="Other phone" error={errors.alt_phone}><Input type="tel" {...bind('alt_phone')} /></Field>
            <Field label="Company" error={errors.company_name}><Input {...bind('company_name')} /></Field>
            <Field label="Expected value (₹)" error={errors.value_paise}><Money value={d.value_paise} onChange={v => f.setData('value_paise', v)} /></Field>
            <Field label="Tags" hint="Separate with commas" error={errors.tags ?? errors[Object.keys(errors).find(k => k.startsWith('tags.')) ?? '']}><Input {...bind('tags')} /></Field>
            <Field label="Requirements" className="sm:col-span-2" error={errors.requirements}><Area {...bind('requirements')} /></Field>
          </div>
        </details>
        {lookups.fields.length > 0 && <fieldset className="grid gap-3 sm:grid-cols-2"><legend className="mb-2 font-semibold">Your fields</legend>
          {lookups.fields.map(c => <Field key={c.id} label={c.label + (c.required ? ' (needed)' : '')} error={errors[`custom.${c.id}`]}><Custom field={c} value={d.custom[c.id]} onChange={v => f.setData('custom', { ...d.custom, [c.id]: v })} /></Field>)}</fieldset>}
        <button type="submit" hidden />
      </form>
    </Modal>
  )
}
