import { SuggestedCard, type Suggested } from '../../parts/ai'

export const order = 10
export default ({ data }: { data: Suggested }) => <SuggestedCard key={data.id} turn={data} title="Suggested WhatsApp reply" />
