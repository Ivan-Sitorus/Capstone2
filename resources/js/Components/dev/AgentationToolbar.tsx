import type { ErrorInfo, ReactNode } from 'react';
import { Component, Suspense, lazy } from 'react';

/**
 * Dev-only Agentation toolbar.
 *
 * Vite statically replaces `import.meta.env.DEV` with `false` for production
 * builds, so this ternary collapses to `null` and Rollup's tree-shaking drops
 * the guarded `import('agentation')` entirely. That keeps the toolbar (and its
 * large payload) out of the production bundle without any extra Vite config.
 *
 * Never import `agentation` at module top level: a static import would be
 * bundled in production even though the component is guarded.
 */
const LazyAgentation = import.meta.env.DEV
    ? lazy(() => import('agentation').then((module) => ({ default: module.Agentation })))
    : null;

interface AgentationErrorBoundaryProps {
    children: ReactNode;
}

interface AgentationErrorBoundaryState {
    failed: boolean;
}

/**
 * The toolbar is optional dev tooling. If its lazy chunk fails to load
 * (e.g. Vite's "504 Outdated Optimize Dep" during dependency re-optimization),
 * hide the toolbar instead of unmounting the whole Inertia app.
 */
class AgentationErrorBoundary extends Component<AgentationErrorBoundaryProps, AgentationErrorBoundaryState> {
    override state: AgentationErrorBoundaryState = { failed: false };

    static getDerivedStateFromError(): AgentationErrorBoundaryState {
        return { failed: true };
    }

    override componentDidCatch(error: Error, _errorInfo: ErrorInfo) {
        console.warn('[Agentation] toolbar disabled for this page:', error.message);
    }

    override render() {
        return this.state.failed ? null : this.props.children;
    }
}

export default function AgentationToolbar() {
    if (!LazyAgentation) {
        return null;
    }

    return (
        <AgentationErrorBoundary>
            <Suspense fallback={null}>
                {/*
                 * `endpoint` is required for MCP. Without it annotations only live
                 * in localStorage and never reach the agent (agentation issue #173).
                 * Do not pass `sessionId` here: the toolbar creates a session on
                 * first load and rejoins it from localStorage on refresh.
                 */}
                <LazyAgentation endpoint="http://localhost:4747" />
            </Suspense>
        </AgentationErrorBoundary>
    );
}
