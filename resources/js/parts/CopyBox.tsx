import { Copy } from 'lucide-react'
import { useState } from 'react'

/** Text to copy into another program. */
export default function CopyBox({ text, label, tall }: { text: string; label: string; tall?: boolean }) {
  const [copied, setCopied] = useState(false)
  return (
    <div>
      <pre tabIndex={0} aria-label={label} className={`overflow-y-auto wrap-anywhere whitespace-pre-wrap rounded-lg bg-soft p-3 font-mono text-[0.8125rem] leading-relaxed ${tall ? 'max-h-96' : 'max-h-40 whitespace-pre-wrap break-all'}`}>{text}</pre>
      <button type="button" className="btn mt-2" onClick={() => navigator.clipboard.writeText(text).then(() => setCopied(true))}><Copy size={16} aria-hidden /> {copied ? 'Copied' : `Copy ${label.toLowerCase()}`}</button>
    </div>
  )
}
