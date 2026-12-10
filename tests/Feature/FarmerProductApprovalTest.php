<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FarmerProductApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_farmer_cannot_approve_their_own_product_during_update(): void
    {
        $farmer = User::factory()->create(['role' => UserRole::FARMER]);
        $farm = $farmer->farms()->create(['farm_name' => 'Approval test farm']);
        $category = Category::create(['name' => 'Approval test category']);
        $product = Product::create([
            'farm_id' => $farm->id,
            'category_id' => $category->id,
            'name' => 'Pending product',
            'price' => 2.5,
            'unit' => 'kg',
            'quantity_available' => 10,
            'is_active' => false,
            'approval_status' => 'pending',
        ]);
        $token = $farmer->createToken('farmer-product-approval-test')->plainTextToken;

        $this->withToken($token)
            ->putJson("/api/farmer/farms/{$farm->id}/products/{$product->id}", [
                'approval_status' => 'approved',
                'is_active' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval_status');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'approval_status' => 'pending',
            'is_active' => false,
        ]);
    }
}
