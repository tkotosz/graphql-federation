<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation;

/** A subgraph whose resolvers or reference resolvers don't match its schema. */
final class InvalidSubgraph extends \InvalidArgumentException
{
}
