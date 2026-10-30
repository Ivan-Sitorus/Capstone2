import { formatDate, formatTime } from '@/helpers';
import { cx } from './utils';

/** Teks tanggal/waktu id-ID dengan zona Asia/Jakarta dari helpers. */
export default function DateText({ value, mode = 'date', className, ...rest }) {
    const formatted = mode === 'time' ? formatTime(value) : formatDate(value);

    return (
        <time className={cx('ds-date', className)} dateTime={value ?? undefined} {...rest}>
            {formatted}
        </time>
    );
}
