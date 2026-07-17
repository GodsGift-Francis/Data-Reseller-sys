<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([Role::SuperAdmin->value, Role::Admin->value, Role::Support->value]);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole([Role::SuperAdmin->value, Role::Admin->value]);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * The one gate that matters commercially. Cost and margin are visible to the
     * owner and nobody else, not even support staff who can otherwise see orders.
     */
    public function viewMargin(User $user): bool
    {
        return $user->isSuperAdmin();
    }
}
