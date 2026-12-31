<?php

// SCRUM-482 (TT-9.3d): legal text -- the privacy policy (resources/js/Pages/Privacy.vue). The loader keeps this group
// English for a language until it's marked legal_reviewed (config/locales.php): a lawyer checks it first. Shown through
// <LocalizedText>, so a page in another language marks it lang="en". A sentence with bold words or a link in it is
// split into keys around that element (`…_lead` / `…_body`), never one line with markup in it.
return [
    'privacy' => [
        'title' => 'Privacy',
        'home_label' => 'TalkTherapy home',
        'back' => 'Back to TalkTherapy',
        'heading' => 'Privacy policy',
        'draft_notice' => 'This policy describes how TalkTherapy handles your information today. It has not yet been reviewed by a lawyer, and may change before TalkTherapy launches.',
        'nav' => [
            'label' => 'On this page',
            'who' => 'Who we are',
            'collect' => 'What we collect',
            'google' => 'Signing in with Google',
            'why' => 'Why',
            'sharing' => 'Who sees it',
            'confidential' => 'Confidential messages',
            'journal' => 'Your journal',
            'check_ins' => 'Check-ins',
            'counsellor_notes' => "Counsellors' notes",
            'recordings' => 'Session recordings',
            'urgent' => 'Urgent help',
            'safety_flags' => 'Safety concerns',
            'admin_access' => 'Administrators',
            'retention' => 'How long we keep it',
            'cookies' => 'Cookies',
            'rights' => 'Your rights',
            'contact' => 'Contact',
        ],
        'who' => [
            'title' => 'Who we are',
            'run_by' => 'TalkTherapy is run by',
            'controller' => 'TalkTherapy GH',
            'responsibility' => ", in Ghana. TalkTherapy GH decides how your personal information is used and is responsible for it under Ghana's Data Protection Act, 2012 (Act 843). You can reach us at",
        ],
        'collect' => [
            'title' => 'What we collect',
            'account_lead' => 'Your account:',
            'account_body' => "your name, username, email address, password (stored only in scrambled form), country, gender and date of birth. When you set a new password, we check it isn't one known from data breaches by sending the first 5 characters of a scrambled version of it to the Have I Been Pwned service; the password itself never leaves TalkTherapy.",
            'preferences_lead' => 'Your preferences:',
            'preferences_body' => 'the languages, religions and concerns you choose, so we can suggest counsellors and therapies. Concerns and religion can say something about your health and beliefs, so please only share what you are comfortable with.',
            'therapy_lead' => 'Your therapy:',
            'therapy_body' => 'the therapies and groups you start or join, their sessions and topics, your messages and the files you attach, and the notes a counsellor keeps about sessions and messages.',
            'counsellors_lead' => 'Counsellors:',
            'counsellors_body' => 'your profile, and the licence and national ID documents you upload to be verified.',
            'identity_lead' => 'Age and identity checks:',
            'identity_body' => "the documents you upload when asked to confirm your age or identity, and the details of a guardian who looks after a minor's account.",
            'payments_lead' => 'Payments:',
            'payments_body' => 'what was paid, by whom and for what. Card payments are handled by Paystack; we never see or store your full card number.',
            'technical_lead' => 'Technical information:',
            'technical_body' => 'the network address and time of your visits (deleted every day), and — when an administrator reads content — the device and network address they used.',
        ],
        'google' => [
            'title' => 'Signing in with Google',
            'intro' => "You can sign up or sign in with a Google account instead of, or as well as, a password. When you do, Google tells us that account's id, its email address and its name.",
            'keep_lead' => 'What we keep:',
            'keep_body' => "the Google account's id and when you connected it. When you sign up with Google, we also keep its email address as your account's email if it is a Gmail or Google Workspace address and no other account uses it.",
            'dont_keep_lead' => "What we don't keep:",
            'dont_keep_body' => "the name on your Google account (you choose a username instead), your Google photo, your Google password, or any Google access -- we can't read anything else in your Google account or act for you there.",
            'disconnect_lead' => 'Disconnecting:',
            'disconnect_body' => 'you can disconnect Google from your profile at any time once your account has a password. Closing your account disconnects it at once.',
        ],
        'why' => [
            'title' => 'Why we use it',
            'provide_lead' => 'To provide TalkTherapy',
            'provide_body' => '— connecting you with counsellors, running therapies, sessions, chat and video, and handling payments — because you asked us to.',
            'consent_lead' => 'With your consent',
            'consent_body' => 'for anything sensitive you choose to share, such as your concerns, religion, and what you say in therapy. You can stop sharing it at any time.',
            'safety_lead' => 'To keep people safe',
            'safety_body' => '— verifying counsellors, checking ages, reviewing complaints, suspending accounts, and keeping records of who accessed what.',
            'legal_lead' => 'To meet our legal obligations',
            'legal_body' => ', such as keeping payment records.',
            'no_selling' => 'We do not sell your information, and we do not use it for advertising.',
        ],
        'sharing' => [
            'title' => 'Who sees it',
            'counsellors_lead' => 'Your counsellors and the members of your groups',
            'counsellors_body' => 'see what you share in those therapies. In an anonymous therapy or group, your name is hidden from the others.',
            'consults_lead' => 'Other counsellors your counsellor consults.',
            'consults_body' => "A counsellor may open a case discussion about your therapy with other counsellors on TalkTherapy, to get advice. These discussions are between counsellors only, and you don't see them.",
            'guardian_lead' => 'A guardian',
            'guardian_body' => "of a minor is told about, and can approve, parts of the minor's use of TalkTherapy.",
            'administrators_lead' => 'Administrators',
            'administrators_body' => ', as described below.',
            'providers_lead' => 'Service providers who work for us:',
            'providers_body' => 'Paystack (payments), Daily or Amazon Chime (video calls), an email delivery provider (emails), and the cloud servers TalkTherapy runs on. They may only use your information to provide that service to us.',
            'fonts_lead' => 'Bunny Fonts',
            'fonts_body' => ', which serves the typeface our pages use, receives your network address when a page loads.',
            'pwned_lead' => 'Have I Been Pwned',
            'pwned_body' => ", when you set a new password: it receives only the first 5 characters of a scrambled version of the password, never the password or who you are. If it doesn't answer, your password is accepted without the check.",
            'authorities_lead' => 'Authorities',
            'authorities_body' => ', only where the law requires it.',
        ],
        'confidential' => [
            'title' => 'Confidential messages',
            'intro' => "When you mark a message as confidential, only you and the person you sent it to can read it. Other people in the conversation can't, even in a group.",
            'exception' => 'There is one exception: a complaint. If someone reports a conversation, an administrator may read confidential messages, but only:',
            'while_open' => 'while the report is open or being reviewed;',
            'conversation' => 'in the conversation the report is about;',
            'reported_person' => 'messages sent or received by the person the report is about — nobody else\'s;',
            'not_involved' => 'if the administrator is not part of the report themselves; and',
            'reason' => 'after writing down why they need to.',
            'recorded' => "Every such read is recorded: which administrator, which messages, when, the reason they gave, and the device and network address they used. These records can't be changed or deleted, and are kept permanently. When the review closes, the person who reported and the person the report is about are told whether confidential messages were read. Neither is told which administrator reviewed it.",
        ],
        'journal' => [
            'title' => 'Your journal',
            'private' => "If you keep a journal, only you can read it. Your counsellor, a guardian, an organisation and the TalkTherapy team have no way to open it in the app, and it is stored encrypted. Because nobody reads it, nobody will notice if you write that you're struggling -- use \"I need help now\" or talk to your counsellor instead.",
            'kept' => 'We keep it until you delete it. When you close your account, it is deleted straight away. You can export it as a PDF (we ask for your password first, and tell you each time), and it is in the copy of your data.',
        ],
        'counsellor_notes' => [
            'title' => "Your counsellor's notes",
            'body' => "Your counsellor may keep private notes about your sessions. You can't see them, and neither can other counsellors. Your counsellor can download a copy of the notes they wrote (never your messages), after confirming it's them; keeping that copy safe is then their professional responsibility. If you were anonymous, the copy doesn't name you.",
        ],
        'check_ins' => [
            'title' => 'Check-ins',
            'seen_by' => "Your counsellor may send you a short, standard questionnaire (the PHQ-9 or GAD-7) about how you've been. Your answers and score are seen only by you and that counsellor -- not a guardian, an organisation or the TalkTherapy team -- and stored encrypted. They are not a diagnosis.",
            'attention' => "If an answer suggests you may be thinking of hurting yourself, we show you how to get urgent help straight away and tell your counsellor that an answer needs their attention (the notice never says what it was). Nobody watches the answers live. When your account is erased, your answers and scores are deleted; your counsellor's record keeps that a check-in was sent, and whether an answer needed their attention.",
        ],
        // SCRUM-494 (TT-3.4g, SCRUM-29): session recording. Pending SCRUM-364's legal review, with the consent wording
        // (video.recording.consent.*) and the recordings lists (recordings.*); recording stays off (RECORDING_ENABLED)
        // until then. :days is video.recording.retention_days and :hold_days video.recording.complaint_hold_max_days
        // (RetentionPeriods) -- never written in. The provider sentence holds while Daily keeps the file until we copy it
        // in; if recordings were ever written straight to our own storage (SCRUM-495), it changes. "Delete Daily's copy"
        // assumes Daily's DELETE removes the stored file at once (asked of Daily support, video-real-provider-checklist.md).
        // `who` assumes RECORDING_VIEWERS=client,counsellor (the default): if that changes, this text must change with it
        // (production-checklist.md). Administrators listen only through an open complaint about the session or its
        // therapy, and only one who had no part in the session, the therapy or the complaint
        // (EnsureUserCanPlaySessionRecordingAction). Their plays are logged (admin_content_accesses) but deliberately not
        // listed on the person's "What we hold about you" (SCRUM-493), so the text doesn't promise they can see them.
        'recordings' => [
            'title' => 'Session recordings',
            'what' => 'In a video session of a one-to-one therapy, the counsellor can ask to record it. Only the sound is recorded, never the picture, and only if both of you agree in the call. Either of you can turn recording off at any time, and it then stays off for the rest of that session. Sessions with someone under 18, anonymous therapies, group sessions and urgent help chats are never recorded.',
            'provider' => 'While a session is being recorded, the sound is held for a short time by our video provider, Daily. When the recording is finished, we copy it into TalkTherapy\'s own private storage and delete Daily\'s copy.',
            'kept' => 'A recording is normally kept for :days days, then deleted automatically.',
            'deleted' => 'It is deleted sooner if either of you turns recording off for that session or deletes the recording, if either of you closes your account or has it erased, or if the therapy is deleted. A recording is shared by both of you, not copied, so turning recording off or deleting it deletes every recording of that session for both of you.',
            'concern' => 'If a concern about the session or its therapy is being looked into, a recording may be kept longer -- even after one of you has turned recording off, deleted it or closed your account -- but never more than :hold_days days after it would otherwise have been deleted. During that time only an administrator reviewing the concern can listen to it.',
            'who' => 'Who can listen: the two people in the session, from the therapy\'s page; each of you can also see and delete the recordings you are in on "What we hold about you". While a concern about the session or its therapy is being looked into, a TalkTherapy administrator who had no part in the session, the therapy or the concern can also listen to it. Each time an administrator listens is recorded, and these records are kept so that administrators\' access can be checked.',
        ],
        'urgent' => [
            'title' => 'Urgent help',
            // Quotes the help-now button (safety.help_now.button): keep the two the same when translating.
            'request' => 'When you tap "I need help now" and ask for a counsellor, we keep a record of your request: when you asked, your country and whether you were under 18 at the time, the one-line note you wrote (if any), whether you asked anonymously, which counsellor answered, and how it ended. The emergency numbers shown are public numbers; looking them up isn\'t recorded against you.',
            'summary' => 'Counsellors who are asked see only a short summary: your first name (or "Anonymous"), whether you are an adult or under 18, your country, your languages and your note. The counsellor who answers and you can both read the chat afterwards. It isn\'t shared with your guardian or anyone else, and if the counsellor invites you to a regular therapy afterwards, the chat isn\'t copied into it.',
            'administrators' => "Administrators look after urgent help requests, but don't see who asked unless one of them chooses to look, and every such look is recorded, as below. If an administrator needs to read an urgent help chat's messages -- for example, to look into a report -- they can, in the same way as other conversations, and each read is recorded too.",
            'reports' => 'A counsellor who was asked, or who answered, can report a request they believe was a prank or abusive. Administrators review it seeing only "Anonymous" (or your first name, if you didn\'t ask anonymously), your note and what happened -- not who you are -- unless one of them chooses to look (recorded, as above), and a request with a report under review is kept until the review is finished. Being reported doesn\'t stop you asking for help, and you aren\'t told about a report; if an account is suspended because of one, its owner is told in the usual way.',
            'alerts' => 'Counsellors can choose to be alerted on their devices when someone needs urgent help (a browser notification). The alert only says that someone needs help. It is passed, encrypted, through the notification service of the counsellor\'s browser or phone maker, and carries only a reference number, nothing about you. For this, we keep the address and a label (such as "Chrome on Android") of each device a counsellor turns alerts on for, until they turn it off or sign out there.',
        ],
        'safety_flags' => [
            'title' => 'When a counsellor is worried about your safety',
            'raised' => 'If your counsellor thinks you may need more care than therapy here can give -- for example specialist or inpatient care -- they can raise a safety concern with the TalkTherapy team. They record how urgent it is, why they think so (kept encrypted), whether they talked it through with you, and whether emergency services were contacted.',
            'handled' => "Administrators are alerted without your name or the reason. One administrator takes it on; only they can see who it is about and why, every such look is recorded, and what they do and decide is kept in a record that can't be changed. Administrators who are close to you -- for example your guardian, or someone in the same group -- are never shown it. The concern doesn't change anything else you see in TalkTherapy.",
            'outcome' => 'You may be sent a short message in TalkTherapy (never by email) making sure you know how to get help, without the reason. If you are under 18, your guardian may be asked to check in with you, unless there is a safeguarding reason not to; the administrator decides. The record of the concern is kept; if you close your account, the written reasons and notes in it are erased.',
        ],
        'admin_access' => [
            'title' => 'What administrators can see',
            'scope' => 'To keep TalkTherapy safe, administrators can open any therapy or group — including its background story — and read the messages and attachments in any therapy, group or discussion, except confidential messages, covered above. They can also see the licence and identity documents people upload to be verified.',
            'recorded' => "Every time an administrator opens one of these without being part of it themselves, it is recorded: which administrator, what they opened, when, and the device and network address they used. Opening the same file again within a few minutes is recorded once. These records can't be changed or deleted, are kept permanently, and can be reviewed by senior administrators. Messages in public therapies, which anyone can read, are not recorded.",
        ],
        'retention' => [
            'title' => 'How long we keep it',
            'open' => 'Your account, preferences and therapy content are kept while your account is open.',
            'closed_account' => "Deleting your account closes it: it can no longer be used or seen by others. :days days after it is closed, your personal details are erased: your name, username, email address, date of birth, gender, country, preferences and profile photo, along with your notifications, your messages to TalkTherapy support and our replies, any identity document still waiting for a check, and your counsellor profile's contact details. If your account is suspended, or a complaint about you is still open, at that point, this happens once that is over.",
            'messages' => 'Messages you sent stay in the conversations of the people you sent them to, shown as from a "Deleted user", and the therapies you took part in stay part of other people\'s history. If you want those erased as well, email us and we will remove or anonymise what we can, except the records below, which we keep to account for what happened.',
            'counsellor_profile' => 'A counsellor profile is removed permanently :days days after it is deleted, with its uploaded verification documents. A record that a licence was verified (its issuer and number) is kept.',
            'records_kept' => "Payment records, complaint and suspension records, and records of administrators' access are kept even after an account is closed.",
            'admin_reads' => "Records of administrators reading content are kept permanently and can't be changed.",
            'verification_history' => "A counsellor's verification history (when they were verified, reminded, re-verified, when it ended, and any revocation with the reason given) is kept permanently and can't be changed, as a record of their professional standing. It names licences only by reference, never their numbers or documents, and only administrators see it.",
            'help_chat' => "An urgent help chat's messages, your note and any administrator's note on the request are deleted :days days after the chat ended (later only while a complaint about it is still open, or a safety concern about it is still being dealt with). A record that the request happened, without them, is kept.",
            'notifications' => 'Your notifications are deleted :days days after they were sent (a counsellor profile\'s follow its owner\'s choice). You can choose a shorter or longer period in your profile. A "check in" support message from the TalkTherapy team that you haven\'t dismissed yet is kept until you do. Closing your account deletes your notifications as described above.',
            // SCRUM-584 (SCRUM-560 M6): :days is config support.message_retention_days (RetentionPeriods contactMessage). The
            // period sentence is shown only while that setting is usable; the rest always.
            'support_messages' => 'A message you send to TalkTherapy support, with our replies, can be read only by administrators, and each time one of them opens it, that is recorded. Closing your account deletes your support messages and our replies to them when your personal details are erased (including any you sent while signed out, from your account\'s verified email address).',
            'support_messages_period' => 'A support message is kept until the team has dealt with it, then deleted :days days after it was marked handled and last answered.',
            // SCRUM-558 (M5): :days is config limits.session_end_review_note_retention_days (RetentionPeriods
            // sessionEndConcern); shown only while that setting is usable.
            'session_end_concern' => 'If you tell us something was wrong with how a session ended, only administrators read what you wrote (each time one of them opens it, that is recorded), and the other people in the session are told only that a concern was raised. Your words and your name on it are deleted :days days after an administrator decided it, or when your personal details are erased after you close your account; the decision itself is kept with the session.',
            'session_pin' => 'For an in-person session, the exact map pin of where it takes place is deleted :days days after the session ends; the written landmark is kept. Only the people in that therapy or group, and administrators, can see them.',
            'documents' => 'Verification and identity documents are deleted on the schedule below.',
        ],
        'documents' => [
            'title' => 'Verification documents',
            'identity' => 'Identity documents for age or identity checks are deleted :days days after the check is decided.',
            'rejected' => "When a counsellor's verification is turned down, their documents are deleted :days days later.",
            'national_id' => 'When it is accepted, the national ID scan and number are deleted :days days later. The professional licence is kept as the record of what verified them.',
            'abandoned' => 'Documents uploaded but never sent for verification are deleted :days days after upload.',
            'file_gone' => 'A record that the document existed is kept, but the file itself is gone.',
        ],
        'suspensions' => [
            'title' => 'Complaints and suspensions',
            'intro' => 'After a complaint is reviewed, a senior administrator may suspend the person it was about: either their whole account, or only their work as a counsellor, for a set time or until it is lifted. The person is told why, until when, and how to appeal once; the appeal is decided by a different administrator. They are never told who reported them.',
            'no_deleting' => "While suspended, you can't delete your own account. This keeps a suspension from being avoided by deleting the account and signing up again.",
            'payouts' => "A suspended counsellor's payouts are held until the suspension ends, including one requested just before. Nothing they earned is taken away.",
            'clients' => "A suspended counsellor's clients are told the counsellor is unavailable — not why.",
            'records' => 'Suspension records, and what happened to them, are kept.',
        ],
        'cookies' => [
            'title' => 'Cookies',
            'body' => 'We only use the cookies TalkTherapy needs to work: one that keeps you signed in, one that protects your forms from being submitted by other websites, and, if you tick "Remember me", one that keeps you signed in between visits. We don\'t use advertising or tracking cookies.',
        ],
        'rights' => [
            'title' => 'Your rights',
            'intro' => "Under Ghana's Data Protection Act, you can ask us to:",
            'access' => 'tell you what personal information we hold about you, and give you a copy;',
            'correct' => 'correct it if it is wrong;',
            'delete' => 'delete it, unless we have to keep it (see above);',
            'stop' => 'stop using it for a particular purpose.',
            'complain' => "Email us to ask. If you're not happy with our answer, you can complain to Ghana's Data Protection Commission.",
            'your_data_start' => 'Signed in, you can see a summary of what we hold about you on',
            'your_data_link' => 'What we hold about you',
        ],
        'children' => [
            'title' => 'Children',
            'body' => 'Someone under 18 needs a guardian on TalkTherapy for some things, such as video calls. Their guardian is told about their therapies and suspensions, and can approve requests on their behalf.',
        ],
        'contact' => [
            'title' => 'Contact and changes',
            'questions' => 'Questions about this policy or your information:',
            'changes' => "(TalkTherapy GH, Ghana). If we change this policy in a way that matters, we'll say so on this page before the change takes effect.",
        ],
    ],
];
