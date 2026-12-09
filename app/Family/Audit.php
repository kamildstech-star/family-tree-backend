<?php

namespace App\Family;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Audit
{
    public static function write(int $actor, string $event, string $type, string $id, array $related = [], array $summary = []): void
    {
        $correlationId = request()->attributes->get('correlation_id');
        if (! $correlationId) {
            $correlationId = (string) Str::uuid();
            request()->attributes->set('correlation_id', $correlationId);
        }
        DB::table('audit_events')->insert([
            'id' => (string) Str::ulid(), 'actor_id' => $actor, 'event_type' => $event,
            'target_type' => $type, 'target_id' => $id,
            'related_person_ids' => json_encode(array_values(array_unique($related)), JSON_THROW_ON_ERROR),
            'change_summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            'correlation_id' => $correlationId, 'created_at' => now(),
        ]);
    }
}
