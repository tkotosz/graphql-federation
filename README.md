# tkotosz/graphql-federation

[![License](https://poser.pugx.org/tkotosz/graphql-federation/license)](https://packagist.org/packages/tkotosz/graphql-federation)
[![Latest Stable Version](https://poser.pugx.org/tkotosz/graphql-federation/version)](https://packagist.org/packages/tkotosz/graphql-federation)
[![CI](https://github.com/tkotosz/graphql-federation/actions/workflows/ci.yml/badge.svg)](https://github.com/tkotosz/graphql-federation/actions/workflows/ci.yml)

[GraphQL Federation v2](https://www.apollographql.com/docs/graphos/schema-design/federated-schemas/federation)
subgraphs, schema first, on [webonyx/graphql-php](https://github.com/webonyx/graphql-php).

You write the schema as SDL and give a resolver for each field that needs one, by name
(`'Query.book' => …`). The package adds what a federation gateway (Apollo Router, Hive
Gateway, …) needs from a subgraph:

- **`_service { sdl }`** returns your SDL exactly as written, for composition.
- **`_entities`** loads the entities other subgraphs point to, through one reference resolver
  per entity type.
- **The federation directives** (`@key`, `@shareable`, `@external`, `@requires`, `@provides`,
  `@tag`, `@inaccessible`, `@override`, `@authenticated`, `@context`, `@cost`, …) can be used
  without defining them; definitions your SDL has itself are kept.

It needs no framework: give it the request's query and variables, send back the array it
returns. Its dependencies are webonyx/graphql-php and psr/log.

```sh
composer require tkotosz/graphql-federation
```

PHP 8.4 or later.

## Usage

```php
<?php

use Tkotosz\GraphQLFederation\Subgraph;

require 'vendor/autoload.php';

$books = ['1' => ['id' => '1', 'title' => 'Dune']];

$subgraph = new Subgraph(
    sdl: <<<'GRAPHQL'
        extend schema @link(url: "https://specs.apollo.dev/federation/v2.3", import: ["@key"])

        type Book @key(fields: "id") {
          id: ID!
          title: String!
        }

        type Query {
          book(id: ID!): Book
        }
        GRAPHQL,
    resolvers: [
        'Query.book' => fn ($root, array $args) => $books[$args['id']] ?? null,
    ],
    references: [
        // A Book another subgraph points to, loaded by its key fields.
        'Book' => fn (array $representation) => $books[$representation['id']] ?? null,
    ],
);

echo json_encode($subgraph->execute('{ book(id: "1") { title } }')), "\n";
echo json_encode($subgraph->execute(
    'query($r: [_Any!]!) { _entities(representations: $r) { ... on Book { title } } }',
    ['r' => [['__typename' => 'Book', 'id' => '1']]],
)), "\n";
```

```text
{"data":{"book":{"title":"Dune"}}}
{"data":{"_entities":[{"title":"Dune"}]}}
```

The second query is what the gateway sends when another subgraph's field returns a `Book`.

### Resolvers

- **`resolvers`**: `'Type.field' => function (mixed $parent, array $args, mixed $context, ResolveInfo $info)`.
  A field without one reads the property or array key of the same name from its parent value.
- **`references`**: `'Type' => function (array $representation, mixed $context)`, for every
  object type with a `@key`; the representation holds `__typename` and the key fields. Return
  the entity, or `null` when it doesn't exist. An entity returned as an array gets its
  `__typename` added.
- A type whose `@key` has `resolvable: false` is a reference to another subgraph's entity: it
  needs no reference resolver.
- An entity can also be written as `extend type Book @key(fields: "id") { … }`, with or without
  a `type Book` in the same SDL.

The constructor checks both maps against the schema and throws `InvalidSubgraph` for a
resolver of a field that doesn't exist, a reference resolver for a type that isn't an entity,
or an entity without a reference resolver, so a typo fails at start-up, not at the first query.
An SDL that isn't valid GraphQL throws webonyx/graphql-php's `GraphQL\Error\Error` (or its
`SyntaxError`).

### Serving it

`execute(string $query, ?array $variables = null, ?string $operationName = null, mixed $context = null)`
returns the response as an array. In any framework, or none:

```php
$request = json_decode(file_get_contents('php://input'), true);
$response = $subgraph->execute($request['query'], $request['variables'] ?? null, $request['operationName'] ?? null, $context);

header('Content-Type: application/json');
echo json_encode($response);
```

`$context` reaches every resolver: the place for the current user, a database connection or
request data.

### Errors

An exception thrown by a resolver is logged through the PSR-3 logger given as `logger:`, with
the exception, and the client gets `Internal server error` without the details.

To show the client a message, throw `GraphQL\Error\UserError` (or any exception implementing
`GraphQL\Error\ClientAware` whose `isClientSafe()` returns `true`): the client gets its message,
and nothing is logged.

`schema()` returns the executable `GraphQL\Type\Schema` (your SDL plus the federation
definitions and fields), for tools that need it.

## Limits

- The federation directives are known by their standard names; renaming them in
  `@link(import:)` is not supported.
- Entities are object types (including `@interfaceObject` types). A `@key` on an interface
  type is accepted in the schema, but `_entities` does not resolve interfaces.
- The query root type is named `Query`: a schema renaming it (`schema { query: RootQuery }`)
  gets no `_service` field.

## Development

```sh
composer install
vendor/bin/phpunit                 # the tests, and the README's examples
vendor/bin/phpstan analyse         # level max
vendor/bin/phpcs                   # code style (PSR-12, classes imported with use); vendor/bin/phpcbf fixes it
```

## License

MIT
