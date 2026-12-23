import { createInertiaApp } from '@inertiajs/react'
import type { ComponentType } from 'react'
import { createRoot } from 'react-dom/client'
import { sendError, watchErrors } from './errors'
import Layout from './layout'

const pages = import.meta.glob<{ default: ComponentType<any> & { layout?: unknown } }>('./Pages/**/*.tsx')

watchErrors()
createInertiaApp({
  title: t => (t ? `${t} | Packo` : 'Packo'),
  progress: false,
  resolve: async name => {
    const page = (await pages[`./Pages/${name}.tsx`]()).default as any
    page.layout ??= (children: React.ReactNode) => <Layout>{children}</Layout>
    return page
  },
  setup: ({ el, App, props }) => createRoot(el!, { onUncaughtError: (e, info) => sendError(e, info.componentStack) }).render(<App {...props} />),
})
