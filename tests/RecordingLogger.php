<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation\Tests;

use Psr\Log\AbstractLogger;
use Stringable;

/** A logger that keeps what it is given, for tests to look at. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, array<mixed>}> message and context of each record */
    public array $records = [];

    /** @param array<mixed> $context */
    public function log($level, Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $message, $context];
    }
}
