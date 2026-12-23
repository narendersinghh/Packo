import { Head, router, useForm } from '@inertiajs/react'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import Variables from '../parts/Variables'
import { Area, Card, Confirm, Empty, Field, Input, Modal, Note, Page } from '../ui'

interface Template { id?: number; name: string; subject: string; body: string }

function Edit({ item, variables, onClose }: { item: Template; variables: Record<string, string>; onClose: () => void }) {
  const f = useForm({ id: item.id ?? null, name: item.name, subject: item.subject, body: item.body })
  return (
    <Modal wide title={item.id ? 'Edit template' : 'New template'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post('/email-templates', { preserveScroll: true, onSuccess: onClose })}>Save template</button></>}>
      <div className="space-y-3">
        <Field label="Name for staff" error={f.errors.name}><Input data-focus value={f.data.name} onChange={e => f.setData('name', e.target.value)} /></Field>
        <Field label="Subject" error={f.errors.subject}><Input value={f.data.subject} onChange={e => f.setData('subject', e.target.value)} /></Field>
        <Field label="Message" error={f.errors.body}><Area rows={10} value={f.data.body} onChange={e => f.setData('body', e.target.value)} /></Field>
        <Variables items={variables} onPick={t => f.setData('body', `${f.data.body}${t}`)} />
      </div>
    </Modal>
  )
}

export default function EmailTemplates({ templates, variables, connected }: { templates: Template[]; variables: Record<string, string>; connected: boolean }) {
  const [edit, setEdit] = useState<Template | null>(null)
  const [del, setDel] = useState<Template | null>(null)
  return (
    <Page title="Email templates" note="Ready texts for the Email tab of a lead." actions={<button className="btn-primary" onClick={() => setEdit({ name: '', subject: '', body: '' })}><Plus size={16} aria-hidden /> New template</button>}>
      <Head title="Email templates" />
      {!connected && <Note className="mb-4">Email is not connected yet. An admin can connect your mailbox on the Connections page.</Note>}
      <Card flush>{templates.length ? <ul className="divide-y divide-line">{templates.map(t => <li key={t.id} className="flex items-start justify-between gap-3 px-4 py-3"><div className="min-w-0"><p className="font-medium">{t.name}</p><p className="break-words text-muted">{t.subject}</p></div><span className="flex"><button className="btn-icon" aria-label={`Edit ${t.name}`} onClick={() => setEdit(t)}><Pencil size={17} /></button><button className="btn-icon" aria-label={`Delete ${t.name}`} onClick={() => setDel(t)}><Trash2 size={17} /></button></span></li>)}</ul> : <Empty title="No templates yet" />}</Card>
      {edit && <Edit item={edit} variables={variables} onClose={() => setEdit(null)} />}
      {del && <Confirm title={`Delete ${del.name}?`} text="Emails already sent with it stay as they are." action="Delete" onClose={() => setDel(null)} onYes={() => { router.delete(`/email-templates/${del.id}`, { preserveScroll: true }); setDel(null) }} />}
    </Page>
  )
}
