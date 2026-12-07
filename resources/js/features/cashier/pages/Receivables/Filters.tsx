/**
 * Filter bar for daftar piutang kasir.
 *
 * Piutang hanya punya satu rentang tanggal: tanggal pesanan. Tanggal
 * pembayaran bukan filter di layar ini.
 *
 * Data: props Inertia (`filters`).
 * Side effects: query string Inertia (router.get).
 */
import { useState } from 'react';
import type { FormEvent } from 'react';
import { router } from '@inertiajs/react';
import SearchBox from '@/Components/Common/SearchBox';
import type { ReceivableFilters } from '@/types/pages';

type ReceivableStatusFilter = 'unpaid' | 'paid' | '';

export interface ReceivableFiltersProps {
    filters: ReceivableFilters;
}

export default function ReceivableFilters({ filters }: ReceivableFiltersProps) {
    const [search, setSearch] = useState(filters?.search ?? '');
    const [status, setStatus] = useState<ReceivableStatusFilter>(filters?.status ?? '');
    const [orderFrom, setOrderFrom] = useState(filters?.order_from ?? '');
    const [orderTo, setOrderTo] = useState(filters?.order_to ?? '');

    function applyFilters(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(
            route('kasir.receivables.index'),
            {
                search: search || undefined,
                status: status || undefined,
                order_from: orderFrom || undefined,
                order_to: orderTo || undefined,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    function handleStatusChange(value: string) {
        if (value === '' || value === 'unpaid' || value === 'paid') {
            setStatus(value);
        }
    }

    return (
        <form onSubmit={applyFilters} className="receivables-filters">
            <SearchBox
                className="receivables-filters__search"
                value={search}
                onChange={setSearch}
                placeholder="Cari ID pesanan, pelanggan, atau telepon"
                label="Cari piutang"
            />

            <div className="cashier-field">
                <label className="cashier-label" htmlFor="receivable-status">
                    Status
                </label>
                <select
                    id="receivable-status"
                    value={status}
                    onChange={(event) => handleStatusChange(event.target.value)}
                    className="cashier-select"
                >
                    <option value="">Semua Status</option>
                    <option value="unpaid">Belum Lunas</option>
                    <option value="paid">Lunas</option>
                </select>
            </div>

            <div className="cashier-field">
                <label className="cashier-label" htmlFor="receivable-order-from">
                    Tanggal Pesanan Dari
                </label>
                <input
                    id="receivable-order-from"
                    type="date"
                    value={orderFrom}
                    onChange={(event) => setOrderFrom(event.target.value)}
                    className="cashier-input"
                />
            </div>

            <div className="cashier-field">
                <label className="cashier-label" htmlFor="receivable-order-to">
                    Tanggal Pesanan Sampai
                </label>
                <input
                    id="receivable-order-to"
                    type="date"
                    value={orderTo}
                    onChange={(event) => setOrderTo(event.target.value)}
                    className="cashier-input"
                />
            </div>

            <button type="submit" className="cashier-btn receivables-filters__submit">
                Cari
            </button>
        </form>
    );
}
