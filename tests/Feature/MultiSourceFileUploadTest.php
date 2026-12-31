<?php

declare(strict_types=1);

use Happenv\FilamentMultiSourceUpload\MultiSourceFileUpload;
use Happenv\FilamentMultiSourceUpload\Support\RemoteFileFetcher;
use Happenv\FilamentMultiSourceUpload\Tests\Fixtures\MultiSourceUploadTestForm;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

covers(MultiSourceFileUpload::class);

/** Real 1×1 transparent PNG, so mime sniffing yields image/png. */
function tinyPng(): string
{
    return base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
    );
}

/** Resolve the field out of a freshly mounted test form. */
function multiSourceField(array $params = []): MultiSourceFileUpload
{
    /** @var MultiSourceFileUpload $field */
    $field = Livewire::test(MultiSourceUploadTestForm::class, $params)
        ->instance()
        ->form
        ->getComponent('logo-upload');

    return $field;
}

beforeEach(function (): void {
    // Resolve the test host to a fixed public IP so the SSRF guard passes
    // without real DNS; the actual download is intercepted by Http::fake().
    app()->bind(RemoteFileFetcher::class, fn (): RemoteFileFetcher => new RemoteFileFetcher(
        hostResolver: fn (): array => ['93.184.216.34'],
    ));

    Storage::fake('public');
    Storage::fake('tmp-for-tests');
});

it('fetches a URL server-side and returns its bytes as a data URL with metadata', function (): void {
    Http::fake(['https://cdn.example.test/*' => fn () => Http::response(tinyPng(), 200, ['Content-Type' => 'image/png'])]);

    // This is the whole server-side contract now: fetch (SSRF/size guarded) and
    // hand the bytes back to the browser, which rebuilds a File and feeds it to
    // FilePond exactly like a local upload.
    $result = multiSourceField()->fetchRemoteFile('https://cdn.example.test/logo.png');

    expect($result)->toHaveKeys(['name', 'type', 'size', 'dataUrl'])
        ->and($result['type'])->toBe('image/png')
        ->and($result['size'])->toBe(strlen(tinyPng()))
        ->and($result['dataUrl'])->toStartWith('data:image/png;base64,')
        ->and(base64_decode(substr($result['dataUrl'], strlen('data:image/png;base64,'))))->toBe(tinyPng());
});

it('returns an error (not an exception) when the download fails', function (): void {
    // A non-http(s) scheme is rejected up front by the SSRF guard.
    $result = multiSourceField()->fetchRemoteFile('ftp://cdn.example.test/logo.png');

    expect($result)->toHaveKey('error')
        ->and($result)->not->toHaveKey('dataUrl')
        ->and($result['error'])->toBeString()->not->toBe('');
});

it('returns an error for an empty URL', function (): void {
    $result = multiSourceField()->fetchRemoteFile('   ');

    expect($result)->toHaveKey('error')
        ->and($result)->not->toHaveKey('dataUrl');
});

it('hands the browser the saved files through the endpoint FilePond calls', function (): void {
    Storage::disk('public')->put('logos/saved.png', tinyPng());

    Livewire::test(MultiSourceUploadTestForm::class)
        ->set('data.logo_path', ['saved' => 'logos/saved.png'])
        ->call('callSchemaComponentMethod', 'form.logo-upload', 'getUploadedFiles')
        ->assertReturned(fn (?array $files): bool => ($files['saved']['name'] ?? null) === 'saved.png'
            && str_contains((string) $files['saved']['url'], 'logos/saved.png'));
});

it('lists a temporary file with a preview', function (): void {
    Livewire::test(MultiSourceUploadTestForm::class)
        ->set('data.logo_path.new', UploadedFile::fake()->createWithContent('new.png', tinyPng()))
        ->call('callSchemaComponentMethod', 'form.logo-upload', 'getUploadedFiles')
        ->assertReturned(fn (?array $files): bool => ($files['new']['name'] ?? null) === 'new.png'
            && filled($files['new']['url']));
});

it('leaves out a temporary file that is gone from the temporary disk', function (): void {
    $form = Livewire::test(MultiSourceUploadTestForm::class)
        ->set('data.logo_path.gone', UploadedFile::fake()->createWithContent('gone.png', tinyPng()))
        ->instance();

    // Asked directly: under test, Livewire re-creates an empty file on every request.
    $disk = Storage::disk('tmp-for-tests');
    $disk->delete($disk->allFiles());

    expect($form->form->getComponent('logo-upload')->getUploadedFiles())->toBe(['gone' => null]);
});

it('drops a stored path the disk refuses instead of failing the form', function (): void {
    $component = Livewire::test(MultiSourceUploadTestForm::class);

    $component->instance()->form->fill(['logo_path' => '../outside.png']);

    expect($component->instance()->data['logo_path'])->toBe([]);
});

it('runs one URL import at a time per user', function (): void {
    $first = new User()->forceFill(['id' => 1]);
    $second = new User()->forceFill(['id' => 2]);
    $isOuterImport = true;
    $whileRunning = [];

    // The outer import is still running while its response is being built.
    Http::fake(['https://cdn.example.test/*' => function () use (&$isOuterImport, &$whileRunning, $second) {
        if ($isOuterImport) {
            $isOuterImport = false;
            $whileRunning['same user'] = multiSourceField()->fetchRemoteFile('https://cdn.example.test/two.png');

            $this->actingAs($second);
            $whileRunning['other user'] = multiSourceField()->fetchRemoteFile('https://cdn.example.test/three.png');
        }

        return Http::response(tinyPng(), 200, ['Content-Type' => 'image/png']);
    }]);

    $this->actingAs($first);
    $outer = multiSourceField()->fetchRemoteFile('https://cdn.example.test/one.png');

    expect($whileRunning['same user'])->toHaveKey('error')
        ->and($whileRunning['other user'])->toHaveKey('dataUrl')
        ->and($outer)->toHaveKey('dataUrl');

    // The lock is released once the import is over, a failed one included.
    $this->actingAs($first);

    expect(multiSourceField()->fetchRemoteFile('ftp://cdn.example.test/logo.png'))->toHaveKey('error')
        ->and(multiSourceField()->fetchRemoteFile('https://cdn.example.test/four.png'))->toHaveKey('dataUrl');
});

it('limits how many URL imports run at the same time for all users together', function (): void {
    $running = 0;
    $refused = null;

    // Every import starts the next user's one before its own response is built.
    Http::fake(['https://cdn.example.test/*' => function () use (&$running, &$refused) {
        if (++$running < 4) {
            $this->actingAs(new User()->forceFill(['id' => $running + 1]));
            $next = multiSourceField()->maxConcurrentUrlImports(2)->fetchRemoteFile('https://cdn.example.test/next.png');
            $refused ??= $next;
        }

        return Http::response(tinyPng(), 200, ['Content-Type' => 'image/png']);
    }]);

    $this->actingAs(new User()->forceFill(['id' => 1]));
    $first = multiSourceField()->maxConcurrentUrlImports(2)->fetchRemoteFile('https://cdn.example.test/one.png');

    expect($running)->toBe(2)
        ->and($refused)->toHaveKey('error')
        ->and($first)->toHaveKey('dataUrl');

    // The slots are free again, and so is the user who was refused.
    Http::swap(new Factory);
    Http::fake(['https://cdn.example.test/*' => Http::response(tinyPng(), 200, ['Content-Type' => 'image/png'])]);
    $this->actingAs(new User()->forceFill(['id' => 3]));

    expect(multiSourceField()->maxConcurrentUrlImports(1)->fetchRemoteFile('https://cdn.example.test/later.png'))->toHaveKey('dataUrl');
});

it('renders the source switch and drives FilePond from the URL pane', function (): void {
    $component = Livewire::test(MultiSourceUploadTestForm::class)
        ->assertSee('data-msu-tabs', escape: false)
        ->assertSee('From URL');
    $html = $component->html();
    $eventKey = $component->id() . '.form.logo-upload';

    expect($html)->toContain('fi-msu-switch')
        // The switch is an after-label component: Filament's own label row
        // stays, and so do the field's hint and hint actions beside it.
        ->and($html)->toContain('fi-fo-field-label-col')
        ->and($html)->toContain('Logo')
        ->and($html)->toContain('Square, please')
        ->and($html)->toContain('Look it up')
        ->and($html)->not->toContain('fi-msu-header')
        ->and(substr_count($html, 'fi-fo-field-label-content'))->toBe(1)
        // Switch and panes talk over a window event, so its key names the owning
        // Livewire component too: two instances of one form must not drive each other.
        ->and($html)->toContain("\$dispatch('msu-tab', { key: '{$eventKey}', tab: 'url' })")
        ->and($html)->toContain("this.\$dispatch('msu-tab', { key: '{$eventKey}', tab })")
        ->and($html)->not->toContain("key: 'form.logo-upload'")
        ->and($html)->toContain('x-on:msu-tab.window="followSwitch($event)"')
        // Both panes live inside the field wrapper, below the label row —
        // so the row (and the switch in it) survives showing the URL pane.
        ->and(preg_match('/data-field-wrapper[\s\S]*fi-msu-switch[\s\S]*data-msu-tabs[\s\S]*wire:ignore/', $html))->toBe(1)
        ->and(strpos($html, 'data-field-wrapper'))->toBeLessThan(strpos($html, 'data-msu-tabs'))
        // The import button no longer lives in a companion Livewire state; it
        // fetches server-side then hands the file to FilePond's own pipeline.
        ->and($html)->not->toContain('logo_path__url')
        ->and($html)->toContain('pond.addFile')
        // @js() must compile to the real key (it does inside a plain element's
        // x-data — unlike inside a Blade component attribute). Guard the regression.
        ->and($html)->not->toContain('@js(')
        ->and($html)->toContain("callSchemaComponentMethod('form.logo-upload', 'fetchRemoteFile'");
});

it('imports a link or image dropped in from another browser tab', function (): void {
    $html = Livewire::test(MultiSourceUploadTestForm::class)->html();

    // The drop is intercepted in the capture phase, before FilePond's own
    // listener takes the (often extension-less, mistyped) File the browser
    // attaches next to the URL; only http(s) links from text/uri-list count.
    expect($html)->toContain('x-on:drop.capture="importDrop($event)"')
        ->and($html)->toContain("includes('text/uri-list')")
        ->and($html)->toContain('event.stopPropagation()')
        ->and($html)->toContain('this.importFromUrl()');
});

it('renders a plain FileUpload (no tabs) when url import is disabled', function (): void {
    Livewire::test(MultiSourceUploadTestForm::class, ['urlImport' => false])
        ->assertDontSee('data-msu-tabs', escape: false)
        ->assertDontSee('From URL');
});
