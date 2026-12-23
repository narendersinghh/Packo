import { Component, type ErrorInfo, type ReactNode } from 'react'
import { sendError } from '../errors'

/** When a screen breaks, only that screen shows a message. The menu keeps working. */
export default class Guard extends Component<{ children: ReactNode; page: string }, { broken: boolean }> {
  state = { broken: false }
  static getDerivedStateFromError() { return { broken: true } }
  componentDidCatch(e: Error, info: ErrorInfo) { sendError(e, info.componentStack) }
  componentDidUpdate(before: { page: string }) { if (before.page !== this.props.page && this.state.broken) this.setState({ broken: false }) }
  render() {
    return this.state.broken ? (
      <div role="alert" className="mx-auto max-w-md px-5 py-24 text-center"><h1 className="text-2xl font-bold">This page stopped working</h1><p className="mt-2 text-muted">The problem has been sent to the error log. Loading the page again often helps.</p>
        <button className="btn-primary mt-5" onClick={() => location.reload()}>Load again</button></div>
    ) : this.props.children
  }
}
