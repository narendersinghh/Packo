import { Head, Link, router } from '@inertiajs/react'
import { Phone, Plus } from 'lucide-react'
import { useState } from 'react'
import { cx, plain, plus, useShared, when, type Paged } from '../lib'
import { CallForm, Due, TaskForm } from '../parts/forms'
import { Badge, Card, Empty, Field, go, Input, Modal, Page, Pager, Select, Tabs } from '../ui'

export default function Tasks({ tasks, filters, counts }: { tasks: Paged<any>; filters: Record<string, any>; counts: Record<string, number> }) {
  const { user, lookups } = useShared()
  const [edit, setEdit] = useState<any>(null)
  const [call, setCall] = useState<any>(null)
  const [later, setLater] = useState(false)
  const [due, setDue] = useState(plus(1))
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  const mark = (t: any, status: string) => router.put(`/tasks/${t.id}`, { status }, { preserveScroll: true, preserveState: true })
  return (
    <Page title="Tasks" actions={<>{filters.who === 'me' && counts.late > 0 && <button className="btn" onClick={() => setLater(true)}>Reschedule late tasks</button>}<button className="btn-primary" onClick={() => setEdit({})}><Plus size={17} aria-hidden /> New task</button></>}>
      <Head title="Tasks" />
      <div className="mb-3 flex flex-wrap gap-2">
        {user.manage && <Tabs label="Whose tasks" value={filters.who} onChange={who => set({ who })} items={[['me', 'Mine'], ['team', 'Team']]} />}
        <Tabs label="Show" value={filters.show} onChange={show => set({ show })} items={[['pending', `Open ${counts.pending}`], ['late', `Late ${counts.late}`], ['today', `Today ${counts.today}`], ['done', 'Done'], ['cancelled', 'Cancelled']]} />
        <Select aria-label="Type" className="mt-0! w-auto!" value={filters.type ?? ''} onChange={e => set({ type: e.target.value })}><option value="">Any type</option>{lookups.taskTypes.map(t => <option key={t}>{t}</option>)}</Select>
        <Select aria-label="Priority" className="mt-0! w-auto!" value={filters.priority ?? ''} onChange={e => set({ priority: e.target.value })}><option value="">Any priority</option>{['urgent', 'high', 'medium', 'low'].map(t => <option key={t} value={t}>{plain(t)}</option>)}</Select>
      </div>
      <Card flush>
        {tasks.data.length ? <ul className="divide-y divide-line">{tasks.data.map(t => (
          <li key={t.id} className="flex items-start gap-3 px-4 py-3">
            <label className="-mx-2.5 -my-1.5 cursor-pointer p-2.5"><input type="checkbox" className="block size-4.5 accent-brand" aria-label={`Done: ${t.title}`} checked={t.status === 'done'} onChange={e => mark(t, e.target.checked ? 'done' : 'pending')} /></label>
            <div className="min-w-0 flex-1"><button className={cx('text-left font-medium hover:underline', t.status !== 'pending' && 'text-muted line-through')} onClick={() => setEdit(t)}>{t.title}</button>
              <p className="flex flex-wrap items-center gap-x-2 text-sm text-muted">{t.lead && <Link className="link" href={`/leads/${t.lead.id}`}>{t.lead.name}</Link>}<span>{when(t.due_at)}</span>{t.status === 'pending' && <Due at={t.due_at} />}<span>{t.type}</span>{filters.who === 'team' && <span>{t.assignee?.name}</span>}</p></div>
            {['high', 'urgent'].includes(t.priority) && t.status === 'pending' && <Badge tone="warn">{plain(t.priority)}</Badge>}
            {t.lead && <button className="btn-icon" aria-label={`Call ${t.lead.name}`} onClick={() => setCall(t.lead)}><Phone size={18} /></button>}
          </li>))}</ul> : <Empty title={filters.show === 'late' ? 'Nothing is late' : 'No tasks here'}>{filters.show === 'late' ? null : 'Add one with New task, or on the page of a lead.'}</Empty>}
        <Pager of={tasks} filters={filters} />
      </Card>
      {edit && <TaskForm task={edit.id ? edit : undefined} onClose={() => setEdit(null)} />}
      {call && <CallForm lead={call} onClose={() => setCall(null)} />}
      {later && <Modal title={`Move ${counts.late} late tasks`} onClose={() => setLater(false)} footer={<button className="btn-primary" onClick={() => router.post('/tasks/reschedule', { due_at: due }, { preserveScroll: true, onSuccess: () => setLater(false) })}>Move tasks</button>}><Field label="New time for all of them"><Input type="datetime-local" value={due} onChange={e => setDue(e.target.value)} /></Field></Modal>}
    </Page>
  )
}
