import { BellRing } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Money', href: '/reminders', label: 'Payment reminders', icon: BellRing, only: 'manage', after: '/payments' },
] satisfies NavItem[]
