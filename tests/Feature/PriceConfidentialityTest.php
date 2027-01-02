<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Http\Resources\ProductResource;
use App\Models\Network;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;

/**
 * The single most important business rule in this system: base prices and profit
 * never reach a customer surface. If any of these fail, do not deploy.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->network = Network::create([
        'code' => 'mtn',
        'name' => 'MTN',
        'msisdn_prefixes' => ['24', '54'],
    ]);

    $this->product = Product::create([
        'network_id' => $this->network->id,
        'sku' => 'MTN-1GB-30D',
        'name' => 'MTN 1GB Data',
        'volume_mb' => 1000,
        'validity_days' => 30,
        'base_price_pesewas' => 400,     // GHS 4.00 cost
        'selling_price_pesewas' => 550,  // GHS 5.50 sold
    ]);
});

it('never serialises the base price on a product', function () {
    expect($this->product->toArray())->not->toHaveKey('base_price_pesewas');
});

it('never exposes the base price through the public API resource', function () {
    $payload = (new ProductResource($this->product->load('network')))->toArray(Request::create('/'));

    $flat = json_encode($payload);

    expect($payload)->not->toHaveKey('base_price_pesewas')
        ->and($flat)->not->toContain('400')      // the cost in pesewas
        ->and($payload['price']['formatted'])->toBe('GHS 5.50');
});

it('allows only the super admin to view margins', function () {
    $owner = User::factory()->create()->syncRoles([Role::SuperAdmin->value]);
    $admin = User::factory()->create()->syncRoles([Role::Admin->value]);
    $support = User::factory()->create()->syncRoles([Role::Support->value]);

    expect($owner->can('viewMargin', Product::class))->toBeTrue()
        ->and($admin->can('viewMargin', Product::class))->toBeFalse()
        ->and($support->can('viewMargin', Product::class))->toBeFalse();
});

it('computes margin in whole pesewas with no float drift', function () {
    expect($this->product->margin_pesewas)->toBe(150)
        ->and($this->product->selling_price->format())->toBe('GHS 5.50');
});

it('blocks customers from the admin panel', function () {
    $customer = User::factory()->create()->syncRoles([Role::Customer->value]);

    expect($customer->canAccessPanel(Filament\Facades\Filament::getPanel('admin')))->toBeFalse();
});
