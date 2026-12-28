<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Tests;

use Lanyunit\FileSystem\Uploader\UploaderServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            UploaderServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:Rn0wBcdN50wcfFkzNbVMO4KuT2Mv9KKFuiRSGFWDgpY=');
        $app['config']->set('app.url', 'https://api.example.com');
        $app['config']->set('cache.default', 'array');
    }
}
