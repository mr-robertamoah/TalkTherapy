<?php

use App\DTOs\FileUploadDTO;
use App\Enums\AdministratorTypeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\File;
use App\Models\HowTo;
use App\Models\Message;
use App\Models\Post;
use App\Models\Report;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Services\FileService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

// SCRUM-506: every user upload is validated by its server-detected type (raster images, or chat
// media), never svg/html, and FileService only ever stores an extension from its own allowlist.

// A real file on disk (not UploadedFile::fake(), whose type is whatever the test claims), so the
// type the validator and FileService see is the one finfo detects from the content.
function upv_realUpload(string $content, string $clientName, string $clientMime): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upv_');
    file_put_contents($path, $content);

    return new UploadedFile($path, $clientName, $clientMime, null, true);
}

function upv_htmlAsPng(): UploadedFile
{
    return upv_realUpload('<html><body><script>fetch("/api/user")</script></body></html>', 'photo.png', 'image/png');
}

function upv_svg(): UploadedFile
{
    return upv_realUpload(
        '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        'logo.svg',
        'image/svg+xml',
    );
}

function upv_png(): UploadedFile
{
    return UploadedFile::fake()->image('photo.png', 20, 20);
}

// A copy of a real media fixture (generated with ffmpeg), so the test never touches the original.
function upv_fixture(string $fixture, string $clientName, string $clientMime): UploadedFile
{
    return upv_realUpload(file_get_contents(__DIR__.'/../Fixtures/uploads/'.$fixture), $clientName, $clientMime);
}

function upv_gif(): UploadedFile
{
    return upv_realUpload(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'smile.gif', 'image/gif');
}

function upv_pdf(): UploadedFile
{
    return upv_realUpload("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n", 'scan.pdf', 'application/pdf');
}

function upv_php(string $clientName = 'photo.jpg'): UploadedFile
{
    return upv_realUpload("<?php system(\$_GET['c']); ?>\n", $clientName, 'image/jpeg');
}

// A JPEG header followed by script: detected (and so accepted) as a jpeg, which is why the
// stored extension and nginx's nosniff/sandbox headers matter, not just validation.
function upv_polyglotJpeg(): UploadedFile
{
    return upv_realUpload("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00<script>alert(document.cookie)</script>", 'photo.jpg', 'image/jpeg');
}

function upv_admin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create();
}

function upv_session(): array
{
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id, 'anonymous' => false,
    ]);
    $session = Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class, 'status' => 'IN_SESSION']);

    return [$session, $client, $counsellor];
}

function upv_messagePayload(Session $session, Counsellor $counsellor, array $files): array
{
    return [
        'content' => 'See attached', 'type' => 'NORMAL',
        'fromType' => 'Counsellor', 'fromId' => $counsellor->id,
        'toType' => 'User', 'toId' => null,
        'forType' => 'Session', 'forId' => $session->id,
        'files' => $files,
    ];
}

function upv_reportPayload(User $reporter, Therapy $therapy, int $counsellorId, array $files): array
{
    return [
        'description' => 'Something happened',
        'reportableType' => 'therapy', 'reportableId' => $therapy->id,
        'addedbyType' => 'user', 'addedbyId' => $reporter->id,
        'data' => ['counsellorId' => $counsellorId],
        'files' => $files,
    ];
}

beforeEach(function () {
    // Posts and how-to steps use the default disk. Pin it, so the public-disk assertions below check
    // something whatever FILESYSTEM_DISK the environment sets (.env.testing / CI use 'local').
    config(['filesystems.default' => 'public']);
    Storage::fake('public');
    Storage::fake('message_attachments');
    Storage::fake('report_evidence');
    Notification::fake();
});

// Posts -------------------------------------------------------------------------------------------

test('creating a post refuses an html file named and typed as a png, and an svg', function () {
    $user = User::factory()->adult()->create();

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($user)->postJson(route('api.posts.create'), ['content' => 'x', 'files' => [$file]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }

    expect(Post::count())->toBe(0)->and(File::count())->toBe(0);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('creating a post accepts a png, stored with a png extension', function () {
    $this->actingAs(upv_admin())->postJson(route('api.posts.create'), ['content' => 'x', 'files' => [upv_png()]])
        ->assertOk();

    $file = Post::sole()->files()->sole();
    expect($file->name)->toEndWith('.png');
    Storage::disk('public')->assertExists($file->diskPath());
});

test('creating a post records the detected type, not the client\'s claim', function () {
    $fake = UploadedFile::fake()->image('p.png', 4, 4); // kept in a variable: its temp file goes with it
    $png = upv_realUpload(file_get_contents($fake->getRealPath()), 'photo.png', 'text/html');

    $this->actingAs(upv_admin())->postJson(route('api.posts.create'), ['content' => 'x', 'files' => [$png]])->assertOk();

    expect(Post::sole()->files()->sole()->mime)->toBe('image/png');
});

test('creating a post refuses a gif, a php payload, and a file over 10 MB', function () {
    $admin = upv_admin();
    $tooBig = UploadedFile::fake()->image('big.png')->size(10241);

    foreach ([upv_gif(), upv_php(), upv_php('shell.php'), $tooBig] as $file) {
        $this->actingAs($admin)->postJson(route('api.posts.create'), ['content' => 'x', 'files' => [$file]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }

    expect(Post::count())->toBe(0);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('creating a post accepts a file of exactly 10 MB', function () {
    $this->actingAs(upv_admin())->postJson(route('api.posts.create'), ['content' => 'x', 'files' => [UploadedFile::fake()->image('ok.png')->size(10240)]])
        ->assertOk();
});

test('a jpeg-header polyglot passes validation but is stored as .jpg', function () {
    $this->actingAs(upv_admin())->postJson(route('api.posts.create'), ['content' => 'x', 'files' => [upv_polyglotJpeg()]])
        ->assertOk();

    $file = Post::sole()->files()->sole();
    expect($file->name)->toEndWith('.jpg')->and($file->mime)->toBe('image/jpeg');
});

test('creating a post refuses more than 10 files', function () {
    $files = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.png", 4, 4), range(1, 11));

    $this->actingAs(upv_admin())->postJson(route('api.posts.create'), ['content' => 'x', 'files' => $files])
        ->assertStatus(422)->assertJsonValidationErrors('files');
    expect(Post::count())->toBe(0);
});

test('creating a post refuses a single file sent instead of a list', function () {
    $this->actingAs(upv_admin())->postJson(route('api.posts.create'), ['content' => 'x', 'files' => upv_htmlAsPng()])
        ->assertStatus(422)->assertJsonValidationErrors('files');
});

test('editing a post refuses html and svg, and accepts a png', function () {
    $admin = upv_admin();
    $post = $admin->addedPosts()->create(['content' => 'original']);

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($admin)->postJson(route('api.posts.update', ['postId' => $post->id]), ['content' => 'x', 'files' => [$file]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }
    expect($post->files()->count())->toBe(0);

    $this->actingAs($admin)->postJson(route('api.posts.update', ['postId' => $post->id]), ['content' => 'x', 'files' => [upv_png()]])
        ->assertOk();
    expect($post->files()->sole()->name)->toEndWith('.png');
});

// Messages ----------------------------------------------------------------------------------------

test('sending a message refuses html and svg attachments, and accepts a png', function () {
    [$session, , $counsellor] = upv_session();

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($counsellor->user)->postJson(route('api.messages.create'), upv_messagePayload($session, $counsellor, [$file]))
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }
    expect(Message::count())->toBe(0);

    $this->actingAs($counsellor->user)->postJson(route('api.messages.create'), upv_messagePayload($session, $counsellor, [upv_png()]))
        ->assertOk();
    $file = Message::sole()->files()->sole();
    expect($file->name)->toEndWith('.png');
    Storage::disk('message_attachments')->assertExists($file->diskPath());
});

test('a webm claimed as video stays video/webm', function () {
    [$session, , $counsellor] = upv_session();

    $this->actingAs($counsellor->user)->postJson(route('api.messages.create'), upv_messagePayload($session, $counsellor, [
        upv_fixture('audio.webm', 'clip.webm', 'video/webm'),
    ]))->assertOk();

    expect(Message::sole()->files()->sole()->mime)->toBe('video/webm');
});

test('chat accepts real recorded webm audio and mp4 video, and a gif', function () {
    [$session, , $counsellor] = upv_session();
    $files = [
        upv_fixture('audio.webm', 'recording.webm', 'audio/webm'),
        upv_fixture('video.mp4', 'clip.mp4', 'video/mp4'),
        upv_gif(),
    ];

    $this->actingAs($counsellor->user)->postJson(route('api.messages.create'), upv_messagePayload($session, $counsellor, $files))
        ->assertOk();

    // finfo reports audio-only webm as video/webm; the voice note keeps audio/webm so it renders as audio.
    $stored = Message::sole()->files()->orderBy('id')->get();
    expect($stored->pluck('mime')->all())->toBe(['audio/webm', 'video/mp4', 'image/gif'])
        ->and($stored->map(fn ($f) => pathinfo($f->name, PATHINFO_EXTENSION))->all())->toBe(['webm', 'mp4', 'gif']);
});

test('chat refuses a pdf, a php payload and a file over 10 MB', function () {
    [$session, , $counsellor] = upv_session();
    $tooBig = UploadedFile::fake()->create('big.mp4', 10241, 'video/mp4');

    foreach ([upv_pdf(), upv_php(), $tooBig] as $file) {
        $this->actingAs($counsellor->user)->postJson(route('api.messages.create'), upv_messagePayload($session, $counsellor, [$file]))
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }
    expect(Message::count())->toBe(0);
});

test('editing a message refuses html and svg attachments', function () {
    [$session, , $counsellor] = upv_session();
    $this->actingAs($counsellor->user)->postJson(route('api.messages.create'), upv_messagePayload($session, $counsellor, []))->assertOk();
    $message = Message::sole();

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($counsellor->user)->postJson(route('api.messages.update', ['messageId' => $message->id]), ['content' => 'edited', 'files' => [$file]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }
    expect($message->files()->count())->toBe(0);
});

// Reports -----------------------------------------------------------------------------------------

test('reporting refuses html, svg and gif evidence, and accepts a png', function () {
    [$session, $client, $counsellor] = upv_session();
    $therapy = $session->for;

    foreach ([upv_htmlAsPng(), upv_svg(), upv_gif()] as $file) {
        $this->actingAs($client)->postJson(route('api.reports.create'), upv_reportPayload($client, $therapy, $counsellor->id, [$file]))
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }
    expect(Report::count())->toBe(0);

    $this->actingAs($client)->postJson(route('api.reports.create'), upv_reportPayload($client, $therapy, $counsellor->id, [upv_png()]))
        ->assertOk();
    $file = Report::sole()->files()->sole();
    expect($file->name)->toEndWith('.png');
    Storage::disk('report_evidence')->assertExists($file->diskPath());
});

test('editing a report refuses html and svg evidence', function () {
    [$session, $client, $counsellor] = upv_session();
    $this->actingAs($client)->postJson(route('api.reports.create'), upv_reportPayload($client, $session->for, $counsellor->id, []))->assertOk();
    $report = Report::sole();

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($client)->postJson(route('api.reports.update', ['reportId' => $report->id]), ['files' => [$file]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }
    expect($report->files()->count())->toBe(0);
});

// How-tos -----------------------------------------------------------------------------------------

test('creating a how-to refuses an html or svg step image, and accepts a png', function () {
    $admin = upv_admin();
    $payload = fn (UploadedFile $file) => [
        'name' => 'Tour', 'description' => 'd', 'page' => 'Home',
        'howToSteps' => [['name' => 'Step', 'description' => 'd', 'position' => 1, 'elementId' => 'el', 'file' => $file]],
    ];

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($admin)->postJson(route('admin.how-tos.create'), $payload($file))
            ->assertStatus(422)->assertJsonValidationErrors('howToSteps.0.file');
    }
    expect(HowTo::count())->toBe(0);

    $this->actingAs($admin)->postJson(route('admin.how-tos.create'), $payload(upv_png()))->assertOk();
    expect(HowTo::sole()->howToSteps()->sole()->file->name)->toEndWith('.png');
});

test('editing a how-to refuses an html or svg image on an added step', function () {
    $admin = upv_admin();
    $howTo = HowTo::query()->create(['name' => 'Tour', 'description' => 'd', 'page' => 'Home', 'user_id' => $admin->id]);

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($admin)->postJson(route('admin.how-tos.update', ['howToId' => $howTo->id]), [
            'addedSteps' => [['name' => 'Step', 'description' => 'd', 'position' => 1, 'elementId' => 'el', 'file' => $file]],
        ])->assertStatus(422)->assertJsonValidationErrors('addedSteps.0.file');
    }
    expect($howTo->howToSteps()->count())->toBe(0);
});

test('editing a how-to refuses an html or svg image on an existing step, and accepts a png', function () {
    $admin = upv_admin();
    $howTo = HowTo::query()->create(['name' => 'Tour', 'description' => 'd', 'page' => 'Home', 'user_id' => $admin->id]);
    $step = $howTo->howToSteps()->create(['name' => 'Step', 'description' => 'd', 'position' => 1, 'element_id' => 'el', 'user_id' => $admin->id]);

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
        $this->actingAs($admin)->postJson(route('admin.how-tos.update', ['howToId' => $howTo->id]), [
            'howToSteps' => [['id' => $step->id, 'name' => 'Step', 'position' => 1, 'elementId' => 'el', 'file' => $file]],
        ])->assertStatus(422)->assertJsonValidationErrors('howToSteps.0.file');
    }
    expect($step->fresh()->file)->toBeNull();

    $this->actingAs($admin)->postJson(route('admin.how-tos.update', ['howToId' => $howTo->id]), [
        'howToSteps' => [['id' => $step->id, 'name' => 'Step', 'position' => 1, 'elementId' => 'el', 'file' => upv_png()]],
    ])->assertOk();
    expect($step->fresh()->file->name)->toEndWith('.png');
    Storage::disk('public')->assertExists($step->fresh()->file->diskPath());
});

test('a how-to refuses more than 30 steps in one request', function () {
    $admin = upv_admin();
    $steps = array_map(fn ($i) => ['name' => "Step {$i}", 'position' => $i, 'elementId' => 'el'], range(1, 31));

    $this->actingAs($admin)->postJson(route('admin.how-tos.create'), ['name' => 'Tour', 'page' => 'Home', 'howToSteps' => $steps])
        ->assertStatus(422)->assertJsonValidationErrors('howToSteps');
    expect(HowTo::count())->toBe(0);
});

// FileService (defence in depth) -----------------------------------------------------------------

test('the stored extension comes from the detected type and the allowlist, never the client', function () {
    $service = FileService::new();
    $store = fn (UploadedFile $file) => $service->uploadFile(FileUploadDTO::new()->fromArray(['file' => $file, 'path' => 'others', 'disk' => 'public']));

    // Even if validation were bypassed: html, svg and php never land with a scriptable extension.
    $html = $store(upv_htmlAsPng());
    expect($html['name'])->toEndWith('.'.FileService::FALLBACK_EXTENSION)
        ->and($html['mime'])->toBe('text/html') // the detected type, not the claimed image/png
        ->and($store(upv_realUpload('<html><script></script></html>', 'page.html', 'text/html'))['name'])->toEndWith('.bin')
        ->and($store(upv_svg())['name'])->toEndWith('.bin')
        ->and($store(upv_php('shell.php'))['name'])->toEndWith('.bin')
        ->and($store(upv_polyglotJpeg())['name'])->toEndWith('.jpg')
        ->and($store(upv_png())['name'])->toEndWith('.png')
        ->and($store(upv_pdf()))->toMatchArray(['mime' => 'application/pdf'])
        ->and($store(upv_pdf())['name'])->toEndWith('.pdf');

    $stored = Storage::disk('public')->allFiles('others');
    expect($stored)->toHaveCount(8);
    foreach ($stored as $path) {
        expect(pathinfo($path, PATHINFO_EXTENSION))->toBeIn(array_merge(array_values(FileService::STORED_EXTENSIONS), ['bin']))
            ->not->toBeIn(['html', 'htm', 'svg', 'php', 'phtml', 'js', 'xml']);
    }
});

test('the extension allowlist never contains a scriptable type', function () {
    foreach (['html', 'htm', 'svg', 'php', 'phtml', 'js', 'xml'] as $extension) {
        expect(array_values(FileService::STORED_EXTENSIONS))->not->toContain($extension);
    }
    foreach (['image/svg+xml', 'text/html', 'application/xml', 'text/xml'] as $mime) {
        expect(array_keys(FileService::STORED_EXTENSIONS))->not->toContain($mime);
    }
});
