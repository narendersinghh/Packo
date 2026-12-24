import { router } from '@inertiajs/react'
import { useState } from 'react'
import { useShared, xsrf } from '../lib'
import { Field, Input, Modal, Note, Select } from '../ui'

// The last part finds a column only when no heading fits the first part, so "Sr number" never wins over "Mobile number".
const FIELDS: [string, string, RegExp, RegExp?][] = [['name', 'Name', /^((customer|client|lead|full|contact|party) ?)?name$|^contact person$/i, /name|customer/i], ['phone', 'Phone', /phone|mobile|whats/i, /contact(?! person)|number/i], ['email', 'Email', /mail/i], ['pickup_city', 'Pickup city', /from|pickup|origin/i, /city/i], ['drop_city', 'Drop city', /\bto$|drop|dest/i],
  ['home_size', 'Size', /size|bhk/i], ['move_date', 'Move date', /(mov|shift|pack|load)\w* ?date/i, /date/i], ['source', 'Source', /^((lead|enquiry) ?)?source$/i, /source/i], ['requirements', 'Requirements', /require|note|remark|message/i]]

export function guess(head: string[]): Record<string, number> {
  const used = new Set<number>(), found: Record<string, number> = {}
  for (const part of [2, 3] as const) FIELDS.forEach(f => {
    const re = f[part], i = re && found[f[0]] == null ? head.findIndex((h, n) => !used.has(n) && re.test(h.trim().replace(/[_\s]+/g, ' '))) : -1
    if (i >= 0) { found[f[0]] = i; used.add(i) }
  })
  return found
}

export function parseCsv(text: string): string[][] {
  const rows: string[][] = []
  let row: string[] = [], cell = '', quoted = false
  for (let i = 0; i < text.length; i++) {
    const c = text[i]
    if (quoted) { if (c === '"' && text[i + 1] === '"') { cell += '"'; i++ } else if (c === '"') quoted = false; else cell += c }
    else if (c === '"') quoted = true
    else if (c === ',') { row.push(cell); cell = '' }
    else if (c === '\n') { row.push(cell); rows.push(row); row = []; cell = '' }
    else if (c !== '\r') cell += c
  }
  row.push(cell); rows.push(row)
  return rows.filter(r => r.some(x => x.trim()))
}

export default function ImportLeads({ onClose }: { onClose: () => void }) {
  const { lookups } = useShared()
  const [rows, setRows] = useState<string[][]>([])
  const [map, setMap] = useState<Record<string, number>>({})
  const [source, setSource] = useState('')
  const [busy, setBusy] = useState(0)
  const [result, setResult] = useState<{ added: number; duplicates: number; errors: { row: number; message: string }[]; sources: string[] } | null>(null)
  const [error, setError] = useState('')
  const [head, ...body] = rows

  const read = async (file?: File) => {
    if (!file) return
    const text = await file.text()
    if (/^(PK\u0003\u0004|\uFFFD\uFFFD\u0011)/.test(text)) { setRows([]); setError('This is an Excel file. In Excel, choose Save as, then CSV, and use that file.'); return }
    const parsed = parseCsv(text.replace(/^\uFEFF/, ''))
    if (parsed.length < 2) { setRows([]); setError('The file needs a heading row and at least one lead.'); return }
    setError(''); setResult(null); setMap(guess(parsed[0])); setRows(parsed)
  }
  const send = async () => {
    const all = { added: 0, duplicates: 0, errors: [] as { row: number; message: string }[], sources: [] as string[] }
    for (let i = 0; i < body.length; i += 200) {
      setBusy(i + 1)
      const chunk = body.slice(i, i + 200).map(r => Object.fromEntries(Object.entries(map).filter(([, c]) => c >= 0).map(([k, c]) => [k, r[c] ?? ''])))
      const res = await fetch('/leads/import', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: JSON.stringify({ rows: chunk, source_id: source || null }) }).catch(() => null)
      if (!res?.ok) { setError(`The import stopped after row ${i + 1}. Leads before that are saved; import the file again to continue, repeats are skipped.`); break }
      const r = await res.json()
      all.added += r.added; all.duplicates += r.duplicates; all.sources = [...new Set([...all.sources, ...r.sources])]; all.errors.push(...r.errors.map((e: any) => ({ ...e, row: e.row + i + 2 })))
    }
    setBusy(0); setResult(all); router.reload()
  }
  return (
    <Modal wide title="Import leads" onClose={onClose} footer={result ? <button className="btn-primary" onClick={onClose}>Done</button> : <><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={!body.length || map.name == null || map.phone == null || !!busy} onClick={send}>{busy ? `Working on row ${busy}` : `Import ${body.length || ''} leads`}</button></>}>
      <div className="space-y-4">
        {error && <Note tone="bad">{error}</Note>}
        {result ? <><Note tone="good">{result.added} {result.added === 1 ? 'lead' : 'leads'} added. {result.duplicates} skipped because the phone number is already in Packo.</Note>
          {result.sources.length > 0 && <Note tone="warn">Packo does not know these sources, so the leads got {source ? 'the source you chose' : 'no source'}: {result.sources.slice(0, 10).join(', ')}. You can add sources in Settings.</Note>}
          {result.errors.length > 0 && <div><p className="font-semibold">{result.errors.length} rows need fixing</p><ul className="mt-1 text-muted">{result.errors.slice(0, 20).map(e => <li key={e.row}>Row {e.row}: {e.message}</li>)}</ul></div>}</>
          : <>
            <Field label="CSV file" hint="In Excel or Google Sheets, save or download the sheet as CSV first."><Input type="file" accept=".csv,text/csv" onChange={e => read(e.target.files?.[0])} /></Field>
            {head && <><div className="grid gap-3 sm:grid-cols-3">{FIELDS.map(([k, l]) => <Field key={k} label={l + (k === 'name' || k === 'phone' ? ' (needed)' : '')} hint={map[k] >= 0 ? `First: ${body[0]?.[map[k]] || 'empty'}` : undefined}>
              <Select value={map[k] ?? -1} onChange={e => { const n = { ...map }; +e.target.value < 0 ? delete n[k] : (n[k] = +e.target.value); setMap(n) }}><option value={-1}>Not in file</option>{head.map((h, i) => <option key={i} value={i}>{h || `Column ${i + 1}`}</option>)}</Select></Field>)}</div>
              <Field label="Source when the file has none"><Select value={source} onChange={e => setSource(e.target.value)}><option value="">Not known</option>{lookups.sources.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field></>}
          </>}
      </div>
    </Modal>
  )
}
