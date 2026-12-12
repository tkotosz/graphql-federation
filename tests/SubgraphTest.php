<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation\Tests;

use GraphQL\Error\UserError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\GraphQLFederation\InvalidSubgraph;
use Tkotosz\GraphQLFederation\Subgraph;

use function Safe\json_encode;

final class SubgraphTest extends TestCase
{
    private const string SDL = <<<'SDL'
        extend schema
            @link(url: "https://specs.apollo.dev/federation/v2.3", import: ["@key", "@shareable"])
        type Thing @key(fields: "id") { id: ID! name: String! }
        type Query { things: [Thing!]! }
        type Mutation { rename(id: ID!, name: String!): Thing! }
        SDL;

    private function things(): Subgraph
    {
        return new Subgraph(
            self::SDL,
            [
                'Query.things' => static fn (): array => [['id' => '1', 'name' => 'one']],
                'Mutation.rename' => static fn (mixed $root, array $args, mixed $context): array => [
                    'id' => $args['id'],
                    'name' => self::text($args['name']) . self::text($context),
                ],
            ],
            [
                'Thing' => static fn (array $key, mixed $context): ?array => $key['id'] === '1'
                    ? ['id' => '1', 'name' => 'one' . self::text($context)]
                    : null,
            ],
        );
    }

    public function testServiceReturnsTheSdlExactlyAsWritten(): void
    {
        $result = $this->things()->execute('{ _service { sdl } }');

        self::assertSame(['data' => ['_service' => ['sdl' => self::SDL]]], $result);
        self::assertSame(self::SDL, $this->things()->sdl());
    }

    public function testEntitiesRefusesARepresentationWithoutATypename(): void
    {
        $result = $this->things()->execute(
            'query($r: [_Any!]!) { _entities(representations: $r) { __typename } }',
            ['r' => [['id' => '1']]],
        );

        self::assertSame('An entity representation needs a __typename.', self::dig($result, 'errors', 0, 'message'));
    }

    public function testEntitiesResolvesKnownKeysAndNullForUnknownOnes(): void
    {
        $result = $this->things()->execute(
            'query($r: [_Any!]!) { _entities(representations: $r) { __typename ... on Thing { id name } } }',
            ['r' => [['__typename' => 'Thing', 'id' => '1'], ['__typename' => 'Thing', 'id' => '2']]],
            context: '!',
        );

        self::assertSame(
            ['data' => ['_entities' => [['__typename' => 'Thing', 'id' => '1', 'name' => 'one!'], null]]],
            $result,
        );
    }

    public function testEntitiesRefusesATypeThatIsNotAnEntityOfThisSubgraph(): void
    {
        $result = $this->things()->execute(
            'query($r: [_Any!]!) { _entities(representations: $r) { __typename } }',
            ['r' => [['__typename' => 'Other', 'id' => '1']]],
        );

        self::assertSame('"Other" is not an entity of this subgraph.', self::dig($result, 'errors', 0, 'message'));
    }

    public function testResolversGetArgumentsAndContextAndMutationsAreKept(): void
    {
        $result = $this->things()->execute('mutation { rename(id: "1", name: "uno") { id name } }', context: '?');

        self::assertSame(['data' => ['rename' => ['id' => '1', 'name' => 'uno?']]], $result);
    }

    public function testAFieldWithoutAResolverReadsItsParentValue(): void
    {
        $subgraph = new Subgraph(
            'type Query { fromArray: Thing fromObject: Thing } type Thing { name: String }',
            [
                'Query.fromArray' => static fn (): array => ['name' => 'array key'],
                'Query.fromObject' => static fn (): object => (object) ['name' => 'object property'],
            ],
        );

        self::assertSame(
            ['data' => ['fromArray' => ['name' => 'array key'], 'fromObject' => ['name' => 'object property']]],
            $subgraph->execute('{ fromArray { name } fromObject { name } }'),
        );
    }

    public function testASubgraphWithOnlyEntitiesGetsAQueryType(): void
    {
        $subgraph = new Subgraph(
            'type Thing @key(fields: "id") { id: ID! }',
            references: ['Thing' => static fn (array $key): array => $key],
        );

        $fields = array_keys($subgraph->schema()->getQueryType()?->getFields() ?? []);

        self::assertSame(['_service', '_entities'], $fields);
    }

    public function testWithoutEntitiesThereIsNoEntitiesField(): void
    {
        $subgraph = new Subgraph('type Query { hello: String }');

        self::assertSame(['hello', '_service'], array_keys($subgraph->schema()->getQueryType()?->getFields() ?? []));
        self::assertFalse($subgraph->schema()->hasType('_Entity'));
    }

    public function testReferenceStubsAreNotEntitiesAndNeedNoReferenceResolver(): void
    {
        $subgraph = new Subgraph(
            'type Query { mine: Mine } type Mine @key(fields: "id") { id: ID! other: Other }'
            . ' type Other @key(fields: "id", resolvable: false) { id: ID! }',
            references: ['Mine' => static fn (array $key): array => $key],
        );

        $union = $subgraph->execute('{ __type(name: "_Entity") { possibleTypes { name } } }');

        self::assertSame(['data' => ['__type' => ['possibleTypes' => [['name' => 'Mine']]]]], $union);
    }

    public function testATypeOnlyExtendedHereCanBeAnEntity(): void
    {
        $sdl = <<<'SDL'
            extend schema @link(url: "https://specs.apollo.dev/federation/v2.3", import: ["@key", "@external"])
            extend type Query { topReview: Review }
            type Review { body: String! }
            extend type Book @key(fields: "id") { id: ID! @external reviews: [Review!]! }
            SDL;
        $subgraph = new Subgraph(
            $sdl,
            ['Query.topReview' => static fn (): array => ['body' => 'Great']],
            ['Book' => static fn (array $key): array => $key + ['reviews' => [['body' => 'Great']]]],
        );

        $result = $subgraph->execute(
            'query($r: [_Any!]!) { topReview { body } _service { sdl }'
            . ' _entities(representations: $r) { ... on Book { reviews { body } } } }',
            ['r' => [['__typename' => 'Book', 'id' => '1']]],
        );

        self::assertSame(['data' => [
            'topReview' => ['body' => 'Great'],
            '_service' => ['sdl' => $sdl],
            '_entities' => [['reviews' => [['body' => 'Great']]]],
        ]], $result);
    }

    public function testAKeyOnAnExtensionMakesTheTypeAnEntity(): void
    {
        $subgraph = new Subgraph(
            'type Query { thing: Thing } type Thing { id: ID! }'
            . ' extend type Thing @key(fields: "id") extend type Thing @key(fields: "id")',
            references: ['Thing' => static fn (array $key): array => $key],
        );

        $union = $subgraph->execute('{ __type(name: "_Entity") { possibleTypes { name } } }');

        self::assertSame(['data' => ['__type' => ['possibleTypes' => [['name' => 'Thing']]]]], $union);
    }

    public function testTheFederationDirectivesCanBeUsedWithoutDefiningThem(): void
    {
        $sdl = <<<'SDL'
            extend schema @link(url: "https://specs.apollo.dev/federation/v2.9", import: [
              "@key", "@external", "@requires", "@provides", "@shareable", "@tag", "@inaccessible", "@override",
              "@authenticated", "@context", "@fromContext", "@cost", "@listSize"
            ])
            type Query {
              products(first: Int @cost(weight: 1)): [Product!]!
                @shareable @authenticated @listSize(slicingArguments: ["first"])
            }
            type Product @key(fields: "upc") @key(fields: "sku") {
              upc: String!
              sku: String! @tag(name: "public")
              weight: Int @external
              shippingEstimate: Int @requires(fields: "weight")
              price: Int @override(from: "inventory")
              secret: String @inaccessible
              maker: Maker @provides(fields: "name")
            }
            type Maker @context(name: "maker") {
              name: String @external
              models(maker: String @fromContext(field: "$maker { name }")): [String]
            }
            SDL;

        $subgraph = new Subgraph($sdl, references: ['Product' => static fn (array $key): array => $key]);

        self::assertTrue($subgraph->schema()->hasType('_Entity'));
    }

    public function testDefinitionsTheSdlHasItselfAreNotAddedAgain(): void
    {
        $sdl = "directive @key(fields: FieldSet!, resolvable: Boolean = true) repeatable on OBJECT | INTERFACE\n"
            . "scalar FieldSet\ntype Query { thing: Thing }\ntype Thing @key(fields: \"id\") { id: ID! }";

        $subgraph = new Subgraph($sdl, references: ['Thing' => static fn (array $key): array => $key]);

        self::assertSame($sdl, self::dig($subgraph->execute('{ _service { sdl } }'), 'data', '_service', 'sdl'));
    }

    public function testADirectiveTheSdlDefinesDoesNotHideTheOthersOrATypeOfTheSameName(): void
    {
        $sdl = "directive @key(fields: FieldSet!, resolvable: Boolean = true) repeatable on OBJECT | INTERFACE\n"
            . "scalar FieldSet\ntype shareable { name: String }\n"
            . "type Query { thing: Thing @shareable s: shareable }\ntype Thing @key(fields: \"id\") { id: ID! }";

        $subgraph = new Subgraph($sdl, references: ['Thing' => static fn (array $key): array => $key]);

        self::assertNotNull($subgraph->schema()->getDirective('shareable'));
    }

    /** @return iterable<string, array{string}> */
    public static function resolverKeysThatNameNoField(): iterable
    {
        yield 'a missing field' => ['Query.missing'];
        yield 'a type without a field' => ['Query'];
        yield 'more than type and field' => ['Query.hello.extra'];
    }

    #[DataProvider('resolverKeysThatNameNoField')]
    public function testAResolverKeyThatNamesNoFieldIsRefused(string $key): void
    {
        $this->expectException(InvalidSubgraph::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf('A resolver is given for "%s", but the schema has no such field.', $key),
        );

        new Subgraph('type Query { hello: String }', [$key => static fn (): string => '']);
    }

    public function testAReferenceResolverForATypeThatIsNotAnEntityIsRefused(): void
    {
        $this->expectException(InvalidSubgraph::class);
        $this->expectExceptionMessageIsOrContains(
            'A reference resolver is given for "Thing", but it is not an entity of this subgraph',
        );

        new Subgraph(
            'type Query { thing: Thing } type Thing { id: ID! }',
            references: ['Thing' => static fn (array $key): array => $key],
        );
    }

    public function testAnEntityWithoutAReferenceResolverIsRefused(): void
    {
        $this->expectException(InvalidSubgraph::class);
        $this->expectExceptionMessageIsOrContains(
            '"Thing" is an entity (it has a resolvable @key) but no reference resolver loads it.',
        );

        new Subgraph('type Query { thing: Thing } type Thing @key(fields: "id") { id: ID! }');
    }

    public function testAFailingResolverIsLoggedAndHiddenFromTheClient(): void
    {
        $logger = new RecordingLogger();
        $subgraph = new Subgraph(
            'type Query { broken: String }',
            ['Query.broken' => static fn (): never => throw new RuntimeException('database password in a message')],
            logger: $logger,
        );

        $result = $subgraph->execute('{ broken }');

        self::assertSame('Internal server error', self::dig($result, 'errors', 0, 'message'));
        self::assertStringNotContainsString('password', json_encode($result));
        self::assertCount(1, $logger->records);
        self::assertSame('GraphQL resolver failed: database password in a message', $logger->records[0][0]);
        self::assertInstanceOf(RuntimeException::class, $logger->records[0][1]['exception'] ?? null);
    }

    public function testErrorsMeantForTheClientReachItAndAreNotLogged(): void
    {
        $logger = new RecordingLogger();
        $subgraph = new Subgraph(
            'type Query { forbidden: String } type Thing @key(fields: "id") { id: ID! }',
            ['Query.forbidden' => static fn (): never => throw new UserError('Not allowed.')],
            ['Thing' => static fn (array $key): array => $key],
            $logger,
        );

        $forbidden = $subgraph->execute('{ forbidden }');
        $notAnEntity = $subgraph->execute(
            'query($r: [_Any!]!) { _entities(representations: $r) { __typename } }',
            ['r' => [['__typename' => 'Other']]],
        );

        self::assertSame('Not allowed.', self::dig($forbidden, 'errors', 0, 'message'));
        self::assertSame('"Other" is not an entity of this subgraph.', self::dig($notAnEntity, 'errors', 0, 'message'));
        self::assertSame([], $logger->records);
    }

    /** The value at a path in nested arrays, or null when the path is not there. */
    private static function dig(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
