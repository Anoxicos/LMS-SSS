<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PrivatizeTrainingAssets extends Command
{
    protected $signature = 'training:privatize-assets';

    protected $description = 'Move existing course content from public storage to authenticated delivery';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $moved = 0;

        foreach (['courses/scorm', 'courses/slides', 'slides/files', 'slides/voice-overs'] as $directory) {
            foreach ($public->allFiles($directory) as $path) {
                if (!$private->exists($path)) {
                    $stream = $public->readStream($path);
                    if (!$stream) {
                        $this->error("Could not read {$path}.");

                        return self::FAILURE;
                    }

                    try {
                        if (!$private->put($path, $stream)) {
                            $this->error("Could not write {$path}.");

                            return self::FAILURE;
                        }
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                }

                if ($public->checksum($path) !== $private->checksum($path) || !$public->delete($path)) {
                    $this->error("Could not verify and remove the public copy of {$path}.");

                    return self::FAILURE;
                }

                $moved++;
            }
        }

        $this->info("Moved {$moved} training files to private storage.");

        return self::SUCCESS;
    }
}


