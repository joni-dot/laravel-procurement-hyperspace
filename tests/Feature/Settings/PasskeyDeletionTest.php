<?php

namespace Tests\Feature\Settings;

use App\Auth\StrongSignIn;
use App\Models\User;
use Laravel\Passkeys\Passkey;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class PasskeyDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_person_deletes_their_own_passkey()
    {
        $user = User::factory()->create();
        $passkey = $this->passkeyOf($user);

        $this->signedInWithConfirmedPassword($user)->deleteJson(route('passkey.destroy', $passkey))->assertOk();

        $this->assertModelMissing($passkey);
    }

    public function test_someone_elses_passkey_is_not_found_and_stays()
    {
        $user = User::factory()->create();
        $theirs = $this->passkeyOf(User::factory()->create());

        // "Not found", like an id that doesn't exist, so the answer doesn't tell which ids are taken.
        $this->signedInWithConfirmedPassword($user)->delete(route('passkey.destroy', $theirs))->assertNotFound();

        $this->assertModelExists($theirs);
    }

    public function test_an_address_that_cannot_be_a_passkey_id_is_not_found()
    {
        $user = User::factory()->create();

        foreach (['abc', '1e3', '-1', '99999999999999999999999'] as $id) {
            $this->signedInWithConfirmedPassword($user)->delete('/user/passkeys/'.rawurlencode($id))->assertNotFound();
        }
    }

    private function signedInWithConfirmedPassword(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $user->id]);
    }

    private function passkeyOf(User $user): Passkey
    {
        return Passkey::query()->forceCreate([
            'user_id' => $user->id,
            'name' => 'Work laptop',
            'credential_id' => 'credential-'.$user->id,
            'credential' => ['made' => 'up'],
        ]);
    }
}
