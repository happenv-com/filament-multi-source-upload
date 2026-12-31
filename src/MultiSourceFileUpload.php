<?php

declare(strict_types=1);

namespace Happenv\FilamentMultiSourceUpload;

use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\View;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Filament\Support\Enums\VerticalAlignment;
use Happenv\FilamentMultiSourceUpload\Exceptions\RemoteFileFetchException;
use Happenv\FilamentMultiSourceUpload\Support\RemoteFileFetcher;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class MultiSourceFileUpload extends FileUpload
{
    /**
     * Longer than the slowest import (every redirect hop has its own timeout),
     * so the lock ends by itself only when the process died before releasing it.
     */
    private const int IMPORT_LOCK_SECONDS = 120;

    private const string IMPORT_LOCK_PREFIX = 'filament-multi-source-upload:import:';

    protected bool | Closure $hasUrlImport = true;

    protected bool | Closure $allowPrivateNetworks = false;

    protected int | Closure | null $maxUrlImportSize = null;

    protected int | Closure | null $maxConcurrentUrlImports = 4;

    protected string | Closure | null $urlTabLabel = null;

    protected string | Closure | null $fileTabLabel = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The source switch joins Filament's own label row, after the hint,
        // hint icon and hint actions the field already renders there — so a
        // `->hint()` or `->hintAction()` on the field keeps its place and the
        // label stays the wrapper's (accessible, inline-label aware). The
        // switch talks to the panes below through a `msu-tab` event keyed by
        // the field, since the two live in different Alpine scopes.
        $hints = $this->childComponents[static::AFTER_LABEL_SCHEMA_KEY] ?? [];

        $this->afterLabel(fn (MultiSourceFileUpload $component): array => [
            ...($component->evaluate($hints) ?? []),
            ...($component->hasUrlImport() ? [$component->makeSourceSwitch()] : []),
        ]);
    }

    protected function makeSourceSwitch(): View
    {
        return View::make('filament-multi-source-upload::components.source-switch')
            ->viewData([
                'eventKey' => $this->getTabEventKey(),
                'fileTabLabel' => $this->getFileTabLabel(),
                'urlTabLabel' => $this->getUrlTabLabel(),
            ]);
    }

    /**
     * The switch and the panes talk over a window-wide `msu-tab` event. The
     * schema key alone repeats across instances of the same form on one page,
     * so the owning Livewire component's ID scopes the event to this field.
     */
    protected function getTabEventKey(): string
    {
        return $this->getLivewire()->getId() . '.' . $this->getKey();
    }

    public function urlImport(bool | Closure $condition = true): static
    {
        $this->hasUrlImport = $condition;

        return $this;
    }

    public function allowPrivateNetworks(bool | Closure $condition = true): static
    {
        $this->allowPrivateNetworks = $condition;

        return $this;
    }

    public function maxUrlImportSize(int | Closure | null $kilobytes): static
    {
        $this->maxUrlImportSize = $kilobytes;

        return $this;
    }

    /**
     * How many URL imports may run at the same time, all users together. The
     * count lives in the default cache store, so it covers whatever shares that
     * store: the whole app, or one tenant when each has its own cache prefix.
     */
    public function maxConcurrentUrlImports(int | Closure | null $count): static
    {
        $this->maxConcurrentUrlImports = $count;

        return $this;
    }

    public function urlTabLabel(string | Closure | null $label): static
    {
        $this->urlTabLabel = $label;

        return $this;
    }

    public function fileTabLabel(string | Closure | null $label): static
    {
        $this->fileTabLabel = $label;

        return $this;
    }

    public function hasUrlImport(): bool
    {
        return (bool) $this->evaluate($this->hasUrlImport);
    }

    public function allowsPrivateNetworks(): bool
    {
        return (bool) $this->evaluate($this->allowPrivateNetworks);
    }

    public function getEffectiveMaxUrlImportSize(): int
    {
        return $this->evaluate($this->maxUrlImportSize)
            ?? $this->getMaxSize()
            ?? 25600;
    }

    public function getMaxConcurrentUrlImports(): ?int
    {
        return $this->evaluate($this->maxConcurrentUrlImports);
    }

    public function getFileTabLabel(): string
    {
        return $this->evaluate($this->fileTabLabel)
            ?? __('filament-multi-source-upload::multi-source-file-upload.file_tab');
    }

    public function getUrlTabLabel(): string
    {
        return $this->evaluate($this->urlTabLabel)
            ?? __('filament-multi-source-upload::multi-source-file-upload.url_tab');
    }

    /**
     * The file pane is the field's own content; the URL pane joins it here,
     * inside the field wrapper, so the label row (label, hints, hint actions
     * and the source switch) stays put whichever pane is showing.
     *
     * @internal Filament marks wrapEmbeddedHtml() internal; it is the one
     * seam between a field's content and its wrapper, hence overridden here.
     *
     * @param  array<string, mixed>  $extraWrapperAttributes
     */
    public function wrapEmbeddedHtml(
        string $html,
        array $extraWrapperAttributes = [],
        ?VerticalAlignment $inlineLabelVerticalAlignment = null,
        string | Htmlable | null $labelPrefix = null,
        string | Htmlable | null $labelSuffix = null,
        string $labelTag = 'label',
    ): string {
        if ($this->hasUrlImport()) {
            $html = view('filament-multi-source-upload::components.multi-source-file-upload', [
                'filePane' => $html,
                'key' => $this->getKey(),
                'eventKey' => $this->getTabEventKey(),
                'urlPlaceholder' => __('filament-multi-source-upload::multi-source-file-upload.url_placeholder'),
                'importLabel' => __('filament-multi-source-upload::multi-source-file-upload.import'),
                'genericErrorMessage' => __('filament-multi-source-upload::multi-source-file-upload.import_failed'),
            ])->render();
        }

        return parent::wrapEmbeddedHtml($html, $extraWrapperAttributes, $inlineLabelVerticalAlignment, $labelPrefix, $labelSuffix, $labelTag);
    }

    /**
     * The base implementation returns `null` for TemporaryUploadedFile entries,
     * so a freshly imported file has no preview until the form is saved. Patch
     * those entries with a preview payload (using Livewire's signed temp URL for
     * previewable types) so the thumbnail appears immediately.
     *
     * PHP does not inherit method attributes: without its own the browser may
     * not call this method, and FilePond shows none of the saved files.
     *
     * @return array<string, array{name: string, size: int, type: ?string, url: ?string, openableUrl?: string, downloadableUrl?: string}|null>|null
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getUploadedFiles(): ?array
    {
        $files = parent::getUploadedFiles();

        if ($files === null) {
            return null;
        }

        foreach ($this->getRawState() ?? [] as $fileKey => $file) {
            if ($file instanceof TemporaryUploadedFile && ($files[$fileKey] ?? null) === null) {
                $files[$fileKey] = $this->previewPayloadForTemporaryFile($file);
            }
        }

        return $files;
    }

    /**
     * @return array{name: string, size: int, type: ?string, url: ?string}|null
     */
    private function previewPayloadForTemporaryFile(TemporaryUploadedFile $file): ?array
    {
        // Already cleaned up from the temporary disk: reading its size would
        // throw, and take the whole list of files down with it.
        if (! $file->exists()) {
            return null;
        }

        $url = null;

        try {
            $url = $file->temporaryUrl();
        } catch (Throwable) {
            // Not a previewable type (e.g. pdf/zip): fall back to no thumbnail
            // until the file is saved and served from the target disk.
            $url = null;
        }

        return [
            'name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'type' => $file->getMimeType(),
            'url' => $url === null ? null : Str::sanitizeUrl($url),
        ];
    }

    /**
     * The base implementation coerces every state entry to a string and drops
     * any that do not exist on the target disk. A freshly imported (or uploaded)
     * TemporaryUploadedFile lives on the temporary disk, so that check would
     * discard it whenever the schema re-hydrates between requests — breaking
     * multi-file accumulation. Keep temp files unconditionally; only validate
     * already-stored string paths against the disk.
     */
    public function hydrateFiles(): void
    {
        $shouldFetchFileInformation = $this->shouldFetchFileInformation();

        $this->rawState(
            array_filter(Arr::wrap($this->getRawState()), function (mixed $file) use ($shouldFetchFileInformation): bool {
                if ($file instanceof TemporaryUploadedFile) {
                    return true;
                }

                if (blank($file)) {
                    return false;
                }

                if (! $shouldFetchFileInformation) {
                    return true;
                }

                try {
                    return $this->getDisk()->exists($file);
                } catch (FilesystemException) {
                    return false;
                }
            }),
        );
    }

    /**
     * Fetch a user-supplied URL server-side (SSRF-, size- and timeout-guarded)
     * and hand its bytes back to the browser as a base64 data URL, together with
     * the sniffed filename, MIME type and size. The client turns this into a real
     * File and feeds it to FilePond via `addFile()`, so a URL-sourced file flows
     * through the exact same pipeline as a local upload — client-side type/size
     * validation, preview, the temporary upload and the eventual save included.
     * No file state is written here; FilePond owns the file from this point on.
     *
     * The request waits for a server the user chose, so each user gets one import
     * at a time, and all users together a few: slow links must not occupy every
     * PHP worker of the app.
     *
     * @return array{name: string, type: ?string, size: int, dataUrl: string}|array{error: string}
     */
    #[ExposedLivewireMethod]
    public function fetchRemoteFile(string $url): array
    {
        if (! $this->hasUrlImport() || $this->isDisabled()) {
            return ['error' => __('filament-multi-source-upload::multi-source-file-upload.import_failed')];
        }

        $url = trim($url);

        if ($url === '') {
            return ['error' => __('filament-multi-source-upload::multi-source-file-upload.reason_empty_url')];
        }

        $locks = $this->acquireImportLocks();

        if ($locks === null) {
            return ['error' => __('filament-multi-source-upload::multi-source-file-upload.import_failed')];
        }

        try {
            return $this->importRemoteFile($url);
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @return array{name: string, type: ?string, size: int, dataUrl: string}|array{error: string}
     */
    private function importRemoteFile(string $url): array
    {
        try {
            $file = app(RemoteFileFetcher::class)->fetch(
                url: $url,
                allowPrivateNetworks: $this->allowsPrivateNetworks(),
                maxSizeKb: $this->getEffectiveMaxUrlImportSize(),
            );
        } catch (RemoteFileFetchException $exception) {
            return ['error' => $exception->translatedReason()];
        }

        try {
            $mimeType = $file->getMimeType();

            return [
                'name' => $file->getClientOriginalName(),
                'type' => $mimeType,
                'size' => $file->getSize(),
                'dataUrl' => 'data:' . $mimeType . ';base64,' . base64_encode($file->get()),
            ];
        } finally {
            // We only needed the bytes; the browser re-uploads through FilePond's
            // own pipeline, so drop this server-side temporary copy right away.
            $file->delete();
        }
    }

    /**
     * The user's own lock and one of the shared slots, or `null` when the user
     * already runs an import or every slot is taken. Refused rather than queued:
     * waiting for a free slot would hold the worker just the same.
     *
     * @return array<Lock>|null
     */
    private function acquireImportLocks(): ?array
    {
        $store = Cache::getStore();

        if (! $store instanceof LockProvider) {
            return [];
        }

        $userLock = $store->lock($this->getImportLockKey(auth()->user()), self::IMPORT_LOCK_SECONDS);

        if (! $userLock->get()) {
            return null;
        }

        $slots = $this->getMaxConcurrentUrlImports();

        if ($slots === null) {
            return [$userLock];
        }

        for ($slot = 1; $slot <= $slots; $slot++) {
            $slotLock = $store->lock(self::IMPORT_LOCK_PREFIX . "slot:{$slot}", self::IMPORT_LOCK_SECONDS);

            if ($slotLock->get()) {
                return [$userLock, $slotLock];
            }
        }

        $userLock->release();

        return null;
    }

    /**
     * The database is part of the key because user IDs repeat between tenants
     * that have a database each, and those may share one cache.
     */
    private function getImportLockKey(?Authenticatable $user): string
    {
        $owner = $user instanceof Authenticatable
            ? [
                $user::class,
                $user instanceof Model ? $user->getConnection()->getDatabaseName() : null,
                $user->getAuthIdentifier(),
            ]
            : ['guest', request()->ip()];

        return self::IMPORT_LOCK_PREFIX . hash('sha256', serialize($owner));
    }
}
