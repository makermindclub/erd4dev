<?php

namespace Makermind\Erd4dev\Http\Controllers;

use Livewire\Livewire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AssetController
{
    public static function version(string $file): string
    {
        abort_unless(in_array($file, ['erd.js', 'erd.css'], true), 404);

        return substr(hash_file('sha256', __DIR__.'/../../../dist/'.$file), 0, 12);
    }

    public function show(string $file): BinaryFileResponse
    {
        $files = [
            'erd.js' => [__DIR__.'/../../../dist/erd.js', 'application/javascript'],
            'erd.css' => [__DIR__.'/../../../dist/erd.css', 'text/css'],
            'livewire.js' => [dirname((new \ReflectionClass(Livewire::class))->getFileName(), 2).'/dist/livewire.min.js', 'application/javascript'],
        ];
        foreach (['marketplace-er.json', 'clinic-er.json'] as $example) {
            $files['examples/'.$example] = [__DIR__.'/../../../resources/examples/'.$example, 'application/json'];
        }
        abort_unless(isset($files[$file]), 404);

        return response()->file($files[$file][0], ['Content-Type' => $files[$file][1]]);
    }
}
