<?php

namespace LiVue;

use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use LiVue\Features\SupportBladeDirectives\LiVueBladeDirectives;
use LiVue\Features\SupportBladeDirectives\SupportBladeDirectives;
use LiVue\Features\SupportMultiFile\MultiFileCompiler;
use LiVue\Features\SupportSingleFile\SingleFileCompiler;
use LiVue\Facades\LiVueAsset;
use LiVue\Features\SupportAssets\SupportAssets;
use LiVue\Features\SupportBroadcast\SupportBroadcast;
use LiVue\Features\SupportAttributes\SupportAttributes;
use LiVue\Features\SupportComposables\SupportComposables;
use LiVue\Features\SupportCallableMethods\SupportCallableMethods;
use LiVue\Features\SupportConsoleCommands\SupportConsoleCommands;
use LiVue\Features\SupportDirtyTracking\SupportDirtyTracking;
use LiVue\Features\SupportDownloads\SupportDownloads;
use LiVue\Features\SupportErrorBoundary\SupportErrorBoundary;
use LiVue\Features\SupportFileUploads\SupportFileUploads;
use LiVue\Features\SupportFragments\SupportFragments;
use LiVue\Features\SupportHooks\HookRegistry;
use LiVue\Features\SupportJson\SupportJson;
use LiVue\Features\SupportLazy\SupportLazy;
use LiVue\Features\SupportModelable\SupportModelable;
use LiVue\Features\SupportMultiFile\CssScopingService;
use LiVue\Features\SupportMultiFile\SupportMultiFile;
use LiVue\Features\SupportPagination\SupportPagination;
use LiVue\Features\SupportPersistentMiddleware\SupportPersistentMiddleware;
use LiVue\Features\SupportReactiveProps\SupportReactiveProps;
use LiVue\Features\SupportRendering\LiVueCompilerEngine;
use LiVue\Features\SupportRendering\SupportRendering;
use LiVue\Features\SupportSingleFile\SupportSingleFile;
use LiVue\Features\SupportStores\SupportStores;
use LiVue\Features\SupportStreaming\SupportStreaming;
use LiVue\Features\SupportTransition\SupportTransition;
use LiVue\Features\SupportValidation\SupportValidation;
use LiVue\Http\Middleware\LiVueAssetInjectionMiddleware;
use LiVue\Http\Middleware\LiVueRequestValidator;
use LiVue\Synthesizers\CarbonSynth;
use LiVue\Synthesizers\CollectionSynth;
use LiVue\Synthesizers\EloquentModelSynth;
use LiVue\Synthesizers\EnumSynth;
use LiVue\Synthesizers\FormSynth;
use LiVue\Synthesizers\SynthesizerRegistry;
use LiVue\Synthesizers\TemporaryUploadedFileArraySynth;
use LiVue\Synthesizers\TemporaryUploadedFileSynth;

class LiVueServiceProvider extends ServiceProvider
{
    /**
     * Register package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/livue.php', 'livue');

        $this->app->singleton(EventBus::class);
        $this->app->singleton(HookRegistry::class);
        $this->app->singleton(LifecycleManager::class);
        $this->app->singleton(LiVueManager::class);
        $this->app->singleton(\LiVue\Features\SupportAssets\AssetManager::class);

        // SFC and MFC compilers
        $this->app->singleton(SingleFileCompiler::class, function ($app) {
            return new SingleFileCompiler($app->make(Filesystem::class));
        });

        $this->app->singleton(CssScopingService::class);

        $this->app->singleton(MultiFileCompiler::class, function ($app) {
            return new MultiFileCompiler(
                $app->make(Filesystem::class),
                $app->make(CssScopingService::class)
            );
        });

        $this->app->singleton(SynthesizerRegistry::class, function () {
            $registry = new SynthesizerRegistry();

            $registry->register(new EloquentModelSynth());
            $registry->register(new CarbonSynth());
            $registry->register(new EnumSynth());
            $registry->register(new CollectionSynth($registry));
            $registry->register(new TemporaryUploadedFileSynth());
            $registry->register(new TemporaryUploadedFileArraySynth());
            $registry->register(new FormSynth());

            return $registry;
        });

        // Register facade alias
        $this->app->booting(function () {
            $loader = AliasLoader::getInstance();
            $loader->alias('LiVueAsset', LiVueAsset::class);
        });
    }

    /**
     * Bootstrap package services.
     */
    public function boot(): void
    {
        Component::setEventDispatcher($this->app['events']);
        $this->app->make(LiVueManager::class)->registerNamespace(
            config('livue.component_namespace', 'App\\LiVue')
        );

        $this->registerCompilerEngine();
        $this->registerFeatures();
        $this->registerRoutes();
        $this->registerPublishing();
        $this->registerViews();
        $this->registerAssetInjection();
    }

    /**
     * Replace the default Blade compiler engine with LiVueCompilerEngine.
     *
     * This enables $this to refer to the current LiVue component in ALL Blade
     * templates rendered during the component's render cycle — including
     * anonymous components like <x-primix-actions::modals />.
     *
     * @see LiVueCompilerEngine
     * @see \LiVue\Features\SupportRendering\RenderingStack
     */
    protected function registerCompilerEngine(): void
    {
        $this->app->make('view.engine.resolver')->register('blade', function () {
            return new LiVueCompilerEngine(
                $this->app['blade.compiler'],
                $this->app['files'],
            );
        });
    }

    /**
     * Register asset auto-injection middleware if enabled.
     *
     * The middleware is appended through the HTTP kernel, not pushed onto the router.
     * The kernel copies its own middleware groups onto the router when it is
     * constructed, so a middleware pushed onto the router before that moment is
     * silently overwritten. That is precisely the order of a test suite, and of any
     * server that resolves the kernel lazily (Pest's browser plugin, for one):
     * providers boot first, the kernel comes later, and every page renders without
     * the LiVue runtime or the import map — with no error anywhere.
     */
    protected function registerAssetInjection(): void
    {
        if (! config('livue.inject_assets', true)) {
            return;
        }

        $register = function (mixed $kernel): void {
            if ($kernel instanceof HttpKernel && array_key_exists('web', $kernel->getMiddlewareGroups())) {
                $kernel->appendMiddlewareToGroup('web', LiVueAssetInjectionMiddleware::class);

                return;
            }

            $this->app->make(Router::class)->pushMiddlewareToGroup('web', LiVueAssetInjectionMiddleware::class);
        };

        if ($this->app->resolved(HttpKernelContract::class)) {
            $register($this->app->make(HttpKernelContract::class));

            return;
        }

        $this->app->afterResolving(HttpKernelContract::class, $register);
    }

    /**
     * Register the main update route.
     */
    protected function registerRoutes(): void
    {
        $baseMiddleware = config('livue.middleware', ['web']);
        $prefix = config('livue.route_prefix', 'livue');

        Route::middleware(array_merge($baseMiddleware, [LiVueRequestValidator::class]))
            ->prefix($prefix)
            ->group(__DIR__ . '/../routes/livue.php');
    }

    /**
     * Register built-in lifecycle features.
     * Registration order determines execution order.
     */
    protected function registerFeatures(): void
    {
        $registry = $this->app->make(HookRegistry::class);

        $registry->register(SupportAssets::class);
        $registry->register(SupportReactiveProps::class);
        $registry->register(SupportAttributes::class);
        $registry->register(SupportComposables::class);
        $registry->register(SupportCallableMethods::class);
        $registry->register(SupportStores::class);
        $registry->register(SupportValidation::class);
        $registry->register(SupportRendering::class);
        $registry->register(SupportFragments::class);
        $registry->register(SupportJson::class);
        $registry->register(SupportPagination::class);
        $registry->register(SupportFileUploads::class);
        $registry->register(SupportDownloads::class);
        $registry->register(SupportLazy::class);
        $registry->register(SupportModelable::class);
        $registry->register(SupportTransition::class);
        $registry->register(SupportSingleFile::class);
        $registry->register(SupportMultiFile::class);
        $registry->register(SupportDirtyTracking::class);
        $registry->register(SupportBroadcast::class);
        $registry->register(SupportStreaming::class);
        $registry->register(SupportPersistentMiddleware::class);
        $registry->register(SupportErrorBoundary::class);
        $registry->register(SupportConsoleCommands::class);
        $registry->register(SupportBladeDirectives::class);

        // Register custom persistent middleware from config
        $customMiddleware = config('livue.persistent_middleware', []);

        if (! empty($customMiddleware)) {
            SupportPersistentMiddleware::addPersistentMiddleware($customMiddleware);
        }
    }

    /**
     * Register package views (e.g., pagination templates).
     */
    protected function registerViews(): void
    {
        $compiledPath = config('livue.compiled_path', storage_path('framework/livue'));

        // Compiled SFC and MFC views, one namespace each.
        foreach (['sfc', 'mfc'] as $kind) {
            $path = $compiledPath . '/' . $kind;

            // `view:cache`, and so `optimize`, walks every registered namespace and
            // throws on a folder that is not there. The compilers create theirs only
            // when they first compile, so on a fresh deploy nothing exists yet.
            if (! is_dir($path)) {
                @mkdir($path, 0755, true);
            }

            View::addNamespace('livue-' . $kind, $path);
        }
    }

    /**
     * Register publishable resources.
     */
    protected function registerPublishing(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/livue.php' => config_path('livue.php'),
            ], 'livue-config');

            // Publish built assets (single bundle with CSS inline)
            $this->publishes([
                __DIR__ . '/../dist/livue.js' => public_path('vendor/livue/livue.js'),
                __DIR__ . '/../dist/livue.js.map' => public_path('vendor/livue/livue.js.map'),
            ], 'livue-assets');

            $this->publishes([
                __DIR__ . '/../stubs' => base_path('stubs/livue'),
            ], 'livue-stubs');

            $this->publishes([
                __DIR__ . '/../stubs/livue-layout.stub' => resource_path('views/components/layouts/app.blade.php'),
            ], 'livue-layout');
        }
    }
}
