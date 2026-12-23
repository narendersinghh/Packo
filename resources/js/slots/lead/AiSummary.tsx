import { router } from '@inertiajs/react'
import { Sparkles } from 'lucide-react'
import { useState } from 'react'
import { plus, when, type Lead } from '../../lib'
import { AiProblem } from '../../parts/ai'
import { Card } from '../../ui'

export const order = 20
export default function AiSummary({ record, data }: { record: Lead; data: { problem: string | null; made: { summary: string; next_step: string; updated_at: string; by: string | null } | null } }) {
  const [busy, setBusy] = useState(false)
  const [added, setAdded] = useState(false)
  const m = data.made
  const make = () => router.post(`/leads/${record.id}/ai-summary`, {}, { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => { setBusy(false); setAdded(false) } })
  return (
    <Card title="Summary">
      {m ? <><p className="break-words whitespace-pre-line">{m.summary}</p>
        <p className="mt-3 text-sm text-muted">Suggested next step</p><p className="font-medium break-words">{m.next_step}</p>
        <p className="mt-2 text-sm text-muted">Written by AI {when(m.updated_at)}{m.by && `, asked by ${m.by}`}. Check it before you rely on it.</p></>
        : !data.problem && <p className="text-muted">AI reads this lead and writes a short summary with a next step.</p>}
      <AiProblem text={data.problem} className="mt-1 text-sm" />
      <div className="mt-3 flex flex-wrap gap-2">
        {!data.problem && <button className="btn" disabled={busy} onClick={make}><Sparkles size={16} aria-hidden /> {busy ? 'Writing...' : m ? 'Write again' : 'Write a summary'}</button>}
        {m && <button className="btn" disabled={added} onClick={() => router.post('/tasks', { title: m.next_step.slice(0, 160), type: 'Follow up', priority: 'medium', due_at: plus(1), lead_id: record.id }, { preserveScroll: true, preserveState: true, onSuccess: () => setAdded(true) })}>{added ? 'Task added' : 'Add as task for tomorrow'}</button>}
      </div>
    </Card>
  )
}
