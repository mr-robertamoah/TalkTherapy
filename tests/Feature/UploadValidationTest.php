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

test('reporting refuses html and svg evidence, and accepts a png', function () {
    [$session, $client, $counsellor] = upv_session();
    $therapy = $session->for;

    foreach ([upv_htmlAsPng(), upv_svg()] as $file) {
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

// FileService (defence in depth) -----------------------------------------------------------------

test('the stored extension comes from the detected type and the allowlist, never the client', function () {
    $service = FileService::new();
    $store = fn (UploadedFile $file) => $service->uploadFile(FileUploadDTO::new()->fromArray(['file' => $file, 'path' => 'others']))['name'];

    // Even if validation were bypassed: html and svg never land with a scriptable extension.
    expect($store(upv_htmlAsPng()))->toEndWith('.'.FileService::FALLBACK_EXTENSION)
        ->and($store(upv_realUpload('<html><script></script></html>', 'page.html', 'text/html')))->toEndWith('.bin')
        ->and($store(upv_svg()))->toEndWith('.bin')
        ->and($store(upv_realUpload('<?php echo 1;', 'shell.php', 'image/png')))->toEndWith('.bin')
        ->and($store(upv_png()))->toEndWith('.png')
        ->and($store(UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf')))->toEndWith('.pdf');

    foreach (Storage::disk('public')->allFiles('others') as $path) {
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
