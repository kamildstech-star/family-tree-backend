<?php

return [
    'media_disk' => env('FAMILY_MEDIA_DISK', 'local'),
    'max_photo_pixels' => max(1, (int) env('FAMILY_MAX_PHOTO_PIXELS', 16000000)),
    'orphan_photo_hours' => max(1, (int) env('FAMILY_ORPHAN_PHOTO_HOURS', 48)),
    'tree_person_cap' => min(500, max(10, (int) env('FAMILY_TREE_PERSON_CAP', 150))),
    'tree_render_cap' => min(1000, max(10, (int) env('FAMILY_TREE_RENDER_CAP', 250))),
    'tree_max_depth' => min(10, max(3, (int) env('FAMILY_TREE_MAX_DEPTH', 8))),
];
