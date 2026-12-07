import { createRef } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import DateText from '@/Components/ui/ds/DateText';
import EmptyState from '@/Components/ui/ds/EmptyState';
import Modal from '@/Components/ui/ds/Modal';
import Select from '@/Components/ui/ds/Select';
import Skeleton from '@/Components/ui/ds/Skeleton';
import Tabs from '@/Components/ui/ds/Tabs';
import Textarea from '@/Components/ui/ds/Textarea';
import Toast, { ToastRegion } from '@/Components/ui/ds/Toast';

describe('Modal', () => {
    it('renders title, body, and footer inside an aria-modal dialog and focuses the close button', () => {
        const { container } = render(
            <Modal title="Konfirmasi" footer={<button type="button">Simpan</button>} presentation="sheet">
                <p>Isi dialog</p>
            </Modal>,
        );

        const dialog = screen.getByRole('dialog', { name: 'Konfirmasi' });
        expect(dialog).toHaveAttribute('aria-modal', 'true');
        expect(dialog).toHaveTextContent('Isi dialog');
        expect(screen.getByRole('button', { name: 'Simpan' })).toBeInTheDocument();
        expect(container.querySelector('.ds-modal')).toHaveAttribute('data-presentation', 'sheet');
        expect(screen.getByRole('button', { name: 'Tutup' })).toHaveFocus();
    });

    it('locks body scroll while open and restores it after unmount', () => {
        document.body.style.overflow = 'scroll';

        const { unmount } = render(<Modal title="Scroll">Isi</Modal>);
        expect(document.body.style.overflow).toBe('hidden');

        unmount();
        expect(document.body.style.overflow).toBe('scroll');
    });

    it('closes on Escape and on a backdrop click but not on an inner click', () => {
        const onClose = vi.fn();
        const { container } = render(
            <Modal title="Tutup" onClose={onClose}>
                <p>Konten</p>
            </Modal>,
        );

        fireEvent.click(screen.getByText('Konten'));
        expect(onClose).not.toHaveBeenCalled();

        const backdrop = container.querySelector('.ds-modal') as HTMLElement;
        fireEvent.click(backdrop);
        expect(onClose).toHaveBeenCalledTimes(1);

        fireEvent.keyDown(document, { key: 'Escape' });
        expect(onClose).toHaveBeenCalledTimes(2);
    });

    it('uses the latest onClose handler while open and supports a custom close label', () => {
        const first = vi.fn();
        const second = vi.fn();
        const { rerender } = render(<Modal title="Ganti" onClose={first} closeLabel="Tutup panel" />);

        rerender(<Modal title="Ganti" onClose={second} closeLabel="Tutup panel" />);
        fireEvent.keyDown(document, { key: 'Escape' });

        expect(first).not.toHaveBeenCalled();
        expect(second).toHaveBeenCalledTimes(1);
        expect(screen.getByRole('button', { name: 'Tutup panel' })).toBeInTheDocument();
    });

    it('renders nothing while closed and releases listeners', () => {
        const onClose = vi.fn();
        const { container } = render(
            <Modal open={false} onClose={onClose} title="Tersembunyi">
                Isi
            </Modal>,
        );

        expect(container).toBeEmptyDOMElement();
        fireEvent.keyDown(document, { key: 'Escape' });
        expect(onClose).not.toHaveBeenCalled();
    });
});

describe('Tabs', () => {
    const items = [
        { key: 'all', label: 'Semua' },
        { key: 'pending', label: 'Pending' },
        { key: 'done', label: 'Selesai' },
    ];

    it('exposes tab semantics and selects a tab on click', () => {
        const onChange = vi.fn();
        render(<Tabs items={items} value="pending" onChange={onChange} label="Filter status" />);

        const tablist = screen.getByRole('tablist', { name: 'Filter status' });
        expect(tablist).toHaveAttribute('data-tone', 'surface');

        const tabs = screen.getAllByRole('tab');
        expect(tabs.map((tab) => tab.getAttribute('aria-selected'))).toEqual(['false', 'true', 'false']);
        expect(tabs.map((tab) => tab.getAttribute('tabindex'))).toEqual(['-1', '0', '-1']);

        fireEvent.click(screen.getByRole('tab', { name: 'Selesai' }));
        expect(onChange).toHaveBeenCalledWith('done');
    });

    it('moves selection and focus with ArrowRight, ArrowLeft, Home, and End', () => {
        const onChange = vi.fn();
        render(<Tabs items={items} value="pending" onChange={onChange} tone="default" />);

        const tablist = screen.getByRole('tablist', { name: 'Filter' });
        const [all, pending, done] = screen.getAllByRole('tab');

        fireEvent.keyDown(tablist, { key: 'ArrowRight' });
        expect(onChange).toHaveBeenLastCalledWith('done');
        expect(done).toHaveFocus();

        fireEvent.keyDown(tablist, { key: 'ArrowLeft' });
        expect(onChange).toHaveBeenLastCalledWith('all');
        expect(all).toHaveFocus();

        fireEvent.keyDown(tablist, { key: 'Home' });
        expect(onChange).toHaveBeenLastCalledWith('all');

        fireEvent.keyDown(tablist, { key: 'End' });
        expect(onChange).toHaveBeenLastCalledWith('done');
        expect(pending).toBeInTheDocument();
    });

    it('wraps arrow navigation and ignores unrelated keys or unknown values', () => {
        const onChange = vi.fn();
        const { rerender } = render(<Tabs items={items} value="all" onChange={onChange} />);
        const tablist = screen.getByRole('tablist');

        fireEvent.keyDown(tablist, { key: 'ArrowLeft' });
        expect(onChange).toHaveBeenLastCalledWith('done');

        onChange.mockClear();
        fireEvent.keyDown(tablist, { key: 'Enter' });
        expect(onChange).not.toHaveBeenCalled();

        rerender(<Tabs items={items} value="missing" onChange={onChange} />);
        fireEvent.keyDown(screen.getByRole('tablist'), { key: 'ArrowRight' });
        expect(onChange).not.toHaveBeenCalled();
    });

    it('renders a caller className alongside the ds-tabs block', () => {
        render(<Tabs items={items} value="all" onChange={vi.fn()} className="history-tabs" />);

        expect(screen.getByRole('tablist')).toHaveClass('ds-tabs', 'history-tabs');
    });
});

describe('Toast', () => {
    it('renders a status message with the default info tone', () => {
        render(<Toast>Pesanan tersimpan</Toast>);

        const toast = screen.getByRole('status');
        expect(toast).toHaveAttribute('data-tone', 'info');
        expect(toast).toHaveTextContent('Pesanan tersimpan');
    });

    it('passes tone, icon, className, and extra attributes through', () => {
        render(
            <Toast tone="danger" icon={<span aria-label="ikon">!</span>} className="extra" data-testid="toast">
                Gagal
            </Toast>,
        );

        const toast = screen.getByTestId('toast');
        expect(toast).toHaveAttribute('data-tone', 'danger');
        expect(toast).toHaveClass('ds-toast', 'extra');
        expect(screen.getByLabelText('ikon')).toBeInTheDocument();
    });

    it('announces a polite toast region', () => {
        render(
            <ToastRegion>
                <Toast>Info</Toast>
            </ToastRegion>,
        );

        expect(screen.getByRole('status').parentElement).toHaveAttribute('aria-live', 'polite');
    });
});

describe('Select', () => {
    it('associates the label and hint and forwards the ref', () => {
        const ref = createRef<HTMLSelectElement>();
        render(
            <Select ref={ref} label="Kategori" hint="Pilih satu" defaultValue="kopi">
                <option value="kopi">Kopi</option>
                <option value="teh">Teh</option>
            </Select>,
        );

        const select = screen.getByLabelText(/Kategori/);
        expect(select).toBe(ref.current);
        expect(select).toHaveValue('kopi');
        expect(select).not.toHaveAttribute('aria-invalid');

        const hint = screen.getByText('Pilih satu');
        expect(select).toHaveAttribute('aria-describedby', hint.id);
    });

    it('prefers an error over a hint and marks the field required', () => {
        render(
            <Select label="Kategori" hint="Pilih satu" error="Kategori wajib dipilih" required>
                <option value="">-</option>
            </Select>,
        );

        const select = screen.getByLabelText(/Kategori/);
        const error = screen.getByText('Kategori wajib dipilih');

        expect(select).toBeRequired();
        expect(select).toHaveAttribute('aria-invalid', 'true');
        expect(select).toHaveAttribute('aria-describedby', error.id);
        expect(screen.queryByText('Pilih satu')).not.toBeInTheDocument();
        expect(screen.getByText('*')).toBeInTheDocument();
    });

    it('keeps a caller-supplied id and wrapper className', () => {
        const { container } = render(
            <Select id="category" label="Kategori" wrapperClassName="extra">
                <option value="1">Satu</option>
            </Select>,
        );

        expect(screen.getByLabelText(/Kategori/)).toHaveAttribute('id', 'category');
        expect(container.querySelector('.ds-field')).toHaveClass('extra');
    });
});

describe('Textarea', () => {
    it('associates the label, hint, and default rows', () => {
        render(<Textarea label="Catatan" hint="Opsional" />);

        const textarea = screen.getByLabelText(/Catatan/);
        expect(textarea).toHaveAttribute('rows', '4');
        expect(textarea).toHaveAttribute('aria-describedby', screen.getByText('Opsional').id);
    });

    it('marks errors, requires the field, and supports custom rows and refs', () => {
        const ref = createRef<HTMLTextAreaElement>();
        render(<Textarea ref={ref} label="Catatan" error="Catatan terlalu panjang" rows={2} required />);

        const textarea = screen.getByLabelText(/Catatan/);
        expect(textarea).toBe(ref.current);
        expect(textarea).toHaveAttribute('rows', '2');
        expect(textarea).toHaveAttribute('aria-invalid', 'true');
        expect(textarea).toBeRequired();
        expect(textarea).toHaveAttribute('aria-describedby', screen.getByText('Catatan terlalu panjang').id);
    });
});

describe('EmptyState', () => {
    it('renders the icon, copy, action, and children', () => {
        const { container } = render(
            <EmptyState
                icon={<span>ikon</span>}
                title="Belum ada pesanan"
                description="Pesanan akan muncul di sini"
                action={<button type="button">Muat ulang</button>}
                className="custom"
            >
                <p>Tambahan</p>
            </EmptyState>,
        );

        expect(screen.getByText('Belum ada pesanan')).toHaveClass('ds-empty__title');
        expect(screen.getByText('Pesanan akan muncul di sini')).toHaveClass('ds-empty__desc');
        expect(screen.getByRole('button', { name: 'Muat ulang' })).toBeInTheDocument();
        expect(screen.getByText('Tambahan')).toBeInTheDocument();
        expect(container.querySelector('.ds-empty__icon')).toHaveAttribute('aria-hidden', 'true');
        expect(container.querySelector('.ds-empty')).toHaveClass('custom');
    });

    it('renders only the container when every slot is empty', () => {
        const { container } = render(<EmptyState />);

        expect(container.querySelector('.ds-empty')).toBeInTheDocument();
        expect(container.querySelector('.ds-empty__title')).not.toBeInTheDocument();
        expect(container.querySelector('.ds-empty__icon')).not.toBeInTheDocument();
    });
});

describe('DateText', () => {
    const iso = '2026-12-07T10:30:00+07:00';

    it('formats dates in Jakarta time and exposes datetime', () => {
        const { container } = render(<DateText value={iso} className="custom" />);

        const time = container.querySelector('time');
        expect(time).toHaveAttribute('datetime', iso);
        expect(time).toHaveClass('ds-date', 'custom');
        expect(time).toHaveTextContent('7 Des 2026');
    });

    it('formats time mode and falls back to a dash without a value', () => {
        const { container, rerender } = render(<DateText value={iso} mode="time" />);

        expect(container.querySelector('time')).toHaveTextContent('10.30');

        rerender(<DateText value={null} />);
        expect(container.querySelector('time')).toHaveTextContent('-');
        expect(container.querySelector('time')).not.toHaveAttribute('datetime');
    });
});

describe('Skeleton', () => {
    it('renders an aria-hidden block with default dimensions', () => {
        const { container } = render(<Skeleton />);

        const skeleton = container.querySelector('.ds-skeleton') as HTMLElement;
        expect(skeleton).toHaveAttribute('aria-hidden', 'true');
        expect(skeleton.style.width).toBe('100%');
        expect(skeleton.style.height).toBe('16px');
    });

    it('supports circles, custom dimensions, styles, and className', () => {
        const { container } = render(
            <Skeleton width={48} height={10} circle radius={8} className="extra" style={{ marginTop: 4 }} />,
        );

        const skeleton = container.querySelector('.ds-skeleton') as HTMLElement;
        expect(skeleton).toHaveClass('extra');
        expect(skeleton.style.width).toBe('48px');
        expect(skeleton.style.height).toBe('48px');
        expect(skeleton.style.borderRadius).toBe('50%');
        expect(skeleton.style.marginTop).toBe('4px');
    });
});
