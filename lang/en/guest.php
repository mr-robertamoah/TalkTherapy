<?php

// SCRUM-482 (TT-9.3d): the public pages anyone can open signed out -- About (resources/js/Pages/About.vue) and Find
// Therapy (PublicTherapies.vue). A sentence with a link or bold words in it is split into keys around that element
// (`…_start` / `…_end`), never one line with markup in it: translated text is never rendered as HTML.
return [
    'about' => [
        'title' => 'About',
        'hero' => [
            'greeting' => 'Hello',
            'welcome_to' => 'Welcome to',
            'intro' => 'Your journey to mental wellness starts here. Connect with verified mental health professionals in a secure, supportive environment.',
            'scroll' => 'Scroll to learn more',
        ],
        'mission' => [
            'title' => 'Our Mission',
            'lead' => 'Holistic wellbeing - emotional, psychological, and social - is achievable for everyone.',
            'body' => 'We connect individuals with verified, professional counsellors who are certified through recognized governmental, professional, or religious institutions. This creates meaningful relationships that help people overcome existing mental health challenges or prevent them altogether.',
        ],
        'vision' => [
            'title' => 'Our Vision',
            'lead' => 'To build understanding and focus on',
            'focus' => 'MENTAL HEALTH ISSUES',
            'body' => 'Enhancing the use of social and systematic approaches in handling matters regarding mental health through innovative technology and human connection.',
        ],
        'offer' => [
            'title' => 'What we are to you',
            'for' => 'For',
            'individuals' => [
                'title' => 'Individuals',
                'challenges_start' => "Life presents us with countless challenges every day. The way we handle these challenges shapes who we become. But you don't have to face them alone.",
                'challenges_end' => 'connects you with professional counsellors who can guide you through your emotional, psychological, and social journey with confidence and clarity.',
                'haven_start' => "Sometimes you can't pinpoint what's wrong—you just don't feel right. That's exactly when",
                'haven_end' => 'becomes your safe haven for healing and self-discovery.',
                'control_lead' => "You're in complete control:",
                'control_body' => 'Choose to remain anonymous, decide on payment terms, and set your own pace. Our verified counsellors invest their time, expertise, and care to help transform your life—consider supporting them as they support you.',
                'remember' => 'Remember: Not all advice is helpful advice. Choose verified professionals who truly understand your journey.',
            ],
            'professionals' => [
                'title' => 'Mental Health Professionals',
                'share_lead' => 'Share your expertise',
                'share_body' => 'through meaningful posts on our dedicated mental health platform. Build your professional presence while contributing to a community focused on mental wellness and healing.',
                'connect_lead' => 'Connect with those who need you most.',
                'connect_body' => 'Send or receive therapy requests, offer both individual and group sessions, and set your own terms—whether free, paid, or donation-based. Your flexibility helps make mental health support accessible to everyone.',
                'growth_lead' => 'Professional Growth:',
                'growth_body' => 'Even with free sessions, receive donations and build lasting relationships with clients who value your expertise and dedication to their mental health journey.',
            ],
        ],
        'founder' => [
            'title' => 'Meet the Founder',
            'avatar_alt' => 'counsellor avatar',
            'name' => 'Robert Amoah',
            'bio' => 'A software engineer with experience in full-stack web development.',
        ],
        'story' => [
            'title' => 'Our Story',
            'quote' => '"Sometimes our greatest challenges become the foundation for our most meaningful contributions."',
            'setback_start' => "I was expectant of a positive result from the selection process of a program in which I was very much interested. Throughout the selection process, I gave my all and I was very certain about getting picked for the program. To me, it was a lifechanging opportunity. After the fourth selection stage (the stages being five), I suddenly stopped hearing from the coordinator, even after leaving numerous texts in her DM. After a while it dawned on me. I could not get into the program! This broke me. Yes, I know I am not some wood to be broken, but you get it. Everything seemed alright till I suddenly couldn't get myself to do anything. This took weeks. It was a terrible experience. I was",
            'setback_emphasis' => 'depressed',
            'setback_end' => "and I couldn't do anything about it.",
            'idea_start' => 'I know myself to be strong, and so I could not bring myself to finding someone with whom to talk. I cannot tell if I was simply shy or too proud. The issue persisted for weeks. This led to me deferring from an online software engineering program. Even when I finally got myself out with a smiling face, I still had a worried mind. It was in this abyss that the idea to have a platform that can help individuals, like myself, with mental health issues, popped up in my mind. The question whose answer birthed this application was:',
            'idea_question' => 'Could there be a platform which allowed individuals stay anonymous and still seek help from professionals?',
        ],
        'testimonials' => [
            'title' => 'Testimonials',
            'empty' => 'No testimonials to show for now.',
            'empty_user' => 'If you feel this app has had an impact, do share a testimonial.',
            'empty_guest' => 'You may have a look around the app and you may want to testify soon.',
            'add' => 'add testimonial',
        ],
        'features' => [
            'title' => 'Features',
            'empty' => 'no features',
        ],
        'stats' => [
            'title' => 'Statistics',
            'users' => 'Users',
            'counsellors' => 'Counsellors',
            'therapies' => 'Therapies',
        ],
        'closing' => 'Your mental wellness journey starts with a single conversation.',
    ],
    'public_therapies' => [
        'title' => 'Public therapies',
        'heading' => 'Discover Available Therapy Sessions',
        'empty' => 'No public therapies available at the moment.',
        'loading' => 'Loading therapies...',
        'load_more' => 'Load More',
        'no_more' => 'No more therapies to load',
        // SCRUM-528: when the list couldn't be fetched.
        'failed' => "We couldn't load therapies. Check your connection and try again.",
        'retry' => 'Retry',
    ],
    // SCRUM-528: the home page (Pages/Home.vue) -- what a signed-out visitor is told first (the intro video's words,
    // marketing/social/posts/001-intro.yml), and the titles of the sections everyone sees.
    'home' => [
        'heading' => 'A safe place to talk.',
        'intro' => 'TalkTherapy connects you with verified counsellors. Every counsellor is checked before they can take you on.',
        'sections' => [
            'public_therapies' => 'Public therapies',
            'public_group_therapies' => 'Public group therapies',
            'posts' => 'Posts',
            'view_all' => 'View all →',
        ],
    ],
];
