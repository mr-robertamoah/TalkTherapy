<?php

namespace Database\Seeders;

use App\Enums\LicensingAuthorityTypeEnum;
use App\Enums\LicensingTypeEnum;
use App\Models\Language;
use App\Models\LicensingAuthority;
use App\Models\Profession;
use App\Models\Religion;
use App\Models\TherapyCase;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

// SCRUM-572: the reference data the app needs on every server -- languages, religions, therapy cases, professions and
// licensing authorities. The one source for them: `php artisan talktherapy:bootstrap` (any server, production included)
// and the local DatabaseSeeder both call this. Production-safe: no factories and no Faker (the production image has
// no dev packages), and no RefusesOutsideLocal (nothing here is an account). Idempotent: a row is matched by name and
// only added when missing -- an existing one is never changed or deleted, so an admin's later edits stay.
class ReferenceDataSeeder extends Seeder
{
    public const LANGUAGES = [
        ['name' => 'English'],
        ['name' => 'French'],
        ['name' => 'Twi'],
        ['name' => 'Ewe'],
        ['name' => 'Ga'],
        ['name' => 'Spanish'],
        ['name' => 'German'],
        ['name' => 'Mandarin'],
        ['name' => 'Arabic'],
        ['name' => 'Portuguese'],
    ];

    public const RELIGIONS = [
        ['name' => 'Christianity'],
        ['name' => 'Islam'],
        ['name' => 'Traditional'],
        ['name' => 'Atheist'],
        ['name' => 'Judaism'],
        ['name' => 'Buddhism'],
        ['name' => 'Hinduism'],
        ['name' => 'Agnostic'],
    ];

    public const THERAPY_CASES = [
        ['name' => 'Anxiety Disorders', 'description' => 'General anxiety, panic attacks, social anxiety'],
        ['name' => 'Depression', 'description' => 'Major depressive disorder, seasonal depression'],
        ['name' => 'Relationship Issues', 'description' => 'Couple therapy, family conflicts, communication problems'],
        ['name' => 'Trauma and PTSD', 'description' => 'Post-traumatic stress, childhood trauma, abuse recovery'],
        ['name' => 'Addiction Recovery', 'description' => 'Substance abuse, behavioral addictions'],
        ['name' => 'Grief and Loss', 'description' => 'Bereavement, loss of loved ones, life transitions'],
        ['name' => 'Stress Management', 'description' => 'Work stress, life pressures, burnout'],
        ['name' => 'Self-Esteem Issues', 'description' => 'Low confidence, self-worth, body image'],
        ['name' => 'Anger Management', 'description' => 'Anger control, emotional regulation'],
        ['name' => 'Eating Disorders', 'description' => 'Anorexia, bulimia, binge eating'],
        ['name' => 'Sleep Disorders', 'description' => 'Insomnia, sleep anxiety, sleep hygiene'],
        ['name' => 'Academic/Career Counseling', 'description' => 'Study stress, career transitions, performance anxiety'],
    ];

    public const PROFESSIONS = [
        ['name' => 'Clinical Psychologist'],
        ['name' => 'Licensed Clinical Social Worker'],
        ['name' => 'Marriage and Family Therapist'],
        ['name' => 'Licensed Professional Counselor'],
        ['name' => 'Psychiatrist'],
        ['name' => 'Addiction Counselor'],
        ['name' => 'Trauma Specialist'],
        ['name' => 'Child Psychologist'],
        ['name' => 'Cognitive Behavioral Therapist'],
        ['name' => 'Art Therapist'],
    ];

    // `type` is NOT NULL with no default. The old seeder left it out, and MySQL stored the enum's first value
    // (GOVERMENTAL); it is spelled out here so every database (SQLite in tests included) gets the same rows.
    public const LICENSING_AUTHORITIES = [
        ['name' => 'National Identification Authority', 'type' => LicensingAuthorityTypeEnum::govermental->value, 'license_type' => LicensingTypeEnum::both->value],
        ['name' => 'Ghana Psychology Council', 'type' => LicensingAuthorityTypeEnum::govermental->value, 'license_type' => LicensingTypeEnum::file->value],
        ['name' => 'American Psychological Association', 'type' => LicensingAuthorityTypeEnum::govermental->value, 'license_type' => LicensingTypeEnum::file->value],
        ['name' => 'British Psychological Society', 'type' => LicensingAuthorityTypeEnum::govermental->value, 'license_type' => LicensingTypeEnum::file->value],
        ['name' => 'National Association of Social Workers', 'type' => LicensingAuthorityTypeEnum::govermental->value, 'license_type' => LicensingTypeEnum::file->value],
    ];

    // What each list is, by model (the order is the insert order: other seeders take "the first profession" by id).
    private const LISTS = [
        'languages' => [Language::class, self::LANGUAGES],
        'religions' => [Religion::class, self::RELIGIONS],
        'therapy cases' => [TherapyCase::class, self::THERAPY_CASES],
        'professions' => [Profession::class, self::PROFESSIONS],
        'licensing authorities' => [LicensingAuthority::class, self::LICENSING_AUTHORITIES],
    ];

    /**
     * Adds whatever is missing, recorded as added by $addedBy (a saved account; the bootstrap passes the super
     * administrator). Returns how many rows of each list were added this time.
     *
     * @return array<string, int>
     */
    public function run(?User $addedBy = null): array
    {
        // `db:seed --class=ReferenceDataSeeder` resolves the parameter to a new, unsaved account: fall back to the
        // first active super administrator (not closed or suspended, as talktherapy:bootstrap counts them), so rows are
        // never left without who added them.
        if (! $addedBy?->exists) {
            $addedBy = User::query()->whereSuperAdmin()->whereNotAccountSuspended()->orderBy('id')->first()
                ?? throw new RuntimeException('No active super administrator to record the reference data against. Run `php artisan talktherapy:bootstrap` instead.');
        }

        $added = [];

        foreach (self::LISTS as $label => [$model, $rows]) {
            $added[$label] = 0;

            foreach ($rows as $attributes) {
                if ($model::query()->where('name', $attributes['name'])->exists()) {
                    continue;
                }

                (new $model)->forceFill([
                    ...$attributes,
                    'addedby_type' => $addedBy->getMorphClass(),
                    'addedby_id' => $addedBy->getKey(),
                ])->save();

                $added[$label]++;
            }
        }

        return $added;
    }
}
