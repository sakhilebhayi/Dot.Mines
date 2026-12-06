<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Services\TeamRoleProvisioner;
use App\Support\ApiTokenAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression test: Jetstream's api-tokens.index route only registers when
 * Features::api() is enabled in config/jetstream.php -- it was commented
 * out, so resources/views/api/index.blade.php and the api.api-token-manager
 * Livewire component (both fully built) were completely unroutable. The
 * Documentation page's own "Generate API Token" instructions pointed at a
 * page that didn't exist. Enabled the feature and linked it from the navbar
 * account menu.
 */
class ApiTokensPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_away_from_api_tokens(): void
    {
        $response = $this->get('/user/api-tokens');

        $response->assertRedirect('/login');
    }

    public function test_authenticated_user_can_view_the_api_tokens_page(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);

        $response = $this->actingAs($user)->get(route('api-tokens.index'));

        $response->assertOk();
        $response->assertSee('API tokens');
    }

    /** R-81, owner decision 6: the page and its menu item are for the team owner or an administrator. */
    public function test_an_ordinary_member_gets_no_menu_item_and_no_page(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id]);
        $viewer = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($viewer->id);
        TeamRoleProvisioner::assignRole($viewer, $team, 'viewer');

        $this->assertFalse(ApiTokenAccess::allows($viewer->fresh()));
        $this->actingAs($viewer)->get(route('api-tokens.index'))->assertForbidden();
    }

    public function test_an_administrator_keeps_the_page(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id]);
        $admin = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($admin->id);
        TeamRoleProvisioner::assignRole($admin, $team, 'admin');

        $this->assertTrue(ApiTokenAccess::allows($admin->fresh()));
        $this->actingAs($admin)->get(route('api-tokens.index'))->assertOk();
    }

    public function test_a_member_who_already_holds_a_token_can_still_reach_the_page_to_revoke_it(): void
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $owner->id]);
        $viewer = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($viewer->id);
        TeamRoleProvisioner::assignRole($viewer, $team, 'viewer');
        $viewer->createToken('older token', ['read']);

        $this->actingAs($viewer)->get(route('api-tokens.index'))->assertOk();
    }
}
