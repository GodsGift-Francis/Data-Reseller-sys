<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortalTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_reference_lookup_redirects_to_local_order_route(): void
    {
        $this->get('/track?reference=SDG-EXAMPLE')->assertRedirect('/order/SDG-EXAMPLE');
    }

    public function test_lookup_rejects_external_urls_and_missing_reference(): void
    {
        $this->from('/')->get('/track?reference=https://example.com')->assertRedirect('/')->assertSessionHasErrors('reference');
        $this->from('/')->get('/track')->assertSessionHasErrors('reference');
    }

    public function test_unknown_reference_does_not_disclose_an_order(): void
    {
        $this->get('/order/SDG-NOT-FOUND')->assertNotFound();
    }
}
