import type { ComponentPropsWithoutRef } from 'react';
import { formatRupiah } from '@/helpers';
import { cx } from './utils';

export interface MoneyTextProps extends Omit<ComponentPropsWithoutRef<'span'>, 'children'> {
    value: number | string;
    className?: string;
}

/** Teks nominal Rupiah id-ID; gunakan ini alih-alih format manual. */
export default function MoneyText({ value, className, ...rest }: MoneyTextProps) {
    return (
        <span className={cx('ds-money', className)} {...rest}>
            {formatRupiah(value)}
        </span>
    );
}
