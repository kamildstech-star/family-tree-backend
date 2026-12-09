<?php

namespace Tests\Feature;

use App\Family\People;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class RelationshipVersionsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->withoutVite();
    }

    private function editor(): User
    {
        return User::factory()->create(['role' => 'editor', 'is_active' => true]);
    }

    private function member(string $name, User $actor): string
    {
        return People::create(['full_name' => $name], $actor->id);
    }

    private function linkParent(User $actor, string $parent, string $child): string
    {
        $this->actingAs($actor)->post('/relationships/parents', [
            'parent_id' => $parent, 'child_id' => $child, 'parent_role' => 'father',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('parent_child_relationships')->where('parent_id', $parent)->where('child_id', $child)->value('id');
    }

    private function linkPartnership(User $actor, string $one, string $two): string
    {
        $this->actingAs($actor)->post('/partnerships', [
            'person_a_id' => $one, 'person_b_id' => $two, 'status' => 'partners', 'notes' => 'Synthetic initial note',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('partnerships')->whereIn('person_a_id', [$one, $two])->whereIn('person_b_id', [$one, $two])->value('id');
    }

    private function revision(): int
    {
        return (int) DB::table('family_graph_state')->where('id', 1)->value('revision');
    }

    public function test_stale_parent_replacement_and_unlink_are_rejected_in_both_http_modes(): void
    {
        $editor = $this->editor();
        $otherEditor = $this->editor();
        $original = $this->member('Fictional Original', $editor);
        $child = $this->member('Fictional Child', $editor);
        $updated = $this->member('Fictional Replacement', $editor);
        $staleProposal = $this->member('Fictional Stale Proposal', $editor);
        $id = $this->linkParent($editor, $original, $child);
        $url = "/relationships/parents/$id";
        $profile = "/members/$child";
        $previous = $this->getJson("$profile/details")->assertOk()->assertJsonPath('parents.0.lockVersion', 1)->json('parents.0.lockVersion');
        $this->get("/members/$original")->assertInertia(fn (Assert $page) => $page
            ->component('Members/Show', false)->where('children.0.id', $id)->where('children.0.lockVersion', 1));
        $this->actingAs($otherEditor)->patch($url, [
            'parent_id' => $updated, 'parent_role' => 'father', 'lock_version' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson("$profile/details")->assertJsonPath('parents.0.person.id', $updated)->assertJsonPath('parents.0.lockVersion', 2);
        $this->getJson("/members/$updated/details")->assertJsonPath('children.0.lockVersion', 2);
        $revision = $this->revision();
        $auditCount = DB::table('audit_events')->where('target_id', $id)->count();

        $stale = ['parent_id' => $staleProposal, 'parent_role' => 'father', 'lock_version' => $previous];
        $this->actingAs($editor)->patchJson($url, $stale)->assertConflict()->assertJsonValidationErrors('lock_version');
        $this->deleteJson($url, ['lock_version' => $previous])->assertConflict()->assertJsonValidationErrors('lock_version');
        $this->from($profile)->patch($url, $stale, ['X-Inertia' => 'true'])->assertRedirect($profile)->assertSessionHasErrors('lock_version');
        $this->from($profile)->delete($url, ['lock_version' => $previous], ['X-Inertia' => 'true'])->assertRedirect($profile)->assertSessionHasErrors('lock_version');
        $this->patchJson($url, ['parent_id' => $staleProposal, 'parent_role' => 'father'])->assertUnprocessable()->assertJsonValidationErrors('lock_version');
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('lock_version');
        $this->assertDatabaseHas('parent_child_relationships', ['id' => $id, 'parent_id' => $updated, 'child_id' => $child, 'lock_version' => 2]);
        $this->assertEquals($auditCount, DB::table('audit_events')->where('target_id', $id)->count());
        $this->assertSame($revision, $this->revision());

        $viewer = User::factory()->create(['role' => 'viewer', 'is_active' => true]);
        $this->actingAs($viewer)->deleteJson($url, ['lock_version' => 2])->assertForbidden();
        $this->actingAs($editor)->delete($url, ['lock_version' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('parent_child_relationships', ['id' => $id]);
        $this->assertDatabaseHas('audit_events', ['target_id' => $id, 'event_type' => 'parent.unlinked']);
    }

    public function test_stale_partnership_edit_and_unlink_preserve_newer_metadata_and_audit(): void
    {
        $editor = $this->editor();
        $otherEditor = $this->editor();
        $one = $this->member('Fictional Partner One', $editor);
        $two = $this->member('Fictional Partner Two', $editor);
        $id = $this->linkPartnership($editor, $one, $two);
        $url = "/partnerships/$id";
        $profile = "/members/$one";
        $previous = $this->getJson("$profile/details")->assertJsonPath('partners.0.lockVersion', 1)->json('partners.0.lockVersion');
        $this->actingAs($otherEditor)->patch($url, [
            'status' => 'married', 'notes' => 'Synthetic current note', 'lock_version' => 1,
            'start_date' => ['precision' => 'year', 'year' => 2011],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson("/members/$two/details")->assertJsonPath('partners.0.lockVersion', 2)->assertJsonPath('partners.0.startDate.year', 2011);
        $this->get($profile)->assertInertia(fn (Assert $page) => $page
            ->component('Members/Show', false)->where('partners.0.lockVersion', 2)->where('partners.0.notes', 'Synthetic current note'));
        $revision = $this->revision();
        $auditCount = DB::table('audit_events')->where('target_id', $id)->count();

        $stale = ['status' => 'divorced', 'notes' => 'Synthetic stale note', 'lock_version' => $previous];
        $this->actingAs($editor)->patchJson($url, $stale)->assertConflict()->assertJsonValidationErrors('lock_version');
        $this->deleteJson($url, ['lock_version' => $previous])->assertConflict()->assertJsonValidationErrors('lock_version');
        $this->from($profile)->patch($url, $stale, ['X-Inertia' => 'true'])->assertRedirect($profile)->assertSessionHasErrors('lock_version');
        $this->from($profile)->delete($url, ['lock_version' => $previous], ['X-Inertia' => 'true'])->assertRedirect($profile)->assertSessionHasErrors('lock_version');
        $this->patchJson($url, ['status' => 'divorced'])->assertUnprocessable()->assertJsonValidationErrors('lock_version');
        $this->deleteJson($url, ['lock_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('lock_version');
        $this->assertDatabaseHas('partnerships', ['id' => $id, 'status' => 'married', 'notes' => 'Synthetic current note', 'lock_version' => 2]);
        $this->assertEquals($auditCount, DB::table('audit_events')->where('target_id', $id)->count());
        $this->assertSame($revision, $this->revision());

        $this->delete($url, ['lock_version' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('partnerships', ['id' => $id]);
        $this->assertDatabaseHas('audit_events', ['target_id' => $id, 'event_type' => 'partnership.unlinked']);
    }

    public function test_additive_migration_defaults_existing_relationships_to_version_one_without_rewriting_links(): void
    {
        $editor = $this->editor();
        $one = $this->member('Fictional Member One', $editor);
        $two = $this->member('Fictional Member Two', $editor);
        $three = $this->member('Fictional Member Three', $editor);
        $parent = $this->linkParent($editor, $one, $two);
        $partnership = $this->linkPartnership($editor, $one, $three);
        $migration = require database_path('migrations/2026_12_09_000002_add_relationship_lock_versions.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseHas('parent_child_relationships', ['id' => $parent, 'parent_id' => $one, 'child_id' => $two, 'lock_version' => 1]);
        $this->assertDatabaseHas('partnerships', ['id' => $partnership, 'notes' => 'Synthetic initial note', 'lock_version' => 1]);
    }
}
