<?php

namespace App\Http\Controllers;

use App\Actions\Contact\ResolveContactAboutAction;
use App\Enums\ContactTypeEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use Illuminate\Http\Request;
use Inertia\Inertia;

// SCRUM-583 (SCRUM-560 M5): the help and support page (/support -- not /help, which is urgent help, SCRUM-33): a pointer
// to "I need help now", common questions (lang/en/support.php), the guided tours, and the "Contact us" form at #contact.
// For guests and signed-in people alike. A "Contact support" link may say what it is about
// (?topic=HELP&therapy=&group=&session=): the type is kept when it is one, and a signed-in person's therapy, group or
// session only when ResolveContactAboutAction allows it (they take part, it doesn't hide them) -- checked again on send.
class SupportController extends Controller
{
    public function __invoke(Request $request)
    {
        $about = null;
        $aboutAnonymous = false;

        if ($user = $request->user()) {
            $resolved = ResolveContactAboutAction::new()->execute($user, [
                'therapy' => $this->id($request, 'therapy'),
                'group' => $this->id($request, 'group'),
                'session' => $this->id($request, 'session'),
            ]);
            $about = $resolved['about'] ? $this->describe($resolved['about']) : null;
            $aboutAnonymous = $resolved['anonymous'];
        }

        return Inertia::render('Support', [
            'topic' => $this->topic($request),
            'about' => $about,
            'aboutAnonymous' => $aboutAnonymous,
        ]);
    }

    // A type the form offers, or nothing (?topic[]=x included -- never cast an array).
    private function topic(Request $request): ?string
    {
        $value = $request->query('topic');

        return is_string($value) ? ContactTypeEnum::tryFrom($value)?->value : null;
    }

    // A positive whole number, or nothing (anything else in the address is ignored, not an error).
    private function id(Request $request, string $key): ?int
    {
        $value = $request->query($key);

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return array{kind: string, id: int, name: string} what the form shows and sends back (its own name is the sender's to see) */
    private function describe(Session|GroupTherapy|Therapy $about): array
    {
        return [
            'kind' => match (true) {
                $about instanceof Session => 'session',
                $about instanceof GroupTherapy => 'group',
                default => 'therapy',
            },
            'id' => $about->id,
            'name' => (string) $about->name,
        ];
    }
}
