<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_root_goes_to_the_dashboard()
    {
        $this->get(route('home'))->assertRedirect('/dashboard');
    }
}
