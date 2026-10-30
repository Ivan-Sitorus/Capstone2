import { formatRupiah } from '@/helpers';
import { cx } from './utils';

/** Teks nominal Rupiah id-ID; gunakan ini alih-alih format manual. */
export default function MoneyText({ value, className, ...rest }) {
    return (
        <span className={cx('ds-money', className)} {...rest}>
            {formatRupiah(value)}
        </span>
    );
}
