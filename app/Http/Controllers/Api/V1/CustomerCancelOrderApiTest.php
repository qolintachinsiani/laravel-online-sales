<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerCancelOrderApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, string $role = 'customer'): User
    {
        return User::create([
            'name' => 'User '.$email,
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
        ]);
    }

    private function makeProduct(int $stock = 8): Product
    {
        $category = Category::firstOrCreate(['slug' => 'elektronik'], ['name' => 'Elektronik']);

        return Product::create([
            'category_id' => $category->id,
            'sku' => 'SKU-CANCEL-1',
            'name' => 'Mouse Wireless',
            'slug' => 'mouse-wireless',
            'description' => 'Produk contoh',
            'price' => 150000,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    private function makeShipping(): ShippingService
    {
        return ShippingService::create([
            'courier' => 'JNE',
            'service' => 'REG',
            'eta' => '2-3 hari',
            'cost' => 20000,
            'is_active' => true,
        ]);
    }

    private function placeOrder(User $customer, Product $product, ShippingService $shipping, int $qty = 2): int
    {
        Sanctum::actingAs($customer, ['customer']);

        $response = $this->postJson('/api/v1/checkout', [
            'recipient_name' => 'Pelanggan',
            'phone' => '081234567890',
            'address' => 'Purwokerto',
            'shipping_service_id' => $shipping->id,
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
        ]);

        $response->assertCreated();

        return (int) $response->json('data.id');
    }

    public function test_customer_can_cancel_pending_order_and_stock_is_restored(): void
    {
        $customer = $this->makeUser('customer@example.com');
        $product = $this->makeProduct(8);
        $orderId = $this->placeOrder($customer, $product, $this->makeShipping(), 2);

        $this->assertSame(6, $product->fresh()->stock);

        $this->patchJson("/api/v1/orders/{$orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(8, $product->fresh()->stock);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'type' => 'IN',
            'quantity' => 2,
        ]);
    }

    public function test_customer_cannot_cancel_order_that_is_no_longer_pending(): void
    {
        $customer = $this->makeUser('customer@example.com');
        $product = $this->makeProduct(8);
        $orderId = $this->placeOrder($customer, $product, $this->makeShipping(), 2);

        Order::whereKey($orderId)->update(['status' => 'confirmed']);

        $this->patchJson("/api/v1/orders/{$orderId}/cancel")->assertStatus(409);

        $this->assertSame(6, $product->fresh()->stock);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'confirmed']);
    }

    public function test_customer_cannot_cancel_another_customers_order(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $product = $this->makeProduct(8);
        $orderId = $this->placeOrder($owner, $product, $this->makeShipping(), 2);

        Sanctum::actingAs($other, ['customer']);

        $this->patchJson("/api/v1/orders/{$orderId}/cancel")->assertNotFound();

        $this->assertSame(6, $product->fresh()->stock);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'pending']);
    }

    public function test_admin_token_cannot_use_customer_cancel_endpoint(): void
    {
        $customer = $this->makeUser('customer@example.com');
        $admin = $this->makeUser('admin@example.com', 'admin');
        $product = $this->makeProduct(8);
        $orderId = $this->placeOrder($customer, $product, $this->makeShipping(), 2);

        Sanctum::actingAs($admin, ['admin']);

        $this->patchJson("/api/v1/orders/{$orderId}/cancel")->assertForbidden();

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'pending']);
    }
}