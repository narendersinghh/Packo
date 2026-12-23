import { Link } from '@inertiajs/react'
import { MessageSquareText } from 'lucide-react'
import { useState } from 'react'
import { Conversation, TemplateForm, usePulse, type Chat, type Reply } from '../../parts/Chat'
import { Card, Empty, Note } from '../../ui'

export const tab: [string, string] = ['whatsapp', 'WhatsApp']

export default function WhatsApp({ record, data }: { record: { id: number }; data: { chat: Chat | null; elsewhere: boolean; pulse: number; usable: boolean; refused: boolean; replies: Reply[] } }) {
  const [open, setOpen] = useState(false)
  usePulse(data.pulse, ['extras'])
  if (data.elsewhere) return <Note>Another lead with the same phone number already has this WhatsApp chat, and it belongs to someone else in your team. Ask a manager to join the two.</Note>
  if (data.chat) return (
    <Card title="WhatsApp" flush actions={<Link className="link text-sm" href={`/inbox/${data.chat.id}`}>Open in the inbox</Link>}>
      <Conversation key={data.chat.id} chat={data.chat} replies={data.replies} className="mt-2 h-[70dvh] max-h-[44rem] overflow-hidden rounded-b-xl border-t border-line" />
    </Card>
  )
  return (
    <Card>
      <Empty title="No WhatsApp chat yet">{data.refused ? 'This customer asked not to be contacted.' : !data.usable ? 'The phone number of this lead does not work for WhatsApp. Correct it first.' : <>The first message has to be an approved template. When the customer answers, you can write freely for 24 hours.
        <span className="mt-4 block"><button className="btn-primary" onClick={() => setOpen(true)}><MessageSquareText size={17} aria-hidden /> Send a template</button></span></>}</Empty>
      {open && <TemplateForm lead={record.id} onClose={() => setOpen(false)} />}
    </Card>
  )
}
