import { cx, when } from '../lib'

export interface RunStep { id: number; position: number; result: string; detail: string | null; created_at: string }
const MARK: Record<string, [string, string]> = { done: ['Done', 'text-good'], skipped: ['Left out', 'text-warn'], failed: ['Failed', 'text-bad'], started: ['Busy', 'text-muted'] }

/** What an automation did, step by step. */
export default function RunLog({ steps }: { steps: RunStep[] }) {
  return <ol className="space-y-1 text-sm">{steps.map(s => <li key={s.id} className="break-words"><span className={cx('font-semibold', MARK[s.result]?.[1])}>{MARK[s.result]?.[0] ?? s.result}</span>{s.detail && `: ${s.detail}`}<span className="text-muted">, {when(s.created_at)}</span></li>)}</ol>
}
export const RUN_WORDS: Record<string, string> = { waiting: 'Waiting', running: 'Busy', done: 'Finished', stopped: 'Stopped' }
