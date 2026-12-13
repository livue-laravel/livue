<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use LiVue\LiVueServiceProvider;

describe('view:cache', function () {

    beforeEach(function () {
        $this->compiledPath = sys_get_temp_dir() . '/livue-view-cache-' . bin2hex(random_bytes(6));
    });

    afterEach(function () {
        File::deleteDirectory($this->compiledPath);
    });

    it('runs on a fresh deploy, before any component was compiled', function () {
        // A fresh deploy: the compiled path is configured and nothing has been written to it.
        config(['livue.compiled_path' => $this->compiledPath]);

        expect(is_dir($this->compiledPath))->toBeFalse();

        $provider = app()->getProvider(LiVueServiceProvider::class);
        (fn () => $this->registerViews())->call($provider);

        $hints = View::getFinder()->getHints();

        expect($hints['livue-sfc'])->toContain($this->compiledPath . '/sfc');
        expect($hints['livue-mfc'])->toContain($this->compiledPath . '/mfc');
        expect(is_dir($this->compiledPath . '/sfc'))->toBeTrue();
        expect(is_dir($this->compiledPath . '/mfc'))->toBeTrue();

        // view:cache walks every registered namespace and throws on a missing folder.
        $this->artisan('view:cache')->assertSuccessful();
    });
});
