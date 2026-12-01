<?php

namespace Platform\Whisper;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Platform\Core\PlatformCore;
use Platform\Core\Routing\ModuleRouter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class WhisperServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/whisper.php', 'whisper');
    }

    public function boot(): void
    {
        // Morph-Map-Alias für Organization-Verknüpfungen
        Relation::morphMap([
            'whisper_recording' => \Platform\Whisper\Models\WhisperRecording::class,
            'whisper_speaker' => \Platform\Whisper\Models\WhisperSpeaker::class,
        ]);

        if (
            config()->has('whisper.routing') &&
            config()->has('whisper.navigation') &&
            PlatformCore::modulesTableExists()
        ) {
            PlatformCore::registerModule([
                'key'        => 'whisper',
                'maturity'   => 'sandbox',
                'title'      => 'Whisper',
                'group'      => 'content',
                'routing'    => config('whisper.routing'),
                'guard'      => config('whisper.guard'),
                'navigation' => config('whisper.navigation'),
                'sidebar'    => config('whisper.sidebar'),
            ]);
        }

        if (PlatformCore::getModule('whisper')) {
            ModuleRouter::group('whisper', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            });

            // Bearer-Auth API: /api/whisper/...
            // Wird vom Dual-Channel-Upload (mic + loopback) genutzt.
            ModuleRouter::apiGroup('whisper', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
            });
        }

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->publishes([
            __DIR__.'/../config/whisper.php' => config_path('whisper.php'),
        ], 'config');

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'whisper');

        $this->registerLivewireComponents();
        $this->registerTools();

        // EntityLinkProvider for Organization snapshots
        try {
            $linkRegistry = resolve(\Platform\Organization\Services\EntityLinkRegistry::class);
            $linkRegistry->register(new \Platform\Whisper\Organization\WhisperEntityLinkProvider());
            $linkRegistry->register(new \Platform\Whisper\Organization\WhisperSpeakerEntityLinkProvider());
        } catch (\Throwable $e) {
            // Organization-Modul nicht geladen
        }

        // Inbox bridge — completed recordings flow into the Inbox triage layer.
        // Observer guards class_exists internally so this is a no-op when
        // the Inbox module is absent.
        \Platform\Whisper\Models\WhisperRecording::observe(
            \Platform\Whisper\Observers\WhisperRecordingInboxObserver::class,
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Platform\Whisper\Console\Commands\RebridgeRecordings::class,
                \Platform\Whisper\Console\Commands\RetranscribeRecordings::class,
            ]);
        }
    }

    protected function registerTools(): void
    {
        try {
            $registry = resolve(\Platform\Core\Tools\ToolRegistry::class);

            $registry->register(new \Platform\Whisper\Tools\WhisperOverviewTool());
            $registry->register(new \Platform\Whisper\Tools\ListRecordingsTool());
            $registry->register(new \Platform\Whisper\Tools\GetRecordingTool());
            $registry->register(new \Platform\Whisper\Tools\UpdateRecordingTool());
            $registry->register(new \Platform\Whisper\Tools\DeleteRecordingTool());
            $registry->register(new \Platform\Whisper\Tools\SearchRecordingsTool());
            $registry->register(new \Platform\Whisper\Tools\GetTranscriptTool());
            $registry->register(new \Platform\Whisper\Tools\ImportRecordingTool());
            $registry->register(new \Platform\Whisper\Tools\AppendSegmentsTool());
            // Stance 2: whisper ist die EINE quellen-agnostische Aufnahme-Schicht.
            // Plaud liefert Audio → RecordingIntakeService → Whisper transkribiert
            // selbst → Observer ingestet in den Eingang. (Früher: inbox.plaud.sync direkt —
            // bewusst umgedreht, damit Plaud-Aufnahmen auch in whispers Store/Suche
            // landen und künftige Anbieter denselben Weg nehmen.)
            $registry->register(new \Platform\Whisper\Tools\PlaudSyncTool());
            // Anhänge-Naht: Aufnahmen lose an Objekte anderer Module (Morph-Alias), wie slides.links.*.
            $registry->register(new \Platform\Whisper\Tools\ListRecordingLinksTool());
            $registry->register(new \Platform\Whisper\Tools\CreateRecordingLinkTool());
            $registry->register(new \Platform\Whisper\Tools\DeleteRecordingLinkTool());
            // Q&A (AskRecordingQuestionTool) moved to the Inbox enrichment
            // pipeline along with summaries and action items.
        } catch (\Throwable $e) {
            \Log::warning('Whisper: Tool-Registrierung fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }

    protected function registerLivewireComponents(): void
    {
        $basePath = __DIR__ . '/Livewire';
        $baseNamespace = 'Platform\\Whisper\\Livewire';
        $prefix = 'whisper';

        if (!is_dir($basePath)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = str_replace($basePath . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $classPath = str_replace(['/', '.php'], ['\\', ''], $relativePath);
            $class = $baseNamespace . '\\' . $classPath;

            if (!class_exists($class)) {
                continue;
            }

            $aliasPath = str_replace(['\\', '/'], '.', Str::kebab(str_replace('.php', '', $relativePath)));
            $alias = $prefix . '.' . $aliasPath;

            Livewire::component($alias, $class);
        }
    }
}
