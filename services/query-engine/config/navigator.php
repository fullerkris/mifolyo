<?php

return [
    'templates' => ['research', 'personal', 'community', 'newsroom', 'learning', 'project', 'blank'],
    'widgets' => [
        'pins' => 'My interests', 'feed' => 'Community feed', 'events' => 'Upcoming events',
        'library' => 'Library', 'sources' => 'Recent research', 'questions' => 'Open questions',
        'activity' => 'Watch activity', 'suggestions' => 'Explore',
    ],
    'feeds' => ['following' => 'Following', 'latest' => 'Latest', 'trending' => 'Trending'],
    'statuses' => [
        'unread' => 'Unread',
        'reviewing' => 'Reviewing',
        'relevant' => 'Relevant',
        'needs_verification' => 'Needs verification',
        'conflicting' => 'Conflicting',
        'referenced' => 'Referenced',
        'archived' => 'Archived',
    ],
    'scopes' => [
        'all' => 'All research',
        'sources' => 'Sources only',
        'notes' => 'Notes only',
        'highlights' => 'Highlights',
        'questions' => 'Open questions',
        'indexed' => 'Indexed web',
        'communities' => 'Communities',
        'combined' => 'Research + forum + web',
    ],
    // Only these explicit modes may rerun a saved query outside the private library.
    'external' => [
        'web' => ['label' => 'Web', 'route' => 'search'],
        'exact' => ['label' => 'Exact web', 'route' => 'search.exact'],
        'images' => ['label' => 'Images', 'route' => 'search.images'],
    ],
];
