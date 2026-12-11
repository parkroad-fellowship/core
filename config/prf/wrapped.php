<?php

return [
    'release' => ['month' => 12, 'day' => 1, 'time' => '08:00', 'with_narrative' => true],

    // key => [figure path in WrappedData::toArray(), threshold]
    'badges' => [
        'mission_veteran' => ['field.missions_count', 10],
        'harvest_partner' => ['impact.decisions_total', 50],
        'school_explorer' => ['reach.schools_count', 5],
        'faithful_servant' => ['field.longest_streak', 3],
        'learning_champion' => ['beyond.learning.courses_completed', 3],
        'prayer_warrior' => ['beyond.prayer.prayer_responses', 30],
    ],
];
