import { CalendarRange, CarFront, ChartNoAxesCombined, Handshake, HardHat, Package, ReceiptIndianRupee } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Moving', href: '/dispatch', label: 'Dispatch', icon: CalendarRange, after: '/jobs' },
  { group: 'Moving', href: '/vehicles', label: 'Vehicles', icon: CarFront, only: 'manage', after: '/dispatch' },
  { group: 'Moving', href: '/workers', label: 'Workers', icon: HardHat, only: 'manage', after: '/vehicles' },
  { group: 'Moving', href: '/vendors', label: 'Vendors', icon: Handshake, only: 'manage', after: '/workers' },
  { group: 'Moving', href: '/materials', label: 'Materials', icon: Package, only: 'manage', after: '/vendors' },
  { group: 'Moving', href: '/expenses', label: 'Expenses', icon: ReceiptIndianRupee, only: 'manage', after: '/materials' },
  { group: 'Moving', href: '/profit', label: 'Profit', icon: ChartNoAxesCombined, only: 'manage', after: '/expenses' },
] satisfies NavItem[]
