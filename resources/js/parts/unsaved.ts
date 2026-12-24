import { router } from '@inertiajs/react'
import { useEffect } from 'react'

/** Asks before someone leaves a page with work that is not saved. Saving itself is not a "get", so it never asks. */
export function useUnsaved(dirty: boolean, question = 'Leave without saving your changes?') {
  useEffect(() => {
    if (!dirty) return
    const stay = (e: BeforeUnloadEvent) => e.preventDefault()
    addEventListener('beforeunload', stay)
    const off = router.on('before', e => { if (e.detail.visit.method === 'get' && !e.detail.visit.prefetch && !confirm(question)) e.preventDefault() })
    return () => { removeEventListener('beforeunload', stay); off() }
  }, [dirty, question])
}
