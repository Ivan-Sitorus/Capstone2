/**
 * Hook akses keranjang pelanggan di atas Zustand store.
 *
 * Data: store `cartStore`.
 * Side effects: none (delegates mutations to the store).
 */
import useCartStore from '@/features/customer/store/cartStore';
import type { UseCartResult } from '@/features/customer/types';

export default function useCart(): UseCartResult {
    const items = useCartStore((s) => s.items);
    const tableCode = useCartStore((s) => s.tableCode);
    const hydrated = useCartStore((s) => s.hydrated);
    const setTable = useCartStore((s) => s.setTable);
    const addItem = useCartStore((s) => s.addItem);
    const updateQty = useCartStore((s) => s.updateQty);
    const refreshItems = useCartStore((s) => s.refreshItems);
    const clearCart = useCartStore((s) => s.clearCart);
    const total = useCartStore((s) => s.total());
    const count = useCartStore((s) => s.count());

    return {
        items,
        tableCode,
        hydrated,
        setTable,
        addItem,
        updateQty,
        refreshItems,
        clearCart,
        total,
        count,
    };
}
