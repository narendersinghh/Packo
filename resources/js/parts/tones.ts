import type { Tone } from '../ui'

export const QUOTE_TONE: Record<string, Tone> = { draft: 'plain', sent: 'info', accepted: 'good', rejected: 'bad', superseded: 'plain', expired: 'warn' }
export const PAY_TONE: Record<string, Tone> = { draft: 'plain', unpaid: 'warn', partial: 'info', paid: 'good', issued: 'info' }
export const JOB_TONE: Record<string, Tone> = { booked: 'info', packing: 'warn', loaded: 'warn', in_transit: 'warn', delivered: 'good', closed: 'plain', cancelled: 'bad' }
