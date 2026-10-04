<?php

namespace Tests\Support\E2E;

/**
 * Thrown when production code issues a command the canned host does not model.
 *
 * A tier-A executor must fail loudly here: silently returning an empty
 * CommandResult would let a scenario pass while proving nothing, because the
 * code under test could have stopped talking to the host entirely.
 */
final class UnexpectedWireCommand extends \RuntimeException
{
    public function __construct(
        public readonly string $command,
        ?string $reason = null,
    ) {
        parent::__construct(
            'WireHost received a command it does not model: '.$command
            .($reason !== null ? "\nReason: {$reason}" : '')
            ."\nEvery command in this pipeline is documented in WireHost::respond(); "
            .'if production code reached for something new, model it there rather than loosening this.',
        );
    }
}
