<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_root_url_names_the_api_and_links_the_docs(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertExactJson(['name' => 'Sendscape API', 'docs' => rtrim(config('app.frontend_url'), '/').'/docs']);
    }
}
