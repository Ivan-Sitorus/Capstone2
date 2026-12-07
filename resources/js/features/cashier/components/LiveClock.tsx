/**
 * Jam kasir yang diperbarui tiap detik dan dijeda saat tab tidak aktif.
 *
 * Side effects: interval timer + visibilitychange listener.
 */
import { useState, useEffect } from 'react';
import { Calendar } from 'lucide-react';
import { formatDate, formatTime } from '@/helpers';

/**
 * Jam hidup yang mengisolasi tick 1 detik di dalam komponen ini sendiri,
 * sehingga halaman induk (mis. Dashboard) tidak ikut re-render tiap detik.
 * Tick dijeda saat tab tidak aktif, lalu langsung menyegar ketika tab kembali
 * terlihat (perilaku yang sama dengan usePolling lama).
 */
export default function LiveClock() {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const tick = () => {
            if (document.visibilityState === 'hidden') return;
            setNow(new Date());
        };

        const id = setInterval(tick, 1000);
        const onVisible = () => {
            if (document.visibilityState === 'visible') tick();
        };

        document.addEventListener('visibilitychange', onVisible);

        return () => {
            clearInterval(id);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, []);

    return (
        <div className="cashier-clock">
            <Calendar size={16} className="cashier-clock__icon" aria-hidden="true" />
            <time dateTime={now.toISOString()}>
                {formatDate(now)}, {formatTime(now)}
            </time>
        </div>
    );
}
