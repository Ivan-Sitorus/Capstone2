<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\SubmittedOrderReaper;
use Illuminate\Http\JsonResponse;

class CashierPendingCountController extends Controller
{
    public function __construct(
        private readonly SubmittedOrderReaper $submittedReaper,
    ) {}

    public function __invoke(): JsonResponse
    {
        $this->submittedReaper->reapOpportunistically();

        return response()->json(['count' => Order::cashierPendingCount()])
            ->header('Cache-Control', 'no-store');
    }
}
