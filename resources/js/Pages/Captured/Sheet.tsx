import { Head, Link } from '@inertiajs/react'
import { when } from '../../lib'
import CaptureTabs from '../../parts/CaptureTabs'
import CopyBox from '../../parts/CopyBox'
import { Card, Note, Page } from '../../ui'

export default function Sheet({ script, last }: { script: string | null; last: string | null }) {
  return (
    <Page title="Google Sheet" note="New rows in your sheet become leads within 5 minutes.">
      <Head title="Google Sheet" />
      <CaptureTabs at="/captured/sheet" />
      {!script ? <Note tone="warn">Switch on Google Sheets in <Link className="font-semibold underline" href="/connections">Connections</Link> first. There you also choose which column holds what. The script then appears here.</Note> : <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title="How to set it up">
          <ol className="list-decimal space-y-2 pl-5">
            <li>Open your sheet. Its first row must hold the headings.</li><li>Choose Extensions, then Apps Script.</li><li>Delete what is there, paste the script and save it.</li>
            <li>Choose "startPacko" at the top and press Run. Google asks for permission once.</li><li>A new column "Packo" appears. Rows that were already there say "Old" and are not sent.</li><li>Add a test row. Within 5 minutes it says "Sent" and you see it under What arrived.</li>
          </ol>
          <p className="mt-3 text-muted">To send an old row, empty its "Packo" cell. Changes made to a row after it was sent are not sent again.</p>
          {last && <p className="mt-3 text-sm text-muted">Last received {when(last)}</p>}
        </Card>
        <Card title="Script"><Note tone="warn" className="mb-3">Keep it private. Anyone with this script can send enquiries to Packo, and people who can edit the sheet can read it.</Note><CopyBox tall label="Script" text={script} /></Card>
      </div>}
    </Page>
  )
}
