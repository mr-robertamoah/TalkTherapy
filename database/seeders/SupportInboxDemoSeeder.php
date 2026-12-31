<?php

namespace Database\Seeders;

use App\Enums\ContactStatusEnum;
use App\Enums\ContactTypeEnum;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\Therapy;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

// SCRUM-584 (SCRUM-560 M6): messages in the support inbox (/administrator/support-messages, as any administrator --
// mr_robertamoah). Uses accounts DatabaseSeeder already made (passwords: "password"):
// - an open "Problem using TalkTherapy" (HELP) message from a guest (Ama Support Guest, ama.support.guest@example.com) -- top of the list;
// - an open general question from video_call_demo_client, about their "Video Call Demo Therapy";
// - a handled suggestion from dobchange_demo_no_guardian, with an administrator's reply in its history (written by the
//   seeder, so no email or in-app notice went out);
// - a guest's sponsorship enquiry handled 400 days ago -- past the one-year retention, so the next daily run of
//   PruneContactMessagesAction (or `php artisan schedule:test`, "prune-contact-messages") deletes it.
// Local and CI (testing) only. Running it again changes nothing -- each message is found by its sender and text --
// except that the 400-day-old message is made again once the prune has deleted it. A message whose account is missing
// is skipped.
class SupportInboxDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const GUEST_EMAIL = 'ama.support.guest@example.com';

    public const OLD_GUEST_EMAIL = 'old.sponsor.guest@example.com';

    public const ACCOUNT_SENDER = 'video_call_demo_client';

    public const HANDLED_SENDER = 'dobchange_demo_no_guardian';

    public const THERAPY = 'Video Call Demo Therapy';

    public const REPLY = "Thank you for the suggestion -- we've passed it to the team who look after reminders. We'll let you know if it changes.";

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        $admin = User::query()->whereHas('administrator', fn ($query) => $query->whereNotNull('verified_at'))->orderBy('id')->first();

        DB::transaction(function () use ($admin) {
            $this->guest(self::GUEST_EMAIL, 'Ama Support Guest', ContactTypeEnum::help,
                "I can't sign in to my account and I had a session booked for tomorrow. Can someone help me get back in?",
                now()->subHours(2));

            if ($sender = User::query()->where('username', self::ACCOUNT_SENDER)->first()) {
                $contact = $this->fromAccount($sender, ContactTypeEnum::general,
                    'How do I move my next session to a different day? I could not find the option on the therapy page.',
                    now()->subDay());

                $therapy = Therapy::query()->where('name', self::THERAPY)
                    ->where('addedby_type', $sender->getMorphClass())->where('addedby_id', $sender->id)->first();
                if ($therapy && ! $contact->about_id) {
                    $contact->about()->associate($therapy)->save();
                }
            }

            if ($admin && ($sender = User::query()->where('username', self::HANDLED_SENDER)->first())) {
                $contact = $this->fromAccount($sender, ContactTypeEnum::suggestion,
                    'It would help to get a reminder the evening before a session, not only on the day.',
                    now()->subDays(5));
                $this->handle($contact, $admin, now()->subDays(3), self::REPLY);
            }

            if ($admin) {
                $old = $this->guest(self::OLD_GUEST_EMAIL, 'Kofi Old Sponsor', ContactTypeEnum::sponsorship,
                    'Our company would like to sponsor free sessions for students. Who should we talk to?',
                    now()->subDays(420), 'Old Sponsor Ltd');
                $this->handle($old, $admin, now()->subDays(400), 'Thank you -- our partnerships lead will email you this week.');
            }
        });
    }

    private function guest(string $email, string $name, ContactTypeEnum $type, string $content, CarbonInterface $at, ?string $organisation = null): Contact
    {
        $contact = Contact::query()->whereNull('addedby_type')->where('email', $email)->where('content', $content)->first()
            ?? new Contact(['type' => $type->value, 'name' => $name, 'email' => $email, 'organisation' => $organisation, 'content' => $content]);

        return $this->saveAt($contact, $at);
    }

    private function fromAccount(User $sender, ContactTypeEnum $type, string $content, CarbonInterface $at): Contact
    {
        $contact = Contact::query()->where('addedby_type', $sender->getMorphClass())->where('addedby_id', $sender->id)
            ->where('content', $content)->first()
            ?? (new Contact(['type' => $type->value, 'content' => $content]))->addedby()->associate($sender);

        return $this->saveAt($contact, $at);
    }

    private function saveAt(Contact $contact, CarbonInterface $at): Contact
    {
        if (! $contact->exists) {
            $contact->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }

        return $contact;
    }

    // Marked handled by $admin at $at, after a reply a minute before -- once.
    private function handle(Contact $contact, User $admin, CarbonInterface $at, string $reply): void
    {
        if ($contact->events()->exists()) {
            return;
        }

        $contact->forceFill(['status' => ContactStatusEnum::handled, 'handled_at' => $at, 'handled_by' => $admin->id])->save();

        ContactEvent::query()->create(['contact_id' => $contact->id, 'user_id' => $admin->id, 'event' => ContactEvent::REPLIED,
            'body' => $reply, 'created_at' => $at->copy()->subMinute()]);
        ContactEvent::query()->create(['contact_id' => $contact->id, 'user_id' => $admin->id, 'event' => ContactEvent::HANDLED,
            'created_at' => $at]);
    }
}
