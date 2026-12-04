<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomeTest extends TestCase
{
    public function test_home_responds(): void
    {
        $this->withoutVite()->get('/')->assertOk();
    }
}
