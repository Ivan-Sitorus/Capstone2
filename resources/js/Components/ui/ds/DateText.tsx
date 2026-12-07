import type { ComponentPropsWithoutRef } from 'react';
import { formatDate, formatTime } from '@/helpers';
import { cx } from './utils';
import type { ISODateString } from '@/types/models';

/** Teks tanggal/waktu id-ID dengan zona Asia/Jakarta dari helpers. */
export type DateTextMode = 'date' | 'time';

export interface DateTextProps extends Omit<ComponentPropsWithoutRef<'time'>, 'dateTime' | 'children'> {
    value?: ISODateString | null;
    mode?: DateTextMode;
    className?: string;
}

export default function DateText({ value, mode = 'date', className, ...rest }: DateTextProps) {
    const formatted = mode === 'time' ? formatTime(value) : formatDate(value);

    return (
        <time className={cx('ds-date', className)} dateTime={value ?? undefined} {...rest}>
            {formatted}
        </time>
    );
}
