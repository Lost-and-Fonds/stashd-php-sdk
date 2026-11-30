<?php

declare(strict_types=1);

use Stashd\PluginSdk\Runtime\Codec\FrameChannel;

/**
 * Start the manifest's executable and offer a fresh scripted host connection.
 */
function withMinimalInput(string $root, string $artifact, Closure $exercise): void
{
    $process = proc_open(['./' . $artifact], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    expect(is_resource($process))->toBeTrue();
    stream_set_timeout($pipes[1], 5);
    $channel = new FrameChannel($pipes[1], $pipes[0]);

    try {
        $hello = $channel->read();
        expect($hello->method)->toBe('hello')->and($hello->params->min)->toBe(1);
        $channel->write((object) ['protocol' => 1, 'kind' => 'response', 'id' => $hello->id,
            'result' => (object) ['protocol' => 1, 'min' => 1, 'max' => 1, 'max-frame-bytes' => 4096]]);
        $channel->negotiate(4096, $hello->params->{'max-frame-bytes'});
        $exercise($channel);
    } finally {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_terminate($process);
        proc_close($process);
    }
}

/**
 * Send a canonical Input lifecycle request with a fresh invocation ID.
 */
function minimalInputCall(FrameChannel $channel, string $method, object $params, string $id): void
{
    $channel->write((object) ['protocol' => 1, 'kind' => 'request', 'id' => $id, 'invocation' => $id,
        'method' => 'stashd:plugin/input-plugin.' . $method, 'params' => $params]);
}

/**
 * Acknowledge only the expected host callback after checking its contents.
 */
function minimalInputReply(FrameChannel $channel, stdClass $request, mixed $result): void
{
    $channel->write((object) ['protocol' => 1, 'kind' => 'response', 'id' => $request->id,
        'invocation' => $request->invocation, 'result' => $result]);
}

it('launches the packaged Input, resumes discovery and returns the staged binary receipt', function (): void {
    $example = dirname(__DIR__) . '/examples/minimal-input';
    $installed = getenv('STASHD_INPUT_FIXTURE');
    $root = $installed === false ? sys_get_temp_dir() . '/stashd-input-' . bin2hex(random_bytes(8)) : $installed;

    if ($installed === false) {
        mkdir($root, 0700);
        copy($example . '/input.php', $root . '/input.php');
        chmod($root . '/input.php', 0755);
        copy($example . '/stashd-plugin.json', $root . '/stashd-plugin.json');
        symlink(dirname(__DIR__) . '/vendor', $root . '/vendor');
    }

    try {
        $manifest = json_decode(file_get_contents($root . '/stashd-plugin.json'), false, flags: JSON_THROW_ON_ERROR);
        expect($manifest->contract)->toBe('stashd:plugin@0.19.0')->and($manifest->components->input->world)->toBe('input-world');
        $artifact = $manifest->components->input->artifact;
        [$item, $checkpoint] = withMinimalDiscovery($root, $artifact);
        withMinimalInput($root, $artifact, function (FrameChannel $host) use ($checkpoint): void {
            minimalInputCall($host, 'discover', minimalDiscoveryRequest($checkpoint), 'resume');
            $batch = $host->read();
            expect($batch->method)->toBe('stashd:plugin/input-host.commit-discovery-batch')
                ->and($batch->params->batch->items)->toBe([])
                ->and($batch->params->batch->progress->value->tag)->toBe('exhaustive');
            minimalInputReply($host, $batch, (object) ['ok' => null]);
            $response = $host->read();
            expect($response->id)->toBe('resume')->and($response->result)->toEqual((object) ['ok' => null]);
        });
        withMinimalInput($root, $artifact, function (FrameChannel $host) use ($checkpoint): void {
            minimalInputCall($host, 'discover', minimalDiscoveryRequest($checkpoint), 'reject');
            $terminal = $host->read();
            expect($terminal->params->batch->progress->tag)->toBe('finished');
            minimalInputReply($host, $terminal, (object) ['error' => 'rejected']);
            expect($host->read())->toBeNull();
        });
        withMinimalInput($root, $artifact, function (FrameChannel $host) use ($item): void {
            $params = (object) ['item' => $item, 'options' => (object) ['options' => [], 'credentials' => []]];
            minimalInputCall($host, 'acquire', $params, 'acquire');
            $area = (object) ['$resource' => (object) ['type' => 'stashd:plugin/io-host.staging-area', 'id' => 'area']];
            $writer = (object) ['$resource' => (object) ['type' => 'stashd:plugin/io-host.staged-writer', 'id' => 'writer']];
            $receipt = (object) ['reference' => 'host-artifact', 'media-type' => 'application/octet-stream', 'size-bytes' => '4', 'metadata' => []];

            foreach ([
                'io-host.open-staging-area' => $area,
                'io-host.staging-area.create' => (object) ['ok' => $writer],
                'rpc.resource-drop' => null,
            ] as $method => $result) {
                $request = $host->read();
                expect($request->method)->toBe('stashd:plugin/' . $method)->and($request->invocation)->toBe('acquire');
                minimalInputReply($host, $request, $result);
            }

            foreach ([[0, 255], [128, 65]] as $bytes) {
                $request = $host->read();
                expect($request->method)->toBe('stashd:plugin/io-host.staged-writer.write')
                    ->and($request->params->bytes)->toBe($bytes)->and($request->params->self)->toEqual($writer);
                minimalInputReply($host, $request, (object) ['ok' => null]);
            }
            $request = $host->read();
            expect($request->method)->toBe('stashd:plugin/io-host.staged-writer.finish')->and($request->params->self)->toEqual($writer);
            minimalInputReply($host, $request, (object) ['ok' => $receipt]);
            $response = $host->read();
            expect($response->id)->toBe('acquire')
                ->and($response->result->ok->artifacts)->toEqual([$receipt])
                ->and($response->result->ok->outcome)->toBe('complete');
            $params->item->reference = 'unknown';
            minimalInputCall($host, 'acquire', $params, 'missing');
            $response = $host->read();
            expect($response->id)->toBe('missing')->and($response->result->error->tag)->toBe('not-found')
                ->and($response->result->error->value->retryable)->toBeFalse();
        });
    } finally {
        if ($installed === false) {
            unlink($root . '/vendor');
            unlink($root . '/input.php');
            unlink($root . '/stashd-plugin.json');
            rmdir($root);
        }
    }
});

/**
 * Build the one-Item-limit request used both before and after interruption.
 */
function minimalDiscoveryRequest(?stdClass $checkpoint): object
{
    return (object) ['request' => (object) ['input-id' => 'binary', 'intent' => 'complete', 'options' => [],
        'continuation' => $checkpoint, 'refresh-state' => null, 'maximum-items-per-batch' => 1], 'credentials' => []];
}

/**
 * Resolve and accept one item, then interrupt before acknowledging completion.
 *
 * @return array{stdClass, stdClass}
 */
function withMinimalDiscovery(string $root, string $artifact): array
{
    $accepted = [];
    withMinimalInput($root, $artifact, function (FrameChannel $host) use (&$accepted): void {
        $source = (object) ['reference' => 'fixture:binary', 'values' => []];
        minimalInputCall($host, 'can-resolve', (object) ['source' => $source], 'probe');
        expect($host->read()->result)->toBeTrue();
        minimalInputCall($host, 'resolve', (object) ['source' => $source, 'credentials' => []], 'resolve');
        expect($host->read()->result->ok->id)->toBe('binary');
        minimalInputCall($host, 'discover', minimalDiscoveryRequest(null), 'discover');
        $batch = $host->read();
        expect($batch->method)->toBe('stashd:plugin/input-host.commit-discovery-batch')
            ->and($batch->params->batch->items)->toHaveCount(1)
            ->and($batch->params->batch->items[0]->reference)->toBe('fixture:bytes')
            ->and($batch->params->batch->progress->tag)->toBe('more');
        $accepted = [$batch->params->batch->items[0], $batch->params->batch->progress->value];
        minimalInputReply($host, $batch, (object) ['ok' => null]);
        $terminal = $host->read();
        expect($terminal->method)->toBe('stashd:plugin/input-host.commit-discovery-batch')
            ->and($terminal->params->batch->progress->tag)->toBe('finished');
    });

    return $accepted;
}
