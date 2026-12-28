<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader;

use Illuminate\Support\ServiceProvider;
use Lanyunit\FileSystem\Uploader\Drivers\AliyunOssDriver;
use Lanyunit\FileSystem\Uploader\Drivers\LocalDriver;
use Lanyunit\FileSystem\Uploader\Drivers\TencentCosDriver;

class UploaderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/uploader.php', 'uploader');

        $this->app->singleton(LocalDriver::class);
        $this->app->singleton(AliyunOssDriver::class);
        $this->app->singleton(TencentCosDriver::class);
        $this->app->singleton(UploaderManager::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/uploader.php' => config_path('uploader.php'),
            ], 'uploader-config');
        }
    }
}
