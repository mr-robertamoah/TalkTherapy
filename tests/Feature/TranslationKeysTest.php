<?php

use App\Support\Locales;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;

// SCRUM-480 (TT-9.3b, SCRUM-53): every translation key the server uses exists in lang/en, and a language that declares
// a group complete (config/locales.php `complete`) has every English line of it, placeholders included. The frontend's
// keys are checked by tests/js/i18n.test.mjs.

// The literal keys passed to __(), trans(), trans_choice(), Lang::get()/choice() and @lang/@choice in one source file.
// A variable or interpolated key (`__($status)`, "x.{$y}") can't be checked here and is skipped. Only `file.key` style
// keys count: text used as its own key (Lang::get('Hello!') in a mail) is English already -- the source language -- and
// needs no line (as App\Support\MissingTranslationKeys treats it).
function ttkKeysIn(string $source): array
{
    preg_match_all('/(?<![\w>:$])(?:__|trans|trans_choice|Lang::get|Lang::choice|@lang|@choice)\(\s*([\'"])((?:(?!\1).)+)\1/', $source, $matches);

    return array_values(array_filter($matches[2], fn (string $key) => preg_match('/^[\w-]+(\.[\w-]+)+$/', $key) === 1));
}

// Which English lines a translation of one group lacks, or words with different placeholders.
function ttkGaps(array $english, array $translated): array
{
    $placeholders = function (string $line): array {
        preg_match_all('/:([A-Za-z_]\w*)/', $line, $found);
        $names = array_unique(array_map('strtolower', $found[1]));
        sort($names);

        return $names;
    };
    $translated = Arr::dot($translated);
    $gaps = [];

    foreach (Arr::dot($english) as $key => $line) {
        if (! is_string($line)) {
            continue;
        }
        if (! is_string($translated[$key] ?? null)) {
            $gaps[] = "{$key}: missing";
        } elseif ($placeholders($line) !== $placeholders($translated[$key])) {
            $gaps[] = "{$key}: placeholders differ";
        }
    }

    return $gaps;
}

test('finds the literal file.key keys and skips variables and English-as-key text', function () {
    $source = <<<'PHP'
        __('auth.failed'); trans("validation.unique", ['attribute' => 'x']); trans_choice('common.items.count', 2);
        Lang::get('Verify your email for TalkTherapy'); __($status); __("common.{$area}.title"); $x->trans('not.this');
        @lang('common.locale.label') Lang::choice('common.other.count', 3)
        PHP;

    expect(ttkKeysIn($source))->toBe(['auth.failed', 'validation.unique', 'common.items.count', 'common.locale.label', 'common.other.count']);
});

test('every translation key used in app, resources/views and routes has an English line', function () {
    $files = collect(['app', 'resources/views', 'routes'])
        ->flatMap(fn (string $dir) => File::allFiles(base_path($dir)))
        ->filter(fn ($file) => $file->getExtension() === 'php');

    $used = $files->flatMap(fn ($file) => array_map(fn (string $key) => [$file->getRelativePathname(), $key], ttkKeysIn($file->getContents())));
    $missing = $used->reject(fn (array $use) => Lang::has($use[1], 'en', false))->map(fn (array $use) => "{$use[0]}: {$use[1]}");

    // The scan itself works (LoginRequest's failed sign-in message), and nothing is missing.
    expect($used->pluck(1))->toContain('auth.failed')
        ->and($missing->values()->all())->toBe([]);
});

test('the seed group is readable by the server too -- one store for PHP and Vue', function () {
    expect(__('common.locale.label'))->toBe('Language');
});

test('a group a language declares complete has every English line, with the same placeholders', function () {
    $english = ['locale' => ['label' => 'Language', 'greeting' => 'Hello :name'], 'count' => '{1} :count item|[2,*] :count items'];

    expect(ttkGaps($english, ['locale' => ['label' => 'Kasa', 'greeting' => 'Akwaaba :name'], 'count' => '{1} :count|[2,*] :count']))->toBe([])
        ->and(ttkGaps($english, ['locale' => ['greeting' => 'Akwaaba'], 'count' => '{1} :count|[2,*] :count']))
        ->toBe(['locale.label: missing', 'locale.greeting: placeholders differ']);
});

test('each supported language declares its complete groups, and those groups are complete', function () {
    $gaps = [];

    foreach (config('locales.supported') as $code => $locale) {
        expect($locale)->toHaveKey('complete')->and($locale['complete'])->toBeArray();

        foreach ($locale['complete'] as $group) {
            $source = lang_path("en/{$group}.php");
            $translation = lang_path("{$code}/{$group}.php");
            expect(File::exists($source))->toBeTrue("{$code} declares '{$group}' complete, but lang/en has no such group");

            $translated = File::exists($translation) ? require $translation : [];
            foreach (ttkGaps(require $source, $translated) as $gap) {
                $gaps[] = "{$code}/{$group}.{$gap}";
            }
        }
    }

    // English is the source: it declares nothing.
    expect(config('locales.supported.en.complete'))->toBe([])
        ->and($gaps)->toBe([]);
});

// Safety / legal translations present for an enabled language that isn't reviewed for them. SCRUM-486: both gates now
// keep those lines English (the frontend loader, and App\Support\ReviewGatedTranslator on the server), so such a file
// would never be shown -- the check stays as a second line of defence: an unreviewed safety or legal translation has
// no use until the review flips the flag, so the reviewed file and the flag land together, and a gate regression
// can't leak a file that was never meant to be there.
function ttkUnreviewedGatedFiles(array $codes, string $langPath): array
{
    $found = [];
    foreach ($codes as $code) {
        foreach (['safety' => 'safety_reviewed', 'legal' => 'legal_reviewed'] as $group => $flag) {
            if (config("locales.supported.{$code}.{$flag}") === true) {
                continue;
            }
            foreach (["{$langPath}/{$code}/{$group}.php", "{$langPath}/{$code}/{$group}"] as $path) {
                if (File::exists($path)) {
                    $found[] = "{$code}/".basename($path);
                }
            }
        }
    }

    return $found;
}

test('no enabled language has safety or legal translations it is not reviewed for (behind both gates)', function () {
    expect(ttkUnreviewedGatedFiles(config('locales.enabled'), lang_path()))->toBe([]);
});

test('the unreviewed-translations check finds safety.php, a safety/ folder and legal.php', function () {
    $dir = sys_get_temp_dir().'/ttk-lang-'.uniqid();
    File::ensureDirectoryExists("{$dir}/tw/safety");
    File::ensureDirectoryExists("{$dir}/fr");
    File::ensureDirectoryExists("{$dir}/en");
    File::put("{$dir}/fr/legal.php", '<?php return [];');
    File::put("{$dir}/en/safety.php", '<?php return [];');

    try {
        expect(ttkUnreviewedGatedFiles(['en', 'tw', 'fr'], $dir))->toBe(['tw/safety', 'fr/legal.php']);

        config()->set('locales.supported.tw.safety_reviewed', true);
        expect(ttkUnreviewedGatedFiles(['tw', 'fr'], $dir))->toBe(['fr/legal.php']);
    } finally {
        File::deleteDirectory($dir);
    }
});

test('the reviewed flags the frontend loader gate reads follow the config', function () {
    config()->set('locales.enabled', ['en', 'tw']);
    expect(Locales::options()[1])->toBe(['code' => 'tw', 'label' => 'Twi', 'intl' => 'ak', 'safetyReviewed' => false, 'legalReviewed' => false]);

    config()->set('locales.supported.tw.safety_reviewed', true);
    expect(Locales::options()[1])->toMatchArray(['safetyReviewed' => true, 'legalReviewed' => false]);
});
