import type { CSSProperties, ReactNode } from 'react';
import { AMBER_700, BLUE_DARK, GREEN_700, RED_700, SLATE_700 } from '@/theme';

// Every tone clears WCAG AA (>= 4.5:1) on white and on the pale status
// surfaces used by the admin tables.
export type StatusTone = 'success' | 'danger' | 'warning' | 'info' | 'neutral';

const TONE_COLOR: Record<StatusTone, string> = {
    success: GREEN_700,
    danger: RED_700,
    warning: AMBER_700,
    info: BLUE_DARK,
    neutral: SLATE_700,
};

/**
 * Plain colored status label. No icon, no badge, no background: the caller
 * supplies layout while the tone supplies an AA-readable color.
 */
export interface StatusTextProps {
    tone?: StatusTone;
    className?: string;
    style?: CSSProperties;
    children?: ReactNode;
}

export default function StatusText({ tone = 'neutral', className, style, children }: StatusTextProps) {
    return (
        <span className={className} style={{ color: TONE_COLOR[tone] ?? SLATE_700, ...style }}>
            {children}
        </span>
    );
}
