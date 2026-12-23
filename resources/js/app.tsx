import { createInertiaApp } from '@inertiajs/react'
import type { ComponentType } from 'react'
import { createRoot } from 'react-dom/client'
import Layout from './layout'

const pages = import.meta.glob<{ default: ComponentType<any> & { layout?: unknown } }>('./Pages/**/*.tsx')

createInertiaApp({
  title: t => (t ? `${t} | Packo` : 'Packo'),
  progress: false,
  resolve: async name => {
    const page = (await pages[`./Pages/${name}.tsx`]()).default as any
    page.layout ??= (children: React.ReactNode) => <Layout>{children}</Layout>
    return page
  },
  setup: ({ el, App, props }) => createRoot(el!).render(<App {...props} />),
})
