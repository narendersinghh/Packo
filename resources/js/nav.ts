import { BarChart3, BellRing, Bot, Building2, CalendarDays, CalendarRange, Calculator, CarFront, CheckSquare, ClipboardList, FileText, Handshake, HardHat, History, House, Inbox, IndianRupee, KeyRound, ListChecks, Mail, Megaphone, MessageCircle, Package, Palette, PhoneCall, Plug, ReceiptIndianRupee, Settings, ShieldAlert, ShieldCheck, Smartphone, Sparkles, Star, TrendingUp, Truck, Users, UsersRound, Wallet, Warehouse, Workflow, type LucideIcon } from 'lucide-react'

export interface NavItem { href: string; label: string; icon: LucideIcon; only?: 'admin' | 'manage'; /** Other addresses that belong to this page. */ also?: string[] }

/** The whole menu. Groups are the buttons on the strip: short words, at most eight. Put a new page in the group where people would look for it. */
export const NAV: { group: string; title?: string; icon: LucideIcon; items: NavItem[] }[] = [
  { group: 'Home', icon: House, items: [
    { href: '/', label: 'Dashboard', icon: House }, { href: '/tasks', label: 'Tasks', icon: CheckSquare }, { href: '/calendar', label: 'Calendar', icon: CalendarDays, also: ['/calendar-feed'] }, { href: '/assistant', label: 'Assistant', icon: Sparkles }] },
  { group: 'Sales', icon: Users, items: [
    { href: '/leads', label: 'Leads', icon: Users, also: ['/surveys'] }, { href: '/captured', label: 'Captured leads', icon: Inbox, only: 'manage' }, { href: '/quotations', label: 'Quotations', icon: ClipboardList },
    { href: '/calls', label: 'Next call', icon: PhoneCall }, { href: '/calls/lists', label: 'Call lists', icon: ListChecks, only: 'manage' }, { href: '/calls/phones', label: 'Call tracker', icon: Smartphone }] },
  { group: 'Chats', title: 'Chats and AI', icon: MessageCircle, items: [
    { href: '/inbox', label: 'Inbox', icon: MessageCircle }, { href: '/campaigns', label: 'Campaigns', icon: Megaphone, only: 'manage' }, { href: '/automations', label: 'Automations', icon: Workflow, only: 'manage' },
    { href: '/bots', label: 'Bot flows', icon: ListChecks, only: 'manage' }, { href: '/ai', label: 'AI', icon: Bot, only: 'manage' }] },
  { group: 'Moves', icon: Truck, items: [
    { href: '/jobs', label: 'Jobs', icon: Truck }, { href: '/dispatch', label: 'Dispatch', icon: CalendarRange }, { href: '/warehouse', label: 'Storage', icon: Warehouse }, { href: '/claims', label: 'Damage claims', icon: ShieldAlert }, { href: '/feedback', label: 'Feedback', icon: Star }] },
  { group: 'Fleet', title: 'Vehicles and people', icon: CarFront, items: [
    { href: '/vehicles', label: 'Vehicles', icon: CarFront, only: 'manage' }, { href: '/workers', label: 'Workers', icon: HardHat, only: 'manage' }, { href: '/vendors', label: 'Vendors', icon: Handshake, only: 'manage' }, { href: '/materials', label: 'Materials', icon: Package, only: 'manage' }] },
  { group: 'Money', icon: IndianRupee, items: [
    { href: '/invoices', label: 'Invoices', icon: FileText }, { href: '/payments', label: 'Payments', icon: Wallet }, { href: '/reminders', label: 'Payment reminders', icon: BellRing, only: 'manage' }, { href: '/expenses', label: 'Expenses', icon: ReceiptIndianRupee, only: 'manage' }] },
  { group: 'Reports', icon: BarChart3, items: [
    { href: '/reports', label: 'Leads', icon: Users }, { href: '/reports/calls', label: 'Calls', icon: PhoneCall }, { href: '/ad-report', label: 'Ads', icon: Megaphone }, { href: '/reports?tab=money', label: 'Money', icon: Wallet },
    { href: '/money-reports', label: 'Dues and GST', icon: FileText }, { href: '/profit', label: 'Profit', icon: TrendingUp, only: 'manage' }] },
  { group: 'Setup', icon: Settings, items: [
    { href: '/settings', label: 'Settings', icon: Settings, only: 'admin' }, { href: '/team', label: 'Team', icon: UsersRound, only: 'admin' }, { href: '/branches', label: 'Branches', icon: Building2, only: 'admin' }, { href: '/rate-cards', label: 'Rate cards', icon: Calculator, only: 'admin' },
    { href: '/email-templates', label: 'Email templates', icon: Mail, only: 'manage' }, { href: '/moving-settings', label: 'Risk and claims', icon: ShieldCheck, only: 'admin' }, { href: '/connections', label: 'Connections', icon: Plug, only: 'admin' },
    { href: '/design', label: 'Design', icon: Palette, only: 'admin' }, { href: '/logs', label: 'Logs', icon: History, only: 'admin' }, { href: '/security', label: 'Password and login', icon: KeyRound }] },
]
