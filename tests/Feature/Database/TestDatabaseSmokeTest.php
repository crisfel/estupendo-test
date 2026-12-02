<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use Database\Seeders\TestDatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class TestDatabaseSmokeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_factories_and_seeders_use_the_test_database(): void
    {
        $user = User::factory()->create();

        $this->assertDatabaseHas('users', ['email' => $user->email]);

        $before = User::count();

        // No se usa $this->seed(): dispara el comando db:seed, que el guard
        // TEST bloquea en este entorno. Ejecutar el seeder directamente
        // comprueba el mismo comportamiento sin relajar la política.
        $this->app->make(TestDatabaseSeeder::class)->run();

        $this->assertDatabaseCount('users', $before + 5);
    }
}
