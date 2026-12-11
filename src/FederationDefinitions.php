<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation;

use GraphQL\Language\AST\DefinitionNode;
use GraphQL\Language\AST\DirectiveDefinitionNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\TypeDefinitionNode;
use GraphQL\Language\Parser;

/**
 * The definitions of the Federation v2 directives and the types they use, so that a subgraph's
 * SDL can use them without defining them (the usual way to write a subgraph). A definition the
 * SDL already has is left out, so an SDL that defines some of them itself still builds.
 *
 * The directives are known by their standard names; renaming them through `@link(import:)`
 * is not supported.
 *
 * @internal used by Subgraph; not part of the package's API
 */
final class FederationDefinitions
{
    private const string SDL = <<<'GRAPHQL'
        scalar _Any
        scalar FieldSet
        scalar link__Import
        enum link__Purpose { SECURITY EXECUTION }
        scalar federation__Scope
        scalar federation__Policy
        scalar federation__ContextFieldValue
        type _Service { sdl: String! }
        directive @link(url: String!, as: String, for: link__Purpose, import: [link__Import]) repeatable on SCHEMA
        directive @key(fields: FieldSet!, resolvable: Boolean = true) repeatable on OBJECT | INTERFACE
        directive @requires(fields: FieldSet!) on FIELD_DEFINITION
        directive @provides(fields: FieldSet!) on FIELD_DEFINITION
        directive @external on OBJECT | FIELD_DEFINITION
        directive @extends on OBJECT | INTERFACE
        directive @shareable repeatable on OBJECT | FIELD_DEFINITION
        directive @tag(name: String!) repeatable on
            | FIELD_DEFINITION | OBJECT | INTERFACE | UNION | ARGUMENT_DEFINITION | SCALAR | ENUM | ENUM_VALUE
            | INPUT_OBJECT | INPUT_FIELD_DEFINITION | SCHEMA
        directive @inaccessible on
            | FIELD_DEFINITION | OBJECT | INTERFACE | UNION | ARGUMENT_DEFINITION | SCALAR | ENUM | ENUM_VALUE
            | INPUT_OBJECT | INPUT_FIELD_DEFINITION
        directive @override(from: String!, label: String) on FIELD_DEFINITION
        directive @composeDirective(name: String!) repeatable on SCHEMA
        directive @interfaceObject on OBJECT
        directive @authenticated on FIELD_DEFINITION | OBJECT | INTERFACE | SCALAR | ENUM
        directive @requiresScopes(scopes: [[federation__Scope!]!]!) on
            | FIELD_DEFINITION | OBJECT | INTERFACE | SCALAR | ENUM
        directive @policy(policies: [[federation__Policy!]!]!) on FIELD_DEFINITION | OBJECT | INTERFACE | SCALAR | ENUM
        directive @context(name: String!) repeatable on INTERFACE | OBJECT | UNION
        directive @fromContext(field: federation__ContextFieldValue) on ARGUMENT_DEFINITION
        directive @cost(weight: Int!) on
            | ARGUMENT_DEFINITION | ENUM | FIELD_DEFINITION | INPUT_FIELD_DEFINITION | OBJECT | SCALAR
        directive @listSize(
            assumedSize: Int,
            slicingArguments: [String!],
            sizedFields: [String!],
            requireOneSlicingArgument: Boolean = true,
        ) on FIELD_DEFINITION
        GRAPHQL;

    /** @return list<DefinitionNode&Node> the definitions the document does not have itself */
    public static function missingFrom(DocumentNode $document): array
    {
        $defined = [];
        foreach ($document->definitions as $definition) {
            $name = self::nameOf($definition);
            if ($name !== null) {
                $defined[$name] = true;
            }
        }

        $missing = [];
        foreach (Parser::parse(self::SDL)->definitions as $definition) {
            if (!isset($defined[self::nameOf($definition)])) {
                $missing[] = $definition;
            }
        }

        return $missing;
    }

    /** A type's or directive's name, `@` first for directives; null for any other definition. */
    private static function nameOf(DefinitionNode $definition): ?string
    {
        return match (true) {
            $definition instanceof DirectiveDefinitionNode => '@' . $definition->name->value,
            $definition instanceof TypeDefinitionNode => $definition->getName()->value,
            default => null,
        };
    }
}
