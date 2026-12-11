<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation;

use GraphQL\Error\DebugFlag;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\GraphQL;
use GraphQL\Language\AST\BooleanValueNode;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\AST\ObjectTypeExtensionNode;
use GraphQL\Language\AST\TypeDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Schema;
use GraphQL\Utils\BuildSchema;
use GraphQL\Utils\SchemaExtender;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A Federation v2 subgraph built from a schema written by hand.
 *
 * The SDL stays exactly as written: it is what `_service { sdl }` returns to the gateway for
 * composition. The subgraph adds what federation needs around it: the definitions of the
 * federation directives the SDL uses, the `_service` field, and, when the SDL has entities
 * (object types with a resolvable `@key`), the `_Entity` union and the `_entities` field.
 *
 * Fields are resolved by an explicit map from `Type.field` to a function; a field without an
 * entry reads the property or array key of the same name from its parent value. Entities are
 * loaded for `_entities` by one reference resolver per entity type.
 */
final class Subgraph
{
    private readonly Schema $schema;

    /** @var array<string, callable(mixed, array<string, mixed>, mixed, ResolveInfo): mixed> the given resolvers and the federation fields' */
    private readonly array $fieldResolvers;

    /**
     * @param string $sdl the subgraph's schema, as the gateway should see it
     * @param array<string, callable(mixed, array<string, mixed>, mixed, ResolveInfo): mixed> $resolvers
     *        `Type.field` => function (parent value, arguments, context, info): the field's value
     * @param array<string, callable(array<string, mixed>, mixed): mixed> $references
     *        entity type => function (representation, context): the entity, or null when it does
     *        not exist. The representation holds `__typename` and the key fields. An entity given
     *        as an array gets its `__typename` added; an object must be resolvable to its type
     *        by webonyx/graphql-php's default type resolution (for example a `__typename`
     *        property).
     * @throws InvalidSubgraph when a resolver or reference names something the schema lacks,
     *         or an entity type has no reference resolver
     * @throws Error when the SDL is not valid GraphQL (a `GraphQL\Error\SyntaxError` when it
     *         does not parse)
     */
    public function __construct(
        private readonly string $sdl,
        private readonly array $resolvers = [],
        private readonly array $references = [],
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $document = self::withDefinitionsForExtendedTypes(Parser::parse($sdl));
        $entities = self::entityTypeNames($document);
        $this->schema = self::buildSchema($document, $entities);
        $this->checkResolvers();
        $this->checkReferences($entities);
        $this->fieldResolvers = $resolvers + $this->federationResolvers();
    }

    /** The executable schema: the SDL plus the federation definitions and fields. */
    public function schema(): Schema
    {
        return $this->schema;
    }

    /** The SDL exactly as given, the value of `_service { sdl }`. */
    public function sdl(): string
    {
        return $this->sdl;
    }

    /**
     * Runs one operation. An exception from a resolver reaches the client as "Internal server
     * error" and is logged with the exception, unless it is meant for the client (a
     * `GraphQL\Error\UserError`, or any `GraphQL\Error\ClientAware` exception whose
     * `isClientSafe()` is true): then the client gets its message and nothing is logged.
     *
     * @param array<string, mixed>|null $variables
     * @param mixed $context given to every resolver and reference resolver
     * @return array<string, mixed> the response: `data` and, when something failed, `errors`
     */
    public function execute(
        string $query,
        ?array $variables = null,
        ?string $operationName = null,
        mixed $context = null,
    ): array {
        $result = GraphQL::executeQuery(
            $this->schema,
            $query,
            null,
            $context,
            $variables,
            $operationName,
            $this->resolveField(...),
        );
        $result->setErrorsHandler(function (array $errors, callable $formatter): array {
            foreach ($errors as $error) {
                if (!$error->isClientSafe()) {
                    $this->logger->error(
                        'GraphQL resolver failed: ' . $error->getMessage(),
                        ['exception' => $error->getPrevious()],
                    );
                }
            }

            return array_map($formatter, $errors);
        });

        return self::toArray($result);
    }

    /**
     * The field resolver for every field: the one given for `Type.field`, the federation fields,
     * or the parent value's property or key of the same name.
     *
     * @param array<string, mixed> $args
     */
    private function resolveField(mixed $parent, array $args, mixed $context, ResolveInfo $info): mixed
    {
        $key = $info->parentType->name . '.' . $info->fieldName;
        $resolver = $this->fieldResolvers[$key] ?? null;

        return $resolver !== null
            ? $resolver($parent, $args, $context, $info)
            : Executor::defaultFieldResolver($parent, $args, $context, $info);
    }

    /** @return array<string, mixed> */
    private static function toArray(ExecutionResult $result): array
    {
        return $result->toArray(DebugFlag::NONE);
    }

    /** @return array<string, callable(mixed, array<string, mixed>, mixed, ResolveInfo): mixed> */
    private function federationResolvers(): array
    {
        $references = $this->references;

        return [
            'Query._service' => fn (): array => ['sdl' => $this->sdl],
            'Query._entities' => static fn (mixed $root, array $args, mixed $context): array => array_map(
                static function (mixed $representation) use ($references, $context): mixed {
                    if (!is_array($representation) || !is_string($representation['__typename'] ?? null)) {
                        throw new Error('An entity representation needs a __typename.');
                    }
                    $type = $representation['__typename'];
                    $reference = $references[$type]
                        ?? throw new Error(sprintf('"%s" is not an entity of this subgraph.', $type));
                    /** @var array<string, mixed> $representation an _Any input object: string keys */
                    $entity = $reference($representation, $context);

                    return is_array($entity) ? $entity + ['__typename' => $type] : $entity;
                },
                is_array($args['representations'] ?? null) ? $args['representations'] : [],
            ),
        ];
    }

    /**
     * A subgraph may extend a type it does not define (`extend type Book @key(fields: "id")`):
     * another subgraph defines it. For the executable schema, the first extension of such a
     * type becomes its definition; any further extensions of it stay extensions.
     */
    private static function withDefinitionsForExtendedTypes(DocumentNode $document): DocumentNode
    {
        $defined = [];
        foreach ($document->definitions as $definition) {
            if ($definition instanceof TypeDefinitionNode) {
                $defined[$definition->getName()->value] = true;
            }
        }

        $definitions = [];
        foreach ($document->definitions as $definition) {
            if ($definition instanceof ObjectTypeExtensionNode && !isset($defined[$definition->name->value])) {
                $defined[$definition->name->value] = true;
                $definition = new ObjectTypeDefinitionNode([
                    'name' => $definition->name,
                    'interfaces' => $definition->interfaces,
                    'directives' => $definition->directives,
                    'fields' => $definition->fields,
                    'loc' => $definition->loc,
                ]);
            }
            $definitions[] = $definition;
        }

        return new DocumentNode(['definitions' => new NodeList($definitions)]);
    }

    /** @param list<string> $entities */
    private static function buildSchema(DocumentNode $document, array $entities): Schema
    {
        // A subgraph that only contributes entities has no Query type of its own; it gets one
        // here, before building, so that it becomes the schema's query root.
        $hasQuery = self::hasQueryType($document);
        $definitions = $document->definitions->merge(FederationDefinitions::missingFrom($document));
        if (!$hasQuery) {
            $definitions = $definitions->merge(Parser::parse('type Query { _service: _Service! }')->definitions);
        }
        $schema = BuildSchema::buildAST(new DocumentNode(['definitions' => $definitions]));

        $fields = $hasQuery ? ['_service: _Service!'] : [];
        $extension = '';
        if ($entities !== []) {
            $extension .= 'union _Entity = ' . implode(' | ', $entities) . "\n";
            $fields[] = '_entities(representations: [_Any!]!): [_Entity]!';
        }
        if ($fields !== []) {
            $extension .= 'extend type Query { ' . implode(' ', $fields) . ' }';
        }

        return $extension === '' ? $schema : SchemaExtender::extend($schema, Parser::parse($extension));
    }

    private static function hasQueryType(DocumentNode $document): bool
    {
        foreach ($document->definitions as $definition) {
            if ($definition instanceof ObjectTypeDefinitionNode && $definition->name->value === 'Query') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> the object types this subgraph resolves: a `@key` that is not a stub,
     *         on the type's definition or on an extension of it
     */
    private static function entityTypeNames(DocumentNode $document): array
    {
        $names = [];
        foreach ($document->definitions as $definition) {
            if (!$definition instanceof ObjectTypeDefinitionNode && !$definition instanceof ObjectTypeExtensionNode) {
                continue;
            }
            foreach ($definition->directives as $directive) {
                if ($directive->name->value === 'key' && !self::isStub($directive)) {
                    $names[$definition->name->value] = true;
                    break;
                }
            }
        }

        return array_keys($names);
    }

    /** `@key(..., resolvable: false)` marks a reference to an entity another subgraph resolves. */
    private static function isStub(DirectiveNode $key): bool
    {
        foreach ($key->arguments as $argument) {
            if ($argument->name->value === 'resolvable' && $argument->value instanceof BooleanValueNode) {
                return !$argument->value->value;
            }
        }

        return false;
    }

    private function checkResolvers(): void
    {
        foreach (array_keys($this->resolvers) as $key) {
            [$typeName, $fieldName] = array_pad(explode('.', $key, 2), 2, '');
            $type = $this->schema->getType($typeName);
            if (!$type instanceof ObjectType || !$type->hasField($fieldName)) {
                throw new InvalidSubgraph(sprintf(
                    'A resolver is given for "%s", but the schema has no such field.',
                    $key,
                ));
            }
        }
    }

    /** @param list<string> $entities */
    private function checkReferences(array $entities): void
    {
        foreach (array_keys($this->references) as $type) {
            if (!in_array($type, $entities, true)) {
                throw new InvalidSubgraph(sprintf(
                    'A reference resolver is given for "%s", but it is not an entity of this subgraph'
                    . ' (an object type with a resolvable @key).',
                    $type,
                ));
            }
        }
        foreach ($entities as $type) {
            if (!array_key_exists($type, $this->references)) {
                throw new InvalidSubgraph(sprintf(
                    '"%s" is an entity (it has a resolvable @key) but no reference resolver loads it.',
                    $type,
                ));
            }
        }
    }
}
