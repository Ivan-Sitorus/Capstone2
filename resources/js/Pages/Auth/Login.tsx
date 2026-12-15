import LoginPage from '@/Components/Shared/LoginPage';
import { ShoppingBag } from 'lucide-react';
import '../../../css/cashier.css';

export default function Login() {
    return (
        <LoginPage
            action={route('kasir.login.attempt')}
            icon={ShoppingBag}
            title="MinePOS"
            subtitle="Masuk ke sistem Point of Sale"
            dataInterface="cashier"
        />
    );
}
