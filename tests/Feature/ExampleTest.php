<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The bare address takes staff to their panel.
     */
    public function test_the_bare_address_opens_the_staff_panel(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/staff');
    }
}
