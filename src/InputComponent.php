<?php

declare(strict_types=1);

namespace Stashd\PluginSdk;

use Stashd\PluginSdk\Diagnostics\Trace;
use Stashd\PluginSdk\Diagnostics\TraceLevel;
use Stashd\PluginSdk\Runtime\Codec\FrameChannel;
use Stashd\PluginSdk\Runtime\ExportRunner;
use Throwable;

/**
 * Connect an Input to the host from the executable declared in its manifest.
 */
final class InputComponent
{
    /**
     * Serve the Input on stdin and stdout until the host closes the channel.
     *
     * Use this at the executable's entry point. An unusable channel exits nonzero
     * with a brief diagnostic on stderr so stdout remains reserved for frames.
     */
    public static function run(InputPlugin $plugin): void
    {
        ini_set('display_errors', 'stderr');

        try {
            (new ExportRunner(new FrameChannel(STDIN, STDOUT), new Trace(TraceLevel::Off, STDERR)))->run($plugin, 1_048_576);
        } catch (Throwable) {
            fwrite(STDERR, "Input component could not continue.\n");
            exit(1);
        }
    }
}
