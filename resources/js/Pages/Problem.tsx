import { Head, Link } from '@inertiajs/react'

const TEXT: Record<number, [string, string]> = {
  403: ['You do not have permission', 'Ask your admin if you need to open this page.'],
  404: ['Page not found', 'It may have been deleted, or the address may be wrong.'],
  500: ['Something went wrong', 'It has been recorded so that it can be fixed. Please try again.'],
}

export default function Problem({ status }: { status: number }) {
  const [title, text] = TEXT[status] ?? TEXT[500]
  return <div className="mx-auto max-w-md px-5 py-24 text-center"><Head title={title} /><h1 className="text-2xl font-bold">{title}</h1><p className="mt-2 text-muted">{text}</p><Link href="/" className="btn mt-5">Go to the dashboard</Link></div>
}
