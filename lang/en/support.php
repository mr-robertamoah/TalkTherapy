<?php

// SCRUM-583 (SCRUM-560 M5): the help and support page (Pages/Support.vue, /support). Its pointer to urgent help is
// safety wording, so it lives in safety.php (safety.support_page.*). The FAQ was drafted from what the app does
// (2026-12-31) and is for the user to review: keep each answer short, plain and true to the app. A new question needs
// its key added to Support.vue's FAQ list too.
return [
    'title' => 'Help and support',
    'heading' => 'Help and support',
    'intro' => 'Answers to common questions, short guided tours of the app, and a way to write to the TalkTherapy team.',
    'nav' => [
        'label' => 'On this page',
        'faq' => 'Common questions',
        'tours' => 'Guided tours',
        'contact' => 'Contact us',
    ],
    'faq_heading' => 'Common questions',
    'faq' => [
        'account' => [
            'q' => 'How do I create an account?',
            'a' => 'Choose "Get started" and sign up with your email and a password, or with Google where it is offered. Confirm your email from the message we send you: you need a confirmed email to start a therapy and to get reminders.',
        ],
        'find_counsellor' => [
            'q' => 'How do I find a counsellor?',
            'a' => 'Start a therapy: say what you would like help with and how you want to meet. You can ask a counsellor to take it on, and if you make it public or open to offers, verified counsellors can offer to help. You can also join a public group therapy. Every counsellor is checked before they can take you on.',
        ],
        'requests' => [
            'q' => 'What happens after I send or get a request?',
            'a' => 'Requests -- a counsellor asked to take on a therapy, an offer to help, a request to join a group, a guardian request -- wait until the other person accepts or declines. You can see all of yours, and answer the ones sent to you, under "Requests" in the menu.',
        ],
        'sessions' => [
            'q' => 'How do sessions work?',
            'a' => 'Inside a therapy, you and your counsellor agree a session\'s time. Sessions are held online in the app, with chat and video, or in person where the therapy allows it. When a session ends, both of you confirm it ended. Your sessions are listed under "My sessions" in the menu.',
        ],
        'payments' => [
            'q' => 'Do I have to pay?',
            'a' => 'Some therapies are free; others have a price set by the counsellor, shown before you agree to it. You pay in the app, and every payment is listed under "Your payments" in the menu. If something went wrong with a payment, you can ask for a refund from the therapy it was for.',
        ],
        'anonymous' => [
            'q' => 'Can I stay anonymous?',
            'a' => 'Yes. You can start a therapy anonymously, or join a group without your name showing. Your counsellor or the group then sees you as "Anonymous" instead of your name.',
        ],
        'guardians' => [
            'q' => 'I am under 18. What do I need?',
            'a' => 'You need a guardian: an adult you trust who has a TalkTherapy account. Add them from your profile. Until a guardian accepts, your therapies and organisations wait. Your guardian is told about your therapies, but they can\'t read what you say in them.',
        ],
        'organisations' => [
            'q' => 'What are organisations?',
            'a' => 'Organisations, such as a school, a church or an employer, can bring their members to TalkTherapy and work with counsellors. An organisation may pay for its members\' therapy. You can see the organisations you belong to under "My organizations" in the menu.',
        ],
        'privacy' => [
            'q' => 'Who can see what I share?',
            'a' => 'What you say in a therapy is for the people in it. If the TalkTherapy team opens your therapy, for example to look into a report, it is recorded, and "What we hold about you" on your profile shows when. The privacy policy explains the rest.',
        ],
        'close_account' => [
            'q' => 'How do I close my account?',
            'a' => 'Go to your profile and use "Delete Account" at the bottom. You will be asked for your password. This can\'t be undone, so look at "What we hold about you" first, and contact us if you would like a copy of anything.',
        ],
    ],
    'tours' => [
        'heading' => 'Guided tours',
        'body' => 'Some pages have a short guided tour. Look for the round blue "?" button near the top of the page and press it: the tour shows you what each part of the page does.',
        'pages' => 'Pages with a tour:',
        'home' => 'Home',
        'profile' => 'Your profile',
        'preferences' => 'Preferences',
        'therapy' => 'Any of your therapies',
    ],
    'contact' => [
        'heading' => 'Contact us',
        'intro' => 'Write to the TalkTherapy team about a problem, a question or an idea. We read every message and reply by email.',
        'email' => 'You can also email us at',
    ],
];
