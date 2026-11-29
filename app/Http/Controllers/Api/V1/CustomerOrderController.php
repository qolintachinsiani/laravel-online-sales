<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class CustomerOrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with('items')
            ->latest('ordered_at')
            ->paginate(10);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): OrderResource
    {
        abort_unless($order->user_id === $request->user()->id, 404);

        return new OrderResource($order->load('items'));
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404, 'Pesanan tidak ditemukan.');

        $cancelledOrder = DB::transaction(function () use ($request, $order) {
            // Kunci baris order agar klik ganda tidak memproses pembatalan dua kali.
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->with('items')
                ->first();

            if (! $lockedOrder || $lockedOrder->status !== 'pending') {
                return null;
            }

            $this->restoreOrderStock($lockedOrder, $request->user()->id);

            $lockedOrder->update(['status' => 'cancelled']);

            return $lockedOrder;
        });

        if ($cancelledOrder === null) {
            return response()->json([
                'message' => 'Hanya pesanan berstatus pending yang dapat dibatalkan oleh pelanggan.',
            ], 409);
        }

        return response()->json([
            'message' => 'Pesanan berhasil dibatalkan dan stok dikembalikan.',
            'data' => new OrderResource($cancelledOrder->fresh()->load('items')),
        ]);
    }

    private function restoreOrderStock(Order $order, int $userId): void
    {
        foreach ($order->items as $item) {
            if (! $item->product_id) {
                continue;
            }

            $product = Product::query()
                ->whereKey($item->product_id)
                ->lockForUpdate()
                ->first();

            if (! $product) {
                continue;
            }

            $product->increment('stock', $item->quantity);

            StockMovement::create([
                'product_id' => $product->id,
                'user_id' => $userId,
                'type' => 'IN',
                'quantity' => $item->quantity,
                'reference' => 'CANCEL-' . $order->code,
                'note' => 'Pengembalian stok karena pesanan dibatalkan oleh pelanggan melalui REST API',
                'movement_at' => now(),
            ]);
        }
    }
}