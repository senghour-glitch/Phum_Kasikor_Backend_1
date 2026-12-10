<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOrderCoordinatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_delivery_coordinates_are_persisted_to_order_columns(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $farmer = User::factory()->create(['role' => 'farmer']);
        $farm = $farmer->farms()->create(['farm_name' => 'Coordinate test farm']);
        $category = Category::create(['name' => 'Coordinate test category']);
        $product = Product::create([
            'farm_id' => $farm->id,
            'category_id' => $category->id,
            'name' => 'Coordinate test product',
            'price' => 4.25,
            'unit' => 'kg',
            'quantity_available' => 10,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $cart = Cart::create(['user_id' => $customer->id]);
        $cart->items()->create([
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 4.25,
        ]);
        $token = $customer->createToken('customer-order-coordinates-test')->plainTextToken;

        $response = $this->withToken($token)
            ->postJson('/api/customer/orders', [
                'delivery_address' => 'Coordinate test address',
                'delivery_latitude' => 11.56245,
                'delivery_longitude' => 104.91601,
                'delivery_method' => 'standard',
                'payment_method' => 'cash_on_delivery',
            ])
            ->assertCreated()
            ->assertJsonPath('order.latitude', 11.56245)
            ->assertJsonPath('order.longitude', 104.91601);

        $order = Order::findOrFail($response->json('order.id'));

        $this->assertEqualsWithDelta(11.56245, (float) $order->latitude, 0.0000001);
        $this->assertEqualsWithDelta(104.91601, (float) $order->longitude, 0.0000001);
    }
}
