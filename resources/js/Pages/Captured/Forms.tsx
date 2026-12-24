import { Head, Link, router, useForm } from '@inertiajs/react'
import { ArrowDown, ArrowUp, ExternalLink, Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useShared } from '../../lib'
import CaptureTabs from '../../parts/CaptureTabs'
import CopyBox from '../../parts/CopyBox'
import { Area, Badge, Card, Check, Confirm, Empty, Field, Input, Modal, Note, Page, Select } from '../../ui'

interface Question { key: string; label: string; required: boolean }
interface Form { id?: number; token?: string; url?: string; name: string; active: boolean; title: string; intro: string | null; button: string; thanks: string; consent: string | null; fields: Question[] }
const FIXED = ['name', 'phone']

function Editor({ form, choices, onClose }: { form: Form; choices: Record<string, string>; onClose: () => void }) {
  const f = useForm<Omit<Form, 'id' | 'token' | 'url'>>({ name: form.name, active: form.active, title: form.title, intro: form.intro ?? '', button: form.button, thanks: form.thanks, consent: form.consent ?? '', fields: form.fields })
  const errors = f.errors as Record<string, string>
  const rows = f.data.fields
  const set = (fields: Question[]) => f.setData('fields', fields)
  const change = (i: number, p: Partial<Question>) => set(rows.map((r, n) => (n === i ? { ...r, ...p } : r)))
  const move = (i: number, by: number) => { const next = [...rows]; const [x] = next.splice(i, 1); next.splice(i + by, 0, x); set(next) }
  const left = Object.entries(choices).filter(([k]) => !rows.some(r => r.key === k))
  const bind = (k: 'name' | 'title' | 'intro' | 'button' | 'thanks' | 'consent') => ({ value: f.data[k] ?? '', onChange: (e: any) => f.setData(k, e.target.value) })
  return (
    <Modal wide title={form.id ? `Edit ${form.name}` : 'New form'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(form.id ? `/captured/forms/${form.id}` : '/captured/forms', { preserveScroll: true, onSuccess: onClose })}>Save form</button></>}>
      <div className="space-y-5">
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Name of this form" hint="Only your team sees it. Reports show it." error={errors.name}><Input data-focus {...bind('name')} /></Field>
          <Field label="Heading" error={errors.title}><Input {...bind('title')} /></Field>
          <Field label="Text under the heading" className="sm:col-span-2" error={errors.intro}><Input {...bind('intro')} /></Field>
        </div>
        <fieldset>
          <legend className="font-semibold">Questions</legend>
          {errors.fields && <p role="alert" className="mt-1 text-sm text-bad">{errors.fields}</p>}
          <ul className="mt-2 space-y-2">{rows.map((r, i) => <li key={r.key} className="rounded-lg border border-line p-2.5">
            <div className="flex flex-wrap items-center gap-2">
              <Input aria-label={`Text of the question "${choices[r.key]}"`} className="mt-0! min-w-40 flex-1" value={r.label} onChange={e => change(i, { label: e.target.value })} />
              <Check label="Must answer" checked={r.required || FIXED.includes(r.key)} disabled={FIXED.includes(r.key)} onChange={e => change(i, { required: e.target.checked })} />
              <span className="flex"><button type="button" className="btn-icon" aria-label={`Move ${r.label} up`} disabled={!i} onClick={() => move(i, -1)}><ArrowUp size={18} /></button><button type="button" className="btn-icon" aria-label={`Move ${r.label} down`} disabled={i === rows.length - 1} onClick={() => move(i, 1)}><ArrowDown size={18} /></button>
                <button type="button" className="btn-icon" aria-label={`Remove ${r.label}`} disabled={FIXED.includes(r.key)} onClick={() => set(rows.filter((_, n) => n !== i))}><Trash2 size={18} /></button></span>
            </div>{errors[`fields.${i}.label`] && <p role="alert" className="mt-1 text-sm text-bad">{errors[`fields.${i}.label`]}</p>}</li>)}</ul>
          {left.length > 0 && <Select aria-label="Add a question" value="" onChange={e => e.target.value && set([...rows, { key: e.target.value, label: choices[e.target.value], required: false }])} className="mt-2"><option value="">Add a question</option>{left.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>}
          <p className="mt-1 text-sm text-muted">Your own fields from Settings can be used here too.</p>
        </fieldset>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Text on the button" error={errors.button}><Input {...bind('button')} /></Field>
          <Field label="Permission to tick" hint="For example: I agree that you may call me about my move. Leave empty for no tick box." error={errors.consent}><Input {...bind('consent')} /></Field>
          <Field label="Message after sending" className="sm:col-span-2" error={errors.thanks}><Area {...bind('thanks')} /></Field>
        </div>
        <Check label="Form is open" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />
      </div>
    </Modal>
  )
}

function Code({ form, script, sites, onClose }: { form: Form; script: string; sites: string[]; onClose: () => void }) {
  return (
    <Modal wide title={`Use ${form.name}`} onClose={onClose}>
      <div className="space-y-6">
        <section><h3 className="font-semibold">Share a link</h3><p className="mb-2 text-muted">For WhatsApp, Google Business Profile or a button on your website.</p><CopyBox label="Link" text={form.url!} /></section>
        <section><h3 className="font-semibold">Show it inside your website</h3>
          {sites.length ? <p className="mb-2 text-muted">Paste this where the form should stand. It works on {sites.map(s => s.replace('https://', '')).join(', ')} and nowhere else. It also notes which page and campaign the visitor came from.</p>
            : <Note tone="warn" className="my-2">Your website is not allowed yet. Write its address in <Link className="font-semibold underline" href="/connections">Connections</Link>, Website form.</Note>}
          <CopyBox label="Code" text={`<script src="${script}" data-form="${form.token}" async></script>`} /></section>
        <section><h3 className="font-semibold">If your website builder removes scripts</h3><p className="mb-2 text-muted">This does the same, but has a fixed height and cannot see the campaign.</p><CopyBox label="Frame" text={`<iframe src="${form.url}?embed=1" title="Enquiry form" width="100%" height="700"></iframe>`} /></section>
      </div>
    </Modal>
  )
}

export default function Forms({ forms, starter, choices, script, connected, sites }: { forms: Form[]; starter: Form; choices: Record<string, string>; script: string; connected: boolean; sites: string[] }) {
  const { user } = useShared()
  const [edit, setEdit] = useState<Form | null>(null)
  const [code, setCode] = useState<Form | null>(null)
  const [gone, setGone] = useState<Form | null>(null)
  return (
    <Page title="Website forms" note="Enquiry forms for your website. Each one that is sent becomes a lead at once." actions={<button className="btn-primary" onClick={() => setEdit(starter)}><Plus size={18} aria-hidden /> New form</button>}>
      <Head title="Website forms" />
      <CaptureTabs at="/captured/forms" />
      {!connected && <Note tone="warn" className="mb-4">Forms do not open for visitors until Website form is switched on. {user.admin ? <Link className="font-semibold underline" href="/connections">Open Connections</Link> : 'Ask an admin to switch it on in Connections.'}</Note>}
      {forms.length ? <div className="grid gap-4 md:grid-cols-2">{forms.map(f => <Card key={f.id} title={f.name} actions={<Badge tone={f.active ? 'good' : 'plain'}>{f.active ? 'Open' : 'Closed'}</Badge>}>
        <p className="text-muted">Asks for {f.fields.map(q => q.label.toLowerCase().replace(/\?$/, '')).join(', ')}.</p>
        <div className="mt-3 flex flex-wrap gap-2"><button className="btn-primary" onClick={() => setCode(f)}>Link and code</button><button className="btn" onClick={() => setEdit(f)}><Pencil size={16} aria-hidden /> Edit</button>
          {connected && f.active && <a className="btn" href={f.url} target="_blank" rel="noopener"><ExternalLink size={16} aria-hidden /> See it</a>}<button className="btn-icon" aria-label={`Delete ${f.name}`} onClick={() => setGone(f)}><Trash2 size={18} /></button></div>
      </Card>)}</div> : <Card><Empty title="No forms yet"><p>Start with the usual questions for a move and change them as you like.</p><button className="btn-primary mt-4" onClick={() => setEdit(starter)}>Make a form</button></Empty></Card>}
      {edit && <Editor form={edit} choices={choices} onClose={() => setEdit(null)} />}
      {code && <Code form={code} script={script} sites={sites} onClose={() => setCode(null)} />}
      {gone && <Confirm title={`Delete ${gone.name}?`} text="Its link and its place on your website stop working. Leads that came through it stay." action="Delete form" onClose={() => setGone(null)} onYes={() => router.delete(`/captured/forms/${gone.id}`, { preserveScroll: true, onSuccess: () => setGone(null) })} />}
    </Page>
  )
}
