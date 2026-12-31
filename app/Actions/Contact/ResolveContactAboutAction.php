<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;

// SCRUM-583 (SCRUM-560 M5): what a "Contact us" message from $sender may say it is about, read at the moment it is asked
// (the /support page's prefill, and again when the message is sent -- CreateContactAction). A session, else a group, else a
// therapy: the first asked for that $sender takes part in right now, and never an urgent help chat. Anything else is
// dropped without a word (an error, or a note, would confirm the id exists).
//
// Security L2 (the plan's decision, logged): a therapy or group where $sender is shown as Anonymous (an anonymous
// therapy's client, an anonymous group member) is never attached either, since staff would then see that account
// linked to it. `anonymous` says one was withheld for that reason -- only ever for something $sender takes
// part in, so the page can tell them why, and nobody learns anything about a therapy they aren't in.
class ResolveContactAboutAction extends Action
{
    /**
     * @param  array{therapy?: ?int, group?: ?int, session?: ?int}  $about
     * @return array{about: Session|GroupTherapy|Therapy|null, anonymous: bool}
     */
    public function execute(User $sender, array $about): array
    {
        $anonymous = false;

        foreach ($this->candidates($about) as $candidate) {
            if (! $this->takesPartIn($sender, $candidate)) {
                continue;
            }

            if ($this->hidesSender($sender, $candidate)) {
                $anonymous = true;

                continue;
            }

            return ['about' => $candidate, 'anonymous' => false];
        }

        return ['about' => null, 'anonymous' => $anonymous];
    }

    /**
     * In the order they are preferred, each read only when the one before it didn't do (a match stops the reads).
     *
     * @return \Generator<int, Session|GroupTherapy|Therapy>
     */
    private function candidates(array $about): \Generator
    {
        $finders = [
            'session' => fn (int $id) => Session::query()->with('for')->find($id),
            'group' => fn (int $id) => GroupTherapy::query()->find($id),
            'therapy' => fn (int $id) => Therapy::query()->find($id),
        ];

        foreach ($finders as $key => $find) {
            $id = (int) ($about[$key] ?? 0);

            if ($id > 0 && ($candidate = $find($id))) {
                yield $candidate;
            }
        }
    }

    private function takesPartIn(User $sender, Session|GroupTherapy|Therapy $candidate): bool
    {
        $therapy = $candidate instanceof Session ? $candidate->for : $candidate;

        if (! $therapy || ($therapy instanceof Therapy && $therapy->isHelpChat())) {
            return false;
        }

        return (bool) $candidate->isParticipant($sender);
    }

    // The one masking rule (isMaskedToOthers): an anonymous therapy's client, a member shown as Anonymous in a group (the
    // group's flag or their own). Never the counsellor: their name is shown in the therapy anyway.
    private function hidesSender(User $sender, Session|GroupTherapy|Therapy $candidate): bool
    {
        $therapy = $candidate instanceof Session ? $candidate->for : $candidate;

        return ! $therapy || $therapy->isMaskedToOthers($sender);
    }
}
