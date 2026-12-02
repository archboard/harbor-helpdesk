<?php

namespace App\Console\Commands;

use App\Actions\Api\BuildOpenApiSpec;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('api:spec {path? : Where to write the spec, openapi.json in the project root by default}')]
#[Description('Write the OpenAPI spec of /api/v1 to a file, for diffs and client generators')]
class ExportOpenApiSpec extends Command
{
    public function handle(BuildOpenApiSpec $buildOpenApiSpec): void
    {
        $path = $this->argument('path') ?? base_path('openapi.json');
        $spec = ['servers' => [['url' => '/api/v1']]] + $buildOpenApiSpec->handle();

        File::put($path, json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        $this->components->info("Wrote the OpenAPI spec to {$path}.");
    }
}
