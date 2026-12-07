import type { ReactNode } from 'react';
import { useEffect, useRef } from 'react';
import { X } from 'lucide-react';
import { cx } from './utils';

export type ModalPresentation = 'dialog' | 'sheet';

export interface ModalProps {
    open?: boolean;
    onClose?: () => void;
    title?: string;
    children?: ReactNode;
    footer?: ReactNode;
    presentation?: ModalPresentation;
    className?: string;
    closeLabel?: string;
}

/**
 * Modal / bottom sheet aksesibel.
 * - Escape menutup, klik scrim menutup, body scroll dikunci selama terbuka.
 * - Presentasi `sheet` menjadi bottom sheet di layar < 480px.
 */
export default function Modal({
    open = true,
    onClose,
    title,
    children,
    footer,
    presentation = 'dialog',
    className,
    closeLabel = 'Tutup',
}: ModalProps) {
    const closeRef = useRef<HTMLButtonElement>(null);
    const onCloseRef = useRef<(() => void) | undefined>(onClose);

    useEffect(() => {
        onCloseRef.current = onClose;
    }, [onClose]);

    useEffect(() => {
        if (!open) return undefined;

        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        closeRef.current?.focus();

        function handleKeyDown(event: KeyboardEvent) {
            if (event.key === 'Escape') onCloseRef.current?.();
        }

        document.addEventListener('keydown', handleKeyDown);
        return () => {
            document.removeEventListener('keydown', handleKeyDown);
            document.body.style.overflow = previousOverflow;
        };
    }, [open]);

    if (!open) return null;

    return (
        <div
            className="ds-modal"
            data-presentation={presentation}
            role="presentation"
            onClick={(event) => {
                if (event.target === event.currentTarget) onClose?.();
            }}
        >
            <div className={cx('ds-modal__dialog', className)} role="dialog" aria-modal="true" aria-label={title}>
                <div className="ds-modal__header">
                    {title ? <h2 className="ds-modal__title">{title}</h2> : <span />}
                    <button
                        ref={closeRef}
                        type="button"
                        className="ds-modal__close"
                        onClick={onClose}
                        aria-label={closeLabel}
                    >
                        <X size={15} aria-hidden="true" />
                    </button>
                </div>

                <div className="ds-modal__body">{children}</div>

                {footer && <div className="ds-modal__footer">{footer}</div>}
            </div>
        </div>
    );
}
