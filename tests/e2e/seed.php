<?php

// Demo data for the end-to-end tests: an admin, a customer and two products.

use App\Models\Category;
use App\Models\Plan;
use App\Models\Price;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;

$admin = User::create(['first_name' => 'Demo', 'last_name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'turmite-testbed-only', 'role_id' => Role::firstWhere('name', 'admin')->id]);
$customer = User::create(['first_name' => 'Ada', 'last_name' => 'Miller', 'email' => 'ada@example.com', 'password' => 'turmite-testbed-only']);
User::whereKey([$admin->id, $customer->id])->update(['email_verified_at' => now()]);

$category = Category::forceCreate(['name' => 'Servers', 'slug' => 'servers', 'description' => 'Virtual servers']);
foreach (['vps-s' => ['VPS S', 6.5], 'vps-l' => ['VPS L', 24]] as $slug => [$name, $amount]) {
    $product = Product::forceCreate(['name' => $name, 'slug' => $slug, 'description' => 'Virtual server', 'category_id' => $category->id]);
    $plan = Plan::forceCreate(['name' => 'Monthly', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month', 'priceable_id' => $product->id, 'priceable_type' => Product::class]);
    Price::forceCreate(['plan_id' => $plan->id, 'price' => $amount, 'currency_code' => 'USD']);
}
