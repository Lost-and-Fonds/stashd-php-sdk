#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Stashd\PluginSdk\Input\Acquisition;
use Stashd\PluginSdk\Input\AcquisitionResult;
use Stashd\PluginSdk\Input\DiscoveredItem;
use Stashd\PluginSdk\Input\Discovery;
use Stashd\PluginSdk\Input\DiscoveryFinish;
use Stashd\PluginSdk\Input\ErrorKind;
use Stashd\PluginSdk\Input\Failure;
use Stashd\PluginSdk\Input\Resolve;
use Stashd\PluginSdk\Input\ResolvedInput;
use Stashd\PluginSdk\Input\Source;
use Stashd\PluginSdk\InputComponent;
use Stashd\PluginSdk\InputPlugin;

/**
 * Offer one fixed binary artefact without retaining state between processes.
 */
final class MinimalInput implements InputPlugin
{
    /**
     * Recognize only the example source.
     */
    public function canResolve(Source $source): bool
    {
        return $source->reference === 'fixture:binary';
    }

    /**
     * Return the ID discovery will receive, regardless of which process runs it.
     */
    public function resolve(Resolve $request): ResolvedInput
    {
        if (!$this->canResolve($request->source)) {
            throw new Failure(ErrorKind::Unsupported, 'Unknown fixture source.');
        }

        return new ResolvedInput('binary');
    }

    /**
     * Send one item and commit a checkpoint before sending the final batch.
     */
    public function discover(Discovery $discovery): void
    {
        if ($discovery->inputId !== 'binary' || !in_array($discovery->continuation, [null, 'after-binary'], true)) {
            throw new Failure(ErrorKind::InvalidData, 'Unknown input or restart position.');
        }

        if ($discovery->continuation === null) {
            $discovery->commit([new DiscoveredItem('binary', 'fixture:bytes', sizeBytes: 4)], continuation: 'after-binary');
        }

        $discovery->commit([], finish: DiscoveryFinish::exhaustive());
    }

    /**
     * Write the selected artefact through the host and return its finished receipt.
     */
    public function acquire(Acquisition $acquisition): AcquisitionResult
    {
        if ($acquisition->item->id !== 'binary' || $acquisition->item->reference !== 'fixture:bytes') {
            throw new Failure(ErrorKind::NotFound, 'Unknown fixture item.');
        }

        $writer = $acquisition->tools()->stage('application/octet-stream');
        $writer->write("\x00\xff");
        $writer->write("\x80A");

        return AcquisitionResult::complete($writer->finish());
    }
}

InputComponent::run(new MinimalInput());
