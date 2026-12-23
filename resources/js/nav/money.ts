import { BellRing, CalendarPlus, ChartColumn, Mail } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Work', href: '/calendar-feed', label: 'Phone calendar', icon: CalendarPlus, after: '/calendar' },
  { group: 'Money', href: '/reminders', label: 'Payment reminders', icon: BellRing, only: 'manage', after: '/payments' },
  { group: 'Money', href: '/money-reports', label: 'Money reports', icon: ChartColumn, after: '/reminders' },
  { group: 'Manage', href: '/email-templates', label: 'Email templates', icon: Mail, only: 'manage', after: '/team' },
] satisfies NavItem[]
