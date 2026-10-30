/**
 * Hook akses keranjang pelanggan di atas Zustand store.
 *
 * Data: store `cartStore`.
 * Side effects: none (delegates mutations to the store).
 */
import useCartStore from '@/features/customer/store/cartStore';

export default function useCart() {
    const items     = useCartStore(s => s.items);
    const tableCode = useCartStore(s => s.tableCode);
    const setTable  = useCartStore(s => s.setTable);
    const addItem   = useCartStore(s => s.addItem);
    const removeItem= useCartStore(s => s.removeItem);
    const updateQty = useCartStore(s => s.updateQty);
    const clearCart = useCartStore(s => s.clearCart);
    const total     = useCartStore(s => s.total());
    const count     = useCartStore(s => s.count());

    return {
        items, tableCode, setTable, addItem, removeItem, updateQty, clearCart,
        total, count,
    };
}
