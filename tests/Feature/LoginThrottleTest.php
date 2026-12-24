<?php

// LoginThrottleTest.php — The login form stops repeated password guesses.
//
// exports: LoginThrottleTest
// used_by: none
// rules:   none
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | Limits per account and per address

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_five_wrong_passwords_block_even_the_right_one_until_the_window_ends(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        foreach (range(1, 5) as $attempt) {
            $this->login($user->email, 'wrong-'.$attempt)
                ->assertSessionHasErrors(['email' => __('panel.auth.invalid_credentials')]);
        }

        $this->login(strtoupper($user->email), 'password')
            ->assertSessionHasErrors(['email' => __('panel.auth.too_many_attempts', ['minutes' => 15])]);
        $this->assertGuest();

        $this->travel(16)->minutes();
        $this->login($user->email, 'password')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_guesses_from_one_address_do_not_lock_the_account_elsewhere(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        foreach (range(1, 6) as $attempt) {
            $this->login($user->email, 'wrong-'.$attempt);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->login($user->email, 'password');
        $this->assertAuthenticatedAs($user);
    }

    public function test_one_address_cannot_try_many_accounts(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        foreach (range(1, 30) as $attempt) {
            $this->login('guess'.$attempt.'@example.com', 'wrong');
        }

        $this->login($user->email, 'password')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_account_with_leftover_two_factor_data_logs_in_with_the_password(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $user->forceFill(['two_factor_secret' => 'leftover', 'two_factor_confirmed_at' => now()])->save();

        $this->login($user->email, 'password')->assertRedirect(route('customers.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
    }

    private function login(string $email, string $password): TestResponse
    {
        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }
}
