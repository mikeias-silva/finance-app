<?php

namespace Tests\Feature;

use App\Models\Salary;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O Dashboard 4 começa como clone do 3: mesmos dados, só a rota é outra.
 */
class Dashboard4Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Carbon::setTestNow('2026-11-06');
        Salary::create(['amount' => 5000.00, 'effective_from' => '2025-01-01']);
    }

    public function test_it_shows_the_same_payload_as_dashboard_3(): void
    {
        $third = $this->unlocked()->get('/dashboard3');
        $fourth = $this->unlocked()->get('/dashboard4');

        $fourth->assertOk();
        $fourth->assertViewIs('dashboard4.index');
        $this->assertEquals($third->viewData('payload'), $fourth->viewData('payload'));
    }

    public function test_it_is_linked_in_the_sidebar(): void
    {
        $this->unlocked()->get('/dashboard4')
            ->assertSee(route('dashboard4'), false)
            ->assertSee('Dashboard 4');
    }

    public function test_it_requires_the_app_password(): void
    {
        $this->get('/dashboard4')->assertRedirect('/login');
    }

    public function test_the_horizon_stays_within_the_slider_range(): void
    {
        $this->assertSame(3, $this->unlocked()->get('/dashboard4?months=1')->viewData('months'));
        $this->assertSame(24, $this->unlocked()->get('/dashboard4?months=99')->viewData('months'));
    }
}
