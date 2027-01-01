<?php

// SCRUM-586: the Terms of service (resources/js/Pages/Terms.vue, lang/en/legal.php legal.terms.*).
//
// `terms_version` is the version everyone must have agreed to (App\Support\TermsOfService). Change it only for a change
// that matters -- a new rule, fee or right -- in the same commit as the new text: on the next request every account that
// agreed to another version is asked to agree again (RequireTermsAcceptance), before it can use the app. A typo or a
// rewording that changes nothing doesn't need a new version. Written here, not read from the environment: the version
// names the text in the code, so a server can't claim a version its text isn't.
//
// `terms_effective` is the date the version took effect (YYYY-MM-DD), shown on the page.
return [
    'terms_version' => '1',
    'terms_effective' => '2027-01-01',
];
