<?php

namespace Database\Seeders;

use App\Family\Graph;
use App\Family\People;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class FictionalFamilySeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Fictional family fixtures are only allowed in local or test environments.');
        }
        $actor = DB::table('users')->where('role', 'admin')->where('is_active', true)->orderBy('id')->value('id');
        if (! $actor) {
            throw new RuntimeException('Create a local administrator before loading the fictional family.');
        }
        $actor = (int) $actor;
        $archived = Graph::mutate($actor, function () use ($actor) {
            if (DB::table('persons')->exists()) {
                throw new RuntimeException('The family is not empty. No fictional profiles were added.');
            }
            $ids = [];
            $labels = [1 => 'Fictional Elder Rowen', 2 => 'Fictional Elder Avery', 3 => 'Fictional Morgan Rowen',
                4 => 'Fictional Casey Rowen', 11 => 'Fictional Member With A Long Name For Card Layout',
                15 => 'Fictional عضو', 29 => 'Fictional Jordan', 30 => 'Fictional Jordan'];
            for ($n = 1; $n <= 30; $n++) {
                $birth = match ($n) {
                    1 => ['year' => 1939, 'precision' => 'year', 'qualifier' => 'about'],
                    2 => ['year' => 1942, 'month' => 4, 'precision' => 'month'],
                    3 => ['year' => 1966, 'month' => 8, 'day' => 17, 'precision' => 'day'],
                    default => null,
                };
                $attrs = ['full_name' => $labels[$n] ?? sprintf('Fictional Member %02d', $n),
                    'birth' => $birth, 'gender' => $n === 1 ? 'male' : ($n === 2 ? 'female' : 'unknown'),
                    'life_status' => $n === 1 ? 'deceased' : 'unknown'];
                $ids[$n] = People::insert(People::attributes($attrs), $actor);
            }
            $parentPairs = [
                [3, 1, 2], [4, 1, 2], [6, 3, 5], [7, 3, 5], [9, 8, 4], [10, 8, 4], [11, 6, 9], [12, 6, 9],
                [14, 3, 13], [16, 15, 7], [18, 17, 10], [19, 11, null], [20, 11, null], [21, 12, null],
                [22, 16, null], [23, 16, null], [24, 18, null], [25, 18, null], [26, 14, null],
                [27, 14, null], [28, 14, null], [29, 19, null],
            ];
            foreach ($parentPairs as [$child, $father, $mother]) {
                Graph::parentLocked($ids[$father], $ids[$child], 'father', $actor);
                if ($mother) {
                    Graph::parentLocked($ids[$mother], $ids[$child], 'mother', $actor);
                }
            }
            foreach ([[1, 2], [3, 5], [4, 8], [6, 9], [3, 13], [7, 15], [10, 17]] as [$a, $b]) {
                Graph::partnershipLocked($ids[$a], $ids[$b], $actor);
            }
            foreach ([1, 3, 4] as $position => $n) {
                DB::table('featured_elders')->insert([
                    'id' => (string) Str::ulid(), 'person_id' => $ids[$n], 'title' => 'Sample Branch '.($position + 1),
                    'sort_order' => ($position + 1) * 10, 'is_enabled' => true, 'default_depth' => 3,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $ids[7];
        }, 'family-admin');

        Graph::archive($archived, $actor, true, 1, 'Fictional structural placeholder fixture.');
    }
}
