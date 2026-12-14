<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class TokenExpirationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_issues_token_with_7_day_expiration(): void
    {
        $user = User::create([
            'name' => 'Token User',
            'email' => 'token@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'token@test.com',
            'password' => 'password',
        ])->assertStatus(200);

        $token = $response->json('access_token');
        $this->assertNotEmpty($token);

        $accessToken = PersonalAccessToken::findToken($token);
        $this->assertNotNull($accessToken);
        $this->assertNotNull($accessToken->expires_at);
        $this->assertTrue($accessToken->expires_at->greaterThan(now()->addDays(6)));
    }

    public function test_token_older_than_7_days_is_rejected_and_pruned(): void
    {
        $user = User::create([
            'name' => 'Expired User',
            'email' => 'expired@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $plainTextToken = $user->createToken('auth_token', ['*'], now()->addDays(7))->plainTextToken;
        $accessToken = PersonalAccessToken::findToken($plainTextToken);

        // Simulate token created more than 7 days ago
        $accessToken->forceFill([
            'created_at' => now()->subDays(8),
            'expires_at' => now()->subDay(),
        ])->save();

        // Request with expired token should return 401
        $this->withHeader('Authorization', "Bearer {$plainTextToken}")
            ->getJson('/api/me')
            ->assertStatus(401);

        // Prune expired tokens should remove it from database
        Artisan::call('sanctum:prune-expired', ['--hours' => 0]);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $accessToken->id,
        ]);
    }
}
