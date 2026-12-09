<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FarmerOrderRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_farmer_order_confirmation_route_requires_authentication(): void
    {
        $this->putJson('/api/farmer/orders/1/confirm')
            ->assertUnauthorized();
    }

    public function test_farmer_order_status_route_requires_authentication(): void
    {
        $this->putJson('/api/farmer/orders/1/status', ['status' => 'preparing'])
            ->assertUnauthorized();
    }

    public function test_farmer_can_mark_a_payment_received_for_their_order(): void
    {
        $farmer = User::factory()->create(['role' => UserRole::FARMER]);
        $farm = $farmer->farms()->create(['farm_name' => 'Test farm']);
        $category = Category::create(['name' => 'Vegetables']);
        $product = Product::create([
            'farm_id' => $farm->id,
            'category_id' => $category->id,
            'name' => 'Tomato',
            'price' => 2.5,
            'unit' => 'kg',
            'quantity_available' => 10,
        ]);
        $order = Order::create([
            'user_id' => User::factory()->create()->id,
            'total_amount' => 2.5,
            'status' => 'pending',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 2.5,
        ]);
        $order->payment()->create([
            'payment_method' => 'cash',
            'amount' => 2.5,
            'status' => 'pending',
        ]);
        $token = $farmer->createToken('farmer-order-test')->plainTextToken;

        $this->withToken($token)
            ->putJson("/api/farmer/orders/{$order->id}/mark-paid")
            ->assertOk()
            ->assertJsonPath('order.payment.status', 'paid');

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'status' => 'paid',
        ]);
        $this->assertNotNull($order->payment()->firstOrFail()->paid_at);
    }

    public function test_farmer_cannot_mark_another_farmers_order_payment_received(): void
    {
        $owner = User::factory()->create(['role' => UserRole::FARMER]);
        $otherFarmer = User::factory()->create(['role' => UserRole::FARMER]);
        $farm = $owner->farms()->create(['farm_name' => 'Owner farm']);
        $category = Category::create(['name' => 'Vegetables']);
        $product = Product::create([
            'farm_id' => $farm->id,
            'category_id' => $category->id,
            'name' => 'Tomato',
            'price' => 2.5,
            'unit' => 'kg',
            'quantity_available' => 10,
        ]);
        $order = Order::create([
            'user_id' => User::factory()->create()->id,
            'total_amount' => 2.5,
            'status' => 'pending',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 2.5,
        ]);
        $order->payment()->create([
            'payment_method' => 'cash',
            'amount' => 2.5,
            'status' => 'pending',
        ]);
        $token = $otherFarmer->createToken('farmer-order-test')->plainTextToken;

        $this->withToken($token)
            ->putJson("/api/farmer/orders/{$order->id}/mark-paid")
            ->assertForbidden();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'status' => 'pending',
            'paid_at' => null,
        ]);
    }
}
