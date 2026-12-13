<?php

// SCRUM-525 (UI-16): the signed-in home page (Pages/Home.vue) -- its title, the sections only a signed-in person sees,
// and what each list says (and offers) when it is empty. The guest heading and the shared section titles are
// guest.home.*.
return [
    'title' => 'Home',
    'help' => 'Get help with the home page',
    'loading_more' => 'Loading more…',
    'more' => 'Show more',
    'recent' => [
        'title' => 'Your recent therapies',
        'empty' => 'You have no therapies yet. Start one, and a counsellor can take it on.',
        'start' => 'Start a therapy',
    ],
    'recent_groups' => [
        'title' => 'Your recent group therapies',
        'empty' => 'You are not in any group therapies yet. Join a public group, or start your own.',
        'browse' => 'Find a group',
        'start' => 'Start a group',
    ],
    'public' => [
        'empty' => 'There are no public therapies right now.',
        'groups_empty' => 'There are no public group therapies right now.',
        'start' => 'Start a therapy',
        'start_group' => 'Start a group',
        'sign_up' => 'Sign up to start one',
    ],
    'posts' => [
        'create' => 'Create post',
        'empty' => 'No posts yet.',
        'write_first' => 'Write the first post',
        'loading' => 'Loading posts…',
        'more' => 'Show more posts',
        'no_more' => 'No more posts.',
    ],
];
