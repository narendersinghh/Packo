import type { Tone } from '../ui'

export const QUOTE_TONE: Record<string, Tone> = { draft: 'plain', sent: 'info', accepted: 'good', rejected: 'bad', superseded: 'plain', expired: 'warn' }
export const PAY_TONE: Record<string, Tone> = { draft: 'plain', unpaid: 'warn', partial: 'info', paid: 'good', issued: 'info' }
/** The same words as the filters on the Invoices page. */
export const PAY_WORD: Record<string, string> = { draft: 'Draft', unpaid: 'Unpaid', partial: 'Part paid', paid: 'Paid', issued: 'Issued' }
export const JOB_TONE: Record<string, Tone> = { booked: 'info', packing: 'warn', loaded: 'warn', in_transit: 'warn', delivered: 'good', closed: 'plain', cancelled: 'bad' }
