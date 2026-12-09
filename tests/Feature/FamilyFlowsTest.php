<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class FamilyFlowsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->withoutVite();
    }

    private function account(string $role = 'admin', array $extra = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, ...$extra])->refresh();
    }

    private function makePerson(string $name, array $extra = []): string
    {
        $response = $this->post('/members', ['full_name' => $name, ...$extra])->assertRedirect();
        $id = basename($response->headers->get('Location'));
        $this->assertDatabaseHas('persons', ['id' => $id, 'full_name' => $name]);

        return $id;
    }

    private function feature(string $id, int $order = 10): void
    {
        $this->post('/admin/featured-elders', ['person_id' => $id, 'title' => 'Sample Branch', 'sort_order' => $order, 'default_depth' => 3, 'is_enabled' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_session_login_protects_pages_and_public_signup_is_disabled(): void
    {
        $user = $this->account(extra: ['email' => 'admin@example.test', 'password' => Hash::make('Synthetic-fixture-1')]);
        $this->get('/directory')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/Login', false));
        $this->post('/register', [])->assertNotFound();
        $this->post('/login', ['email' => 'ADMIN@example.test', 'password' => 'Synthetic-fixture-1', 'remember' => true])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->get('/directory')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Directory', false)->where('auth.user.role', 'admin')->where('capabilities.canAdmin', true));
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_full_persisted_flow_with_grandfather_private_photo_and_shared_branch_edit(): void
    {
        Storage::fake('local');
        $this->actingAs($this->account());
        $child = $this->makePerson('Fictional Child', ['birth' => ['year' => 2001, 'precision' => 'year', 'qualifier' => 'about']]);
        $this->post("/members/$child/relatives", ['kind' => 'grandfather', 'lineage_side' => 'father', 'person' => ['full_name' => 'No fabricated relative']])
            ->assertRedirect()->assertSessionHasErrors('relationship');
        $this->assertDatabaseMissing('persons', ['full_name' => 'No fabricated relative']);
        $this->post("/members/$child/relatives", ['kind' => 'father', 'person' => ['full_name' => 'Fictional Father']])->assertRedirect()->assertSessionHasNoErrors();
        $father = DB::table('persons')->where('full_name', 'Fictional Father')->value('id');
        $this->post("/members/$child/relatives", ['kind' => 'grandfather', 'lineage_side' => 'father', 'person' => ['full_name' => 'Fictional Grandfather']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $grandfather = DB::table('persons')->where('full_name', 'Fictional Grandfather')->value('id');
        $this->assertDatabaseHas('parent_child_relationships', ['child_id' => $father, 'parent_id' => $grandfather, 'parent_role' => 'father']);
        $this->assertDatabaseMissing('parent_child_relationships', ['child_id' => $child, 'parent_id' => $grandfather]);
        $photo = $this->postJson('/uploads/photos', ['photo' => UploadedFile::fake()->image('fictional.png', 100, 80)])
            ->assertCreated()->assertJsonStructure(['id', 'url'])->json('id');
        $this->post("/members/$grandfather/photos", ['photo_id' => $photo])->assertRedirect()->assertSessionHasNoErrors();
        $this->get("/media/$photo")->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('no-store', $this->get("/media/$photo")->headers->get('Cache-Control'));
        Storage::disk('local')->assertExists("family/$photo/card.webp");
        $this->feature($grandfather);
        $this->feature($father, 20);
        $this->get('/directory')->assertInertia(fn (Assert $p) => $p->component('Directory', false)
            ->has('elders', 2)->where('elders.0.person.id', $grandfather)->where('elders.1.person.id', $father));
        $grand = $this->getJson("/tree/$grandfather/data?scope=descendants&depth=3")->assertOk()->json();
        $this->assertSame([$grandfather, $father, $child], $grand['branchPersonIds']);
        $this->getJson("/tree/$grandfather/members?scope=descendants&depth=3")->assertJsonPath('members.total', 3);
        $this->getJson("/tree/$child/data?scope=ancestors&depth=3")->assertJsonPath('branchPersonIds', [$child, $father, $grandfather]);
        $this->patch("/members/$child", ['full_name' => 'Edited Shared Member', 'lock_version' => 1, 'birth' => ['year' => 2001, 'precision' => 'year', 'qualifier' => 'about']])
            ->assertRedirect("/members/$child");
        foreach ([$grandfather, $father] as $root) {
            $members = $this->getJson("/tree/$root/data")->assertOk()->json('persons');
            $shared = collect($members)->firstWhere('id', $child);
            $this->assertSame('Edited Shared Member', $shared['fullName']);
            $this->assertSame(['year' => 2001, 'month' => null, 'day' => null, 'precision' => 'year', 'qualifier' => 'about'], $shared['birth']);
        }
        $this->patchJson("/members/$child", ['full_name' => 'Stale draft', 'lock_version' => 1])->assertConflict()->assertJsonValidationErrors('lock_version');
        $this->assertDatabaseHas('persons', ['id' => $child, 'full_name' => 'Edited Shared Member']);
    }

    public function test_roles_and_archived_privacy_are_server_enforced(): void
    {
        $admin = $this->account();
        $viewer = $this->account('viewer');
        $this->actingAs($admin);
        $root = $this->makePerson('Fictional Elder');
        $middle = $this->makePerson('Private Name');
        $leaf = $this->makePerson('Fictional Child');
        $this->post('/relationships/parents', ['parent_id' => $root, 'child_id' => $middle, 'parent_role' => 'father'])->assertSessionHasNoErrors();
        $this->post('/relationships/parents', ['parent_id' => $middle, 'child_id' => $leaf, 'parent_role' => 'mother'])->assertSessionHasNoErrors();
        $this->feature($middle);
        $this->post("/members/$middle/archive", ['reason' => 'Synthetic archive', 'lock_version' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('featured_elders', ['person_id' => $middle, 'is_enabled' => false]);
        $this->actingAs($viewer)->getJson("/tree/$root/data")->assertOk()
            ->assertJsonPath('persons.1.fullName', 'Archived Member')->assertJsonPath('persons.1.photoUrl', null)
            ->assertJsonPath('branchPersonIds', [$root, $middle, $leaf]);
        $this->getJson("/members/$middle/details")->assertNotFound();
        $this->postJson('/members', ['full_name' => 'Forbidden Write'])->assertForbidden();
        $this->getJson('/admin/users')->assertForbidden();
        $this->get('/members?archived=1')->assertForbidden();
        $this->actingAs($admin)->post("/members/$middle/restore", ['lock_version' => 2])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('featured_elders', ['person_id' => $middle, 'is_enabled' => false]);
        $this->actingAs($viewer)->getJson("/members/$middle/details")->assertOk()->assertJsonPath('person.fullName', 'Private Name');
        $this->actingAs($admin)->patch("/admin/users/{$admin->id}", ['role' => 'viewer', 'is_active' => true])->assertSessionHasErrors('role');
        $this->patch("/admin/users/{$viewer->id}", ['role' => 'viewer', 'is_active' => false])->assertSessionHasNoErrors();
        $this->actingAs($viewer->refresh())->getJson('/members/search?q=Fictional')->assertForbidden();
    }

    public function test_graph_rejects_cycles_and_rolls_back_an_entire_child_action(): void
    {
        $this->actingAs($this->account());
        $a = $this->makePerson('Fictional A');
        $b = $this->makePerson('Fictional B');
        $c = $this->makePerson('Fictional C');
        $this->post('/relationships/parents', ['parent_id' => $a, 'child_id' => $b, 'parent_role' => 'father'])->assertSessionHasNoErrors();
        $this->post('/relationships/parents', ['parent_id' => $b, 'child_id' => $c, 'parent_role' => 'father'])->assertSessionHasNoErrors();
        $this->postJson('/relationships/parents', ['parent_id' => $c, 'child_id' => $a, 'parent_role' => 'mother'])
            ->assertUnprocessable()->assertJsonValidationErrors('relationship');
        $this->postJson('/relationships/parents', ['parent_id' => $a, 'child_id' => $a, 'parent_role' => 'mother'])
            ->assertUnprocessable()->assertJsonValidationErrors('relationship');
        $this->postJson("/members/$a/relatives", ['kind' => 'child', 'parent_role' => 'father', 'other_parent_id' => $a, 'person' => ['full_name' => 'No partial profile']])
            ->assertUnprocessable()->assertJsonValidationErrors('relationship');
        $this->assertDatabaseMissing('persons', ['full_name' => 'No partial profile']);
        $this->assertDatabaseCount('parent_child_relationships', 2);
        $this->post("/members/$a/relatives", ['kind' => 'sibling', 'unlinked' => true, 'person' => ['full_name' => 'Explicitly unlinked']])
            ->assertSessionHas('success', 'Member saved as a separate profile. No sibling relationship was linked.');
        $this->assertDatabaseHas('persons', ['full_name' => 'Explicitly unlinked']);
        $this->assertDatabaseCount('parent_child_relationships', 2);
    }

    public function test_dates_partnerships_and_photo_failure_do_not_silently_change_records(): void
    {
        Storage::fake('local');
        $this->actingAs($this->account());
        $this->postJson('/members', ['full_name' => 'Unknown status', 'life_status' => 'unknown',
            'death' => ['year' => 2020, 'precision' => 'year']])->assertUnprocessable()->assertJsonValidationErrors('life_status');
        $this->postJson('/members', ['full_name' => 'Impossible date', 'birth' => ['year' => 2001, 'month' => 2, 'day' => 29, 'precision' => 'day']])
            ->assertUnprocessable()->assertJsonValidationErrors('birth');
        $p = $this->makePerson('Matching Name', ['life_status' => 'deceased']);
        $q = $this->makePerson('Matching Name');
        $r = $this->makePerson('Fictional Partner');
        $this->getJson('/members/search?q=Matching')->assertJsonCount(2, 'members');
        $this->post('/partnerships', ['person_a_id' => $p, 'person_b_id' => $q])->assertSessionHasNoErrors();
        $this->post('/partnerships', ['person_a_id' => $p, 'person_b_id' => $r])->assertSessionHasNoErrors();
        $this->postJson('/partnerships', ['person_b_id' => $p, 'person_a_id' => $q])->assertUnprocessable();
        $this->assertDatabaseCount('partnerships', 2);
        $this->assertDatabaseCount('parent_child_relationships', 0);
        $ready = $this->postJson('/uploads/photos', ['photo' => UploadedFile::fake()->image('valid.png', 100, 90)])->assertCreated()->json('id');
        $this->post("/members/$p/photos", ['photo_id' => $ready])->assertSessionHasNoErrors();
        $this->postJson('/uploads/photos', ['photo' => UploadedFile::fake()->createWithContent('invalid.png', 'not an image')])->assertUnprocessable();
        $this->assertDatabaseHas('persons', ['id' => $p, 'profile_media_id' => $ready, 'life_status' => 'deceased']);
        $staged = $this->postJson('/uploads/photos', ['photo' => UploadedFile::fake()->image('staged.png')])->assertCreated()->json('id');
        $this->actingAs($this->account('editor'))->get("/media/$staged")->assertNotFound();
        $this->postJson("/members/$p/photos", ['photo_id' => $staged])->assertUnprocessable()->assertJsonValidationErrors('photo_id');
        $this->assertDatabaseHas('persons', ['id' => $p, 'profile_media_id' => $ready]);
        Auth::logout();
        $this->getJson("/media/$ready")->assertUnauthorized();
    }
}
